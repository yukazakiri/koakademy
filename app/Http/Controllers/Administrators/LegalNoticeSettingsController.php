<?php

declare(strict_types=1);

namespace App\Http\Controllers\Administrators;

use App\Http\Controllers\AdministratorSystemManagementController;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateLegalNoticeSettingsRequest;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use App\Services\LegalNoticeSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

final class LegalNoticeSettingsController extends Controller
{
    public function index(
        Request $request,
        LegalNoticeSettingsService $legalNotices,
        AdministratorSystemManagementController $systemManagement,
    ): Response {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $this->authorize('viewLegalNotices', GeneralSetting::class);

        $canManageInstallation = $user->can('viewLegalNoticeScope', [GeneralSetting::class, 'installation', null]);
        $authorizedSchoolsQuery = School::query()->orderBy('name');
        if (! $canManageInstallation) {
            if ($user->school_id !== null) {
                $authorizedSchoolsQuery->whereKey((int) $user->school_id);
            } else {
                $authorizedSchoolsQuery->whereRaw('1 = 0');
            }
        }
        $authorizedSchools = $authorizedSchoolsQuery->get(['id', 'name', 'code', 'country_code', 'is_active']);

        $requestedScopeType = $request->query('scope_type');
        $requestedSchoolId = $request->query('school_id');

        if ($requestedScopeType === 'school' && is_scalar($requestedSchoolId) && ctype_digit((string) $requestedSchoolId)) {
            $scopeType = 'school';
            $schoolId = (int) $requestedSchoolId;
        } elseif ($requestedScopeType === 'installation') {
            $scopeType = 'installation';
            $schoolId = null;
        } elseif (! $canManageInstallation && $user->school_id !== null) {
            $scopeType = 'school';
            $schoolId = (int) $user->school_id;
        } else {
            $scopeType = 'installation';
            $schoolId = null;
        }

        $this->authorize('viewLegalNoticeScope', [GeneralSetting::class, $scopeType, $schoolId]);

        if ($scopeType === 'school' && $schoolId !== null) {
            abort_unless(School::query()->whereKey($schoolId)->exists(), 404);
        }

        $payload = $systemManagement->buildSystemManagementPayload('legal_notices');
        $payload['legal_notices_editor'] = $legalNotices->getEditorPayload($scopeType, $schoolId);
        $payload['legal_notice_scopes'] = [
            'can_manage_installation' => $canManageInstallation,
            'schools' => $authorizedSchools->map(fn (School $school): array => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
                'country_code' => $school->country_code,
                'is_active' => (bool) $school->is_active,
            ])->values()->all(),
        ];

        return Inertia::render('administrators/system-management/legal-notices', $payload);
    }

    public function update(
        UpdateLegalNoticeSettingsRequest $request,
        LegalNoticeSettingsService $legalNotices,
    ): RedirectResponse {
        $validated = $request->validated();
        $scopeType = (string) $validated['scope_type'];
        $schoolId = $scopeType === 'school' ? (int) $validated['school_id'] : null;

        $record = $legalNotices->update(
            scopeType: $scopeType,
            schoolId: $schoolId,
            validated: $validated,
            actor: $request->user() instanceof User ? $request->user() : null,
        );

        $redirectParams = $scopeType === 'school' && $schoolId !== null
            ? ['scope_type' => 'school', 'school_id' => $schoolId]
            : ['scope_type' => 'installation'];

        return redirect()
            ->route('administrators.system-management.legal-notices.index', $redirectParams)
            ->with('success', sprintf('Legal notices saved (revision %d).', $record->revision));
    }
}
