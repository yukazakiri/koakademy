<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UserRole;
use App\Http\Middleware\EnsureMobileApiAbility;
use App\Models\User;
use Illuminate\Routing\Router;

/**
 * An authenticated, advisory snapshot for one desktop session's current API tenant.
 * The named endpoints still enforce record, tenant, and business rules themselves.
 */
final readonly class DesktopWorkflowCapabilities
{
    private const array REGISTRAR_ROLES = [UserRole::Admin, UserRole::Registrar, UserRole::AssistantRegistrar];

    private const array API_ROUTES = [
        'student_documents.hub' => ['students.documents.hub'],
        'student_documents.dossier' => ['students.documents.dossier'],
        'student_documents.review' => ['students.documents.fixed.review'],
        'grades.release' => ['students.grade-releases.publish', 'students.grade-releases.unpublish', 'students.grade-releases.retry-notifications'],
        'grades.clearance' => ['students.grade-release-clearance'],
        'student_operations.batch_import' => ['students.batch-import.validate', 'students.batch-import.commit'],
        'student_operations.bulk_email' => ['students.bulk-email'],
        'student_operations.duplicates_scan' => ['students.duplicates.index'],
        'student_operations.duplicates_merge' => ['students.duplicates.index', 'students.duplicates.preview', 'students.duplicates.merge'],
        'student_operations.program_shift' => ['students.courses.subjects', 'students.change-course'],
        'student_operations.student_id_changes' => ['students.update-id', 'students.undo-id-change'],
        'student_operations.permanent_delete' => ['students.force-destroy'],
    ];

    public function __construct(private Router $router) {}

    /**
     * `permitted` describes the workflow-level gate only, not access to any record.
     *
     * @return array{version: 1, features: array<string, array{supported: bool, permitted: bool}>}
     */
    public function forUser(User $user): array
    {
        $token = $user->currentAccessToken();
        $mayRead = EnsureMobileApiAbility::tokenAllows($token, (string) config('api.abilities.read', 'mobile:read'));
        $mayWrite = EnsureMobileApiAbility::tokenAllows($token, (string) config('api.abilities.write', 'mobile:write'));

        $viewStudent = AdministratorPermissionChecker::userHasAnyPermission($user, ['ViewAny:Student', 'View:Student'], self::REGISTRAR_ROLES);
        $updateStudent = AdministratorPermissionChecker::userHasAnyPermission($user, 'Update:Student', self::REGISTRAR_ROLES);
        $createStudent = AdministratorPermissionChecker::userHasAnyPermission($user, 'Create:Student', self::REGISTRAR_ROLES);

        // Match AdministratorGradeReleaseController's distinct release and clearance checks.
        $privileged = in_array($user->role, [UserRole::Developer, UserRole::SuperAdmin, UserRole::Admin], true);
        $academicAdministrator = $user->isAdministrative() || in_array($user->role, [UserRole::Registrar, UserRole::AssistantRegistrar], true);
        $gradeRelease = $privileged || ($academicAdministrator && $user->can('Update:Student'));
        $gradeClearance = $privileged || $user->can('manage_clearance');

        $permitted = [
            'student_documents.hub' => $mayRead && $viewStudent,
            'student_documents.dossier' => $mayRead && $viewStudent,
            'student_documents.review' => $mayWrite && $updateStudent,
            'grades.release' => $mayWrite && $gradeRelease,
            'grades.clearance' => $mayWrite && $gradeClearance,
            'student_operations.batch_import' => $mayWrite && $createStudent,
            'student_operations.bulk_email' => $mayWrite && AdministratorPermissionChecker::userHasAnyPermission(
                $user,
                ['ViewAny:Student', 'Update:Student'],
                [...self::REGISTRAR_ROLES, UserRole::StudentAffairsOfficer],
            ),
            'student_operations.duplicates_scan' => $mayRead && $user->canAccessAdminPortal(),
            'student_operations.duplicates_merge' => $mayRead && $mayWrite && $user->canAccessAdminPortal(),
            'student_operations.program_shift' => $mayRead && $mayWrite && $updateStudent,
            'student_operations.student_id_changes' => $mayWrite && $updateStudent,
            'student_operations.permanent_delete' => $mayWrite && AdministratorPermissionChecker::userHasAnyPermission(
                $user,
                ['ForceDelete:Student', 'ForceDeleteAny:Student'],
                [UserRole::Admin],
            ),
        ];

        $features = [];
        foreach (self::API_ROUTES as $feature => $routeNames) {
            $features[$feature] = [
                'supported' => $this->router->has(array_map(static fn (string $route): string => 'api.v1.admin.'.$route, $routeNames)),
                'permitted' => $permitted[$feature],
            ];
        }

        return ['version' => 1, 'features' => $features];
    }
}
