<?php

declare(strict_types=1);

use App\Http\Controllers\ConfirmAdminPasskeyPasswordController;
use App\Http\Controllers\OpenContinuingEnrollmentController;
use App\Models\StudentEnrollment;
use App\Services\AssessmentPdfDownloadService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Domain Routes
|--------------------------------------------------------------------------
|
| Routes for the admin subdomain (admin.koakademy.test / admin.koakademy.edu).
| Handles Filament admin panel redirect and assessment downloads.
|
*/

$adminHost = config('app.admin_host');

$registerAdminRoutes = function () use ($adminHost): void {
    if (filled($adminHost) && $adminHost !== config('app.portal_host') && ! in_array($adminHost, ['localhost', '127.0.0.1', ''], true)) {
        Route::get('/', function () {
            return redirect('/admin');
        });
    }

    Route::get('/system-management/brand/appearance', function () {
        return redirect('/administrators/system-management/brand/appearance');
    })->name('admin.system-management.brand.appearance');

    Route::post('/admin/passkeys/confirm-password', ConfirmAdminPasskeyPasswordController::class)
        ->middleware(['auth:web', 'throttle:6,1,admin-passkey-confirmation'])
        ->name('admin.passkeys.confirm-password');

    Route::get('/admin/student-enrollments/{record}/open', OpenContinuingEnrollmentController::class)
        ->whereNumber('record')
        ->middleware(['auth:web'])
        ->name('admin.student-enrollments.open');

    // Assessment download route - accessible from admin domain
    Route::get('assessment/download/{record}', function (
        Illuminate\Http\Request $request,
        $record,
        AssessmentPdfDownloadService $assessmentPdfDownloadService,
    ) {
        abort_unless(Auth::check(), 401);

        $student = StudentEnrollment::withTrashed()->where('id', $record)->firstOrFail();

        $user = Auth::user();
        abort_unless($user && ($user->can('View:StudentEnrollment') || $user->can('view', $student)), 403);
        abort_if($student->trashed(), 404, 'Assessment file not found');

        $resourceId = $request->integer('resource');

        return $assessmentPdfDownloadService->download($student, $resourceId > 0 ? $resourceId : null);
    })->middleware(['auth', 'administrators.only'])->name('assessment.download');
};

$isLocalAdminHost = in_array(mb_strtolower((string) $adminHost), ['localhost', '127.0.0.1', ''], true);
$isSingleDomainAdminHost = mb_strtolower((string) $adminHost) === mb_strtolower((string) config('app.portal_host'))
    && empty(config('app.portal_host_aliases', []));

if (! $isLocalAdminHost && ! $isSingleDomainAdminHost && filled($adminHost)) {
    Route::domain($adminHost)->group($registerAdminRoutes);
} else {
    Route::group([], $registerAdminRoutes);
}
