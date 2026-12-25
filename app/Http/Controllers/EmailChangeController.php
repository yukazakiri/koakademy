<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\EmailChangeRequest;
use App\Models\User;
use App\Services\Auth\AccountEmailChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class EmailChangeController extends Controller
{
    public function __construct(private readonly AccountEmailChangeService $emailChanges) {}

    public function showConfirm(string $token): Response|RedirectResponse
    {
        $changeRequest = $this->emailChanges->findPendingByConfirmToken($token);

        if (! $changeRequest instanceof EmailChangeRequest) {
            return $this->invalidLinkRedirect('This email confirmation link is invalid, expired, cancelled, or has already been used.');
        }

        return Inertia::render('email-change-confirm', [
            'mode' => 'confirm',
            'currentEmail' => $this->emailChanges->maskEmail($changeRequest->current_email),
            'newEmail' => $this->emailChanges->maskEmail($changeRequest->new_email),
            'actionUrl' => route('email-change.confirm', ['token' => $token], absolute: false),
        ]);
    }

    public function confirm(Request $request, string $token): RedirectResponse
    {
        $result = $this->emailChanges->confirm($token, $request);

        if ($result['status'] === 'conflict') {
            return $this->invalidLinkRedirect('That email address is no longer available. Please start a new email change request from your profile.');
        }

        if ($result['status'] !== 'confirmed' || ! $result['user'] instanceof User) {
            return $this->invalidLinkRedirect('This email confirmation link is invalid, expired, cancelled, or has already been used.');
        }

        $user = $result['user'];

        if (Auth::guard('web')->check() && (int) Auth::guard('web')->id() === (int) $user->getAuthIdentifier()) {
            return redirect($this->profileRedirectUrl($user))->with('flash', [
                'success' => 'Your email address has been verified and updated.',
            ]);
        }

        return redirect()->route('login')->with('status', 'Your email address has been verified and updated. Please sign in with your new email address.');
    }

    public function showCancel(string $token): Response|RedirectResponse
    {
        $changeRequest = $this->emailChanges->findPendingByCancelToken($token);

        if (! $changeRequest instanceof EmailChangeRequest) {
            return $this->invalidLinkRedirect('This cancellation link is invalid, expired, or has already been processed.');
        }

        return Inertia::render('email-change-confirm', [
            'mode' => 'cancel',
            'currentEmail' => $this->emailChanges->maskEmail($changeRequest->current_email),
            'newEmail' => $this->emailChanges->maskEmail($changeRequest->new_email),
            'actionUrl' => route('email-change.cancel.submit', ['token' => $token], absolute: false),
        ]);
    }

    public function cancel(Request $request, string $token): RedirectResponse
    {
        if (! $this->emailChanges->cancelByToken($token, $request)) {
            return $this->invalidLinkRedirect('This cancellation link is invalid, expired, or has already been processed.');
        }

        if (Auth::guard('web')->check()) {
            /** @var User $user */
            $user = Auth::guard('web')->user();

            return redirect($this->profileRedirectUrl($user))->with('flash', [
                'success' => 'The pending email change request has been cancelled.',
            ]);
        }

        return redirect()->route('login')->with('status', 'The pending email change request has been cancelled. If you did not request it, reset your password right away.');
    }

    public function sendReauthCode(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $this->emailChanges->sendReauthCode($user, $request);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'A verification code has been sent to your current email address.',
            ]);
        }

        return back()->with('flash', [
            'success' => 'A verification code has been sent to your current email address.',
        ]);
    }

    public function cancelPending(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $cancelled = $this->emailChanges->cancelPendingForUser($user, $request);

        $message = $cancelled > 0
            ? 'Pending email change request cancelled.'
            : 'There is no pending email change request to cancel.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'cancelled' => $cancelled > 0,
            ]);
        }

        return back()->with('flash', [
            'success' => $message,
        ]);
    }

    private function invalidLinkRedirect(string $message): RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            /** @var User $user */
            $user = Auth::guard('web')->user();

            return redirect($this->profileRedirectUrl($user))->withErrors([
                'email' => $message,
            ]);
        }

        return redirect()->route('login')->withErrors([
            'email' => $message,
        ]);
    }

    private function profileRedirectUrl(User $user): string
    {
        if ($user->isFaculty()) {
            return route('faculty.profile');
        }

        if ($user->isStudentRole()) {
            return route('student.profile');
        }

        if ($user->isAdministrative()) {
            return route('administrators.settings.index');
        }

        return '/dashboard';
    }
}
