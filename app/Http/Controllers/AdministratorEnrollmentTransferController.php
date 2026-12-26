<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\EnrollmentTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

final class AdministratorEnrollmentTransferController extends Controller
{
    public function __construct(
        private readonly EnrollmentTransferService $transferService,
    ) {}

    public function index(StudentEnrollment $enrollment): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $this->canManageTransfer($user, $enrollment), 403);

        return response()->json($this->transferService->options($enrollment));
    }

    public function preview(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $this->canManageTransfer($user, $enrollment), 403);

        $validated = $request->validate([
            'transfer_type' => ['required', 'string', 'in:section_transfer,program_shift'],
            'target_section' => ['required_if:transfer_type,section_transfer', 'nullable', 'string', 'max:80'],
            'target_course_id' => ['required_if:transfer_type,program_shift', 'nullable', 'integer', 'exists:courses,id'],
            'target_year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'reconcile_curriculum' => ['sometimes', 'boolean'],
            'fee_schedule_version_id' => ['nullable', 'integer', 'exists:fee_schedule_versions,id'],
            'approved_miscellaneous_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'approved_overall_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'force_overload' => ['boolean'],
        ]);

        try {
            if ($validated['transfer_type'] === 'section_transfer') {
                return response()->json(
                    $this->transferService->previewSectionTransfer(
                        $enrollment,
                        (string) $validated['target_section'],
                        (bool) ($validated['force_overload'] ?? false),
                    ),
                );
            }

            return response()->json(
                $this->transferService->previewProgramShift(
                    enrollment: $enrollment,
                    targetCourseId: (int) $validated['target_course_id'],
                    targetYearLevel: isset($validated['target_year_level']) ? (int) $validated['target_year_level'] : null,
                    reconcileCurriculum: (bool) ($validated['reconcile_curriculum'] ?? true),
                    feeScheduleVersionId: isset($validated['fee_schedule_version_id']) ? (int) $validated['fee_schedule_version_id'] : null,
                    approvedMiscellaneousFee: array_key_exists('approved_miscellaneous_fee', $validated) && $validated['approved_miscellaneous_fee'] !== null
                        ? (float) $validated['approved_miscellaneous_fee']
                        : null,
                    approvedOverallTotal: array_key_exists('approved_overall_total', $validated) && $validated['approved_overall_total'] !== null
                        ? (float) $validated['approved_overall_total']
                        : null,
                ),
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function transferSection(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $this->canManageTransfer($actor, $enrollment), 403);

        $validated = $request->validate([
            'target_section' => ['required', 'string', 'max:80'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'force_overload' => ['boolean'],
        ]);

        try {
            $log = $this->transferService->executeSectionTransfer(
                enrollment: $enrollment,
                targetSection: (string) $validated['target_section'],
                reason: (string) $validated['reason'],
                actor: $actor,
                forceOverload: (bool) ($validated['force_overload'] ?? false),
            );
            $log->load(['fromCourse:id,code,title', 'toCourse:id,code,title', 'performedBy:id,name']);

            return response()->json([
                'transfer' => $this->transferService->serialize($log),
                'message' => sprintf(
                    'Transferred student to Section %s (%d class%s reassigned).',
                    $log->to_section,
                    $log->reassigned_classes_count,
                    $log->reassigned_classes_count === 1 ? '' : 'es',
                ),
            ]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function shiftProgram(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $this->canManageTransfer($actor, $enrollment), 403);

        $validated = $request->validate([
            'target_course_id' => ['required', 'integer', 'exists:courses,id'],
            'target_year_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            'target_section' => ['nullable', 'string', 'max:80'],
            'reconcile_curriculum' => ['boolean'],
            'force_overload' => ['boolean'],
            'confirm_grade_loss' => ['boolean'],
            'fee_schedule_version_id' => ['nullable', 'integer', 'exists:fee_schedule_versions,id'],
            'approved_miscellaneous_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'approved_overall_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'expected_new_tuition_total' => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'confirm_fee_change' => ['boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $log = $this->transferService->executeProgramShift(
                enrollment: $enrollment,
                targetCourseId: (int) $validated['target_course_id'],
                reason: (string) $validated['reason'],
                actor: $actor,
                targetYearLevel: isset($validated['target_year_level']) ? (int) $validated['target_year_level'] : null,
                targetSection: isset($validated['target_section']) ? (string) $validated['target_section'] : null,
                reconcileCurriculum: (bool) ($validated['reconcile_curriculum'] ?? true),
                forceOverload: (bool) ($validated['force_overload'] ?? false),
                confirmGradeLoss: (bool) ($validated['confirm_grade_loss'] ?? false),
                feeScheduleVersionId: isset($validated['fee_schedule_version_id']) ? (int) $validated['fee_schedule_version_id'] : null,
                approvedMiscellaneousFee: array_key_exists('approved_miscellaneous_fee', $validated) && $validated['approved_miscellaneous_fee'] !== null
                    ? (float) $validated['approved_miscellaneous_fee']
                    : null,
                approvedOverallTotal: array_key_exists('approved_overall_total', $validated) && $validated['approved_overall_total'] !== null
                    ? (float) $validated['approved_overall_total']
                    : null,
                expectedNewTuitionTotal: array_key_exists('expected_new_tuition_total', $validated) && $validated['expected_new_tuition_total'] !== null
                    ? (float) $validated['expected_new_tuition_total']
                    : null,
                confirmFeeChange: (bool) ($validated['confirm_fee_change'] ?? false),
            );
            $log->load(['fromCourse:id,code,title', 'toCourse:id,code,title', 'performedBy:id,name']);

            return response()->json([
                'transfer' => $this->transferService->serialize($log),
                'message' => sprintf(
                    'Program shifted from %s to %s (%d subject%s credited).',
                    $log->fromCourse?->code ?? 'previous',
                    $log->toCourse?->code ?? 'target',
                    $log->credited_subjects_count,
                    $log->credited_subjects_count === 1 ? '' : 's',
                ),
            ]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    private function canManageTransfer(User $user, StudentEnrollment $enrollment): bool
    {
        if ($user->can('update', $enrollment) || $user->can('Update:StudentEnrollment')) {
            return true;
        }

        return in_array($user->role, [
            UserRole::Developer,
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::Registrar,
            UserRole::AssistantRegistrar,
            UserRole::Dean,
            UserRole::AssociateDean,
            UserRole::DepartmentHead,
            UserRole::ProgramChair,
            UserRole::Cashier,
            UserRole::AccountingOfficer,
            UserRole::BursarOfficer,
        ], true);
    }
}
