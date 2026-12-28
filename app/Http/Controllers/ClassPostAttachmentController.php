<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ClassPostAttachmentController extends Controller
{
    public function downloadPostAttachment(Request $request, Classes $class, string $file): StreamedResponse
    {
        /** @var User|null $user */
        $user = $request->user() ?? Auth::user();

        if (! $user instanceof User) {
            abort(401);
        }

        $this->authorizeClassAccess($user, $class);

        if (str_contains($file, '..') || str_contains($file, '/') || str_contains($file, '\\')) {
            abort(400, 'Invalid filename.');
        }

        $matchedAttachment = null;
        $policy = app(ClassPostPolicy::class);
        $posts = ClassPost::query()->where('class_id', $class->id);
        if ($user->isStudentRole()) {
            $student = $policy->resolveAuthenticatedStudent($user);
            if ($student instanceof Student) {
                $policy->scopeVisibleToStudent($posts, $student);
            } else {
                $posts->whereRaw('0 = 1');
            }
        }

        foreach ($posts->get() as $post) {
            foreach ($post->attachments ?? [] as $att) {
                if (is_string($att)) {
                    $attFilename = basename($att);
                    if ($attFilename === $file) {
                        $matchedAttachment = [
                            'path' => $att,
                            'name' => $attFilename,
                        ];
                        break 2;
                    }

                    continue;
                }

                if (is_array($att)) {
                    $attFilename = basename((string) ($att['path'] ?? parse_url((string) ($att['url'] ?? ''), PHP_URL_PATH) ?? ''));
                    if ($attFilename === $file) {
                        $matchedAttachment = $att;
                        break 2;
                    }
                }
            }
        }

        if ($matchedAttachment === null) {
            abort(404, 'Attachment not found.');
        }

        $path = is_string($matchedAttachment['path'] ?? null) && $matchedAttachment['path'] !== ''
            ? $matchedAttachment['path']
            : "class-post-attachments/{$file}";
        $originalName = is_string($matchedAttachment['name'] ?? null) && $matchedAttachment['name'] !== ''
            ? $matchedAttachment['name']
            : $file;

        $disk = 'private';
        if (! Storage::disk('private')->exists($path)) {
            if (Storage::disk('public')->exists($path)) {
                $disk = 'public';
            } elseif (Storage::disk(config('filesystems.default'))->exists($path)) {
                $disk = config('filesystems.default');
            } else {
                abort(404, 'Attachment not found.');
            }
        }

        return Storage::disk($disk)->download($path, $originalName, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadSubmissionAttachment(Request $request, Classes $class, ClassPost $post, string $file): StreamedResponse
    {
        /** @var User|null $user */
        $user = $request->user() ?? Auth::user();

        if (! $user instanceof User) {
            abort(401);
        }

        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        if (str_contains($file, '..') || str_contains($file, '/') || str_contains($file, '\\')) {
            abort(400, 'Invalid filename.');
        }

        $path = "class-post-submissions/{$file}";

        $submissions = $post->submissions()->with('attempts')->get();
        $targetSubmission = null;
        $originalName = $file;

        foreach ($submissions as $submission) {
            $attachments = $submission->attachments ?? [];
            foreach ($submission->attempts as $attempt) {
                $attachments = array_merge($attachments, $attempt->attachments ?? []);
            }

            foreach ($attachments as $att) {
                if (is_string($att)) {
                    $attFilename = basename($att);
                    if ($attFilename === $file) {
                        $targetSubmission = $submission;
                        $path = $att;
                        $originalName = $attFilename;
                        break 2;
                    }

                    continue;
                }

                if (is_array($att)) {
                    $attFilename = basename((string) ($att['path'] ?? parse_url((string) ($att['url'] ?? ''), PHP_URL_PATH) ?? ''));
                    if ($attFilename === $file) {
                        $targetSubmission = $submission;
                        $path = is_string($att['path'] ?? null) && $att['path'] !== ''
                            ? $att['path']
                            : "class-post-submissions/{$file}";
                        $originalName = is_string($att['name'] ?? null) && $att['name'] !== ''
                            ? $att['name']
                            : $file;
                        break 2;
                    }
                }
            }
        }

        if (! $targetSubmission) {
            abort(404, 'Submission attachment not found.');
        }

        $policy = app(ClassPostPolicy::class);
        $isAuthorized = false;

        if ($policy->hasSchoolScopedAdminAccess($user, $class)) {
            $isAuthorized = true;
        } elseif ($user->isFaculty() && $policy->ownsClass($user, $class)) {
            $isAuthorized = true;
        } elseif ($user->isStudentRole() && $policy->canAccessClass($user, $class)) {
            $student = $policy->resolveAuthenticatedStudent($user);
            if (
                $student instanceof Student
                && (int) $targetSubmission->student_id === (int) $student->id
                && $policy->isPostVisibleToStudent($user, $post)
            ) {
                $isAuthorized = true;
            }
        }

        if (! $isAuthorized) {
            abort(403);
        }

        $disk = 'private';
        if (! Storage::disk('private')->exists($path)) {
            if (Storage::disk('public')->exists($path)) {
                $disk = 'public';
            } elseif (Storage::disk(config('filesystems.default'))->exists($path)) {
                $disk = config('filesystems.default');
            } else {
                abort(404, 'File not found on storage.');
            }
        }

        return Storage::disk($disk)->download($path, $originalName, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizeClassAccess(User $user, Classes $class): void
    {
        $policy = app(ClassPostPolicy::class);

        if ($policy->hasSchoolScopedAdminAccess($user, $class)) {
            return;
        }

        if ($user->isFaculty() && $policy->ownsClass($user, $class)) {
            return;
        }

        if ($user->isStudentRole() && $policy->canAccessClass($user, $class) && $policy->isEnrolledInClass($user, (int) $class->id)) {
            return;
        }

        abort(403);
    }
}
