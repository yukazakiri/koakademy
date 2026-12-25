<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\EnrollmentNotificationRecipientService;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class OpenContinuingEnrollmentController extends Controller
{
    public function __invoke(
        Request $request,
        string $record,
        EnrollmentNotificationRecipientService $recipientService,
        TenantContext $tenantContext,
    ): RedirectResponse {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        $enrollmentId = (int) $record;
        abort_if($enrollmentId <= 0, 404);

        $enrollment = StudentEnrollment::query()
            ->withoutGlobalScopes([SchoolScope::class, SoftDeletingScope::class])
            ->find($enrollmentId);

        abort_unless(
            $enrollment instanceof StudentEnrollment
                && $recipientService->canOpenContinuingEnrollment($user, $enrollment),
            404,
        );

        $school = School::query()->find((int) $enrollment->school_id);
        abort_unless($school instanceof School, 404);

        $tenantContext->setCurrentSchool($school);

        return redirect()->to(route(
            'filament.admin.resources.student-enrollments.view',
            ['record' => $enrollment->id],
            false,
        ));
    }
}
