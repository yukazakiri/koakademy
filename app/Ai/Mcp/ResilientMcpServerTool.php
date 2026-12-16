<?php

declare(strict_types=1);

namespace App\Ai\Mcp;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\McpServerTool;
use Laravel\Ai\Tools\Request;
use Throwable;

/**
 * The framework's MCP server tool wrapper, with permission failures reported
 * to the model instead of aborting the turn and strict human-approval enforcement
 * for destructive / high-impact operations.
 */
final class ResilientMcpServerTool extends McpServerTool
{
    /**
     * Tools that must NEVER be auto-approved regardless of session or request flags.
     *
     * @var list<string>
     */
    private const array NEVER_AUTO_APPROVE_TOOLS = [
        'ApplyApprovedCurriculumImportTool',
        'UpdateSubjectEnrollmentGradeTool',
        'DropStudentSubjectEnrollmentTool',
        'PreviewAndApplyTuitionAdjustmentBatchTool',
        'PreviewAndMergeDuplicateStudentsTool',
        'ManageGradeReleaseTool',
        'AuditAndConfirmStagedImportTool',
        'EncodeAndSubmitClassGradesTool',
    ];

    /**
     * Actions on multi-action tools that must NEVER be auto-approved.
     *
     * @var list<string>
     */
    private const array NEVER_AUTO_APPROVE_ACTIONS = [
        'archive',
        'soft_delete',
        'delete',
        'delete_class',
        'drop',
        'update_grade',
        'transfer_records',
        'transfer_to_student',
        'commit',
        'publish',
        'unpublish',
        'merge',
        'apply',
        'batch_apply',
        'publish_term',
        'bulk_remind',
    ];

    /**
     * Explicit read-only actions per multi-action MCP tool.
     *
     * Single-action mutating tools ignore any supplied `action` parameter and
     * MUST NOT appear here; otherwise passing `action: "preview"` would bypass
     * human approval on destructive mutations.
     *
     * @var array<string, list<string>>
     */
    private const array READ_ONLY_ACTIONS_BY_TOOL = [
        'ManageStudentTool' => ['get'],
        'ManageEnrollmentTool' => ['get'],
        'ManageSubjectEnrollmentTool' => ['get'],
        'ManageClassScheduleTool' => ['get'],
        'ManageCurriculumSubjectTool' => ['get'],
        'ManageRoomTool' => ['get'],
        'ManageHelpTicketTool' => ['list', 'get'],
        'ManageStudentHoldsTool' => ['list'],
        'ManageGradeReleaseTool' => ['status', 'preview_publish'],
        'ManageTuitionUpdateRequestTool' => ['list', 'preview'],
        'PreviewAndApplyTuitionAdjustmentBatchTool' => ['preview'],
        'ManageEnrollmentLoadChangeTool' => ['list', 'preview'],
        'ManageStudentDocumentReviewTool' => ['list', 'dossier', 'cohort_stats'],
        'ManageCredentialRequestTool' => ['list'],
        'ResolveScheduleConflictTool' => ['suggest'],
        'PreviewAndMergeDuplicateStudentsTool' => ['list_clusters', 'preview'],
        'AuditAndConfirmStagedImportTool' => ['inspect'],
        'TransferStudentSectionTool' => ['preview'],
        'EncodeAndSubmitClassGradesTool' => ['preview'],
        'PlanAndSubmitContinuingEnrollmentTool' => ['preview'],
    ];

    public function handle(Request $request): string
    {
        try {
            return parent::handle($request);
        } catch (Throwable $e) {
            return (string) json_encode([
                'error' => true,
                'denied' => $e instanceof AuthorizationException,
                'tool' => $this->tool->name(),
                'message' => $e->getMessage(),
                'guidance' => $e instanceof AuthorizationException
                    ? 'This account is not permitted to perform that action. Report the missing permission; do not substitute a guess or another tool.'
                    : 'The tool could not be completed. Report the failure; do not retry repeatedly or substitute a guess.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $toolClass = get_class($this->tool);
        $toolName = class_basename($toolClass);
        $rawAction = $request['action'] ?? '';
        $action = is_scalar($rawAction) ? mb_strtolower((string) $rawAction) : '';
        $trimmedAction = mb_trim($action);

        $readOnlyActions = self::READ_ONLY_ACTIONS_BY_TOOL[$toolName] ?? [];
        if ($action !== '' && in_array($action, $readOnlyActions, true)) {
            return false;
        }

        $isHighImpact = in_array($toolName, self::NEVER_AUTO_APPROVE_TOOLS, true)
            || in_array($trimmedAction, self::NEVER_AUTO_APPROVE_ACTIONS, true);

        // Non-destructive auto-approve is strictly opt-in for verified admins when enabled in config.
        if (! $isHighImpact && $this->mayAutoApproveNonDestructive()) {
            return false;
        }

        return match ($toolName) {
            'EnrollStudentSubjectTool' => Approval::required(
                'Enroll student into subject(s) or create official student enrollment record? This will modify academic registration.'
            ),
            'DropStudentSubjectEnrollmentTool' => Approval::required(
                'Drop student from enrolled subject? This will adjust academic units and fee assessment.'
            ),
            'AdvanceEnrollmentStepTool' => Approval::required(
                'Advance student enrollment step in the institutional registration pipeline?'
            ),
            'VerifyEnrollmentRequirementTool' => Approval::required(
                'Confirm verification of official enrollment document/requirement?'
            ),
            'UpdateSubjectEnrollmentGradeTool' => Approval::required(
                'Update subject grade on student record? This modifies official transcripts.'
            ),
            'UpdateEnrollmentRemarksTool' => Approval::required(
                'Update official administrative remarks on enrollment record?'
            ),
            'ManageStudentTool' => Approval::required(
                'Perform student record modification, soft-delete, restore, or cross-student transfer?'
            ),
            'ManageEnrollmentTool' => Approval::required(
                'Create, update, cancel, soft-delete, restore, or transfer student enrollment record? This will modify official registration.'
            ),
            'ManageSubjectEnrollmentTool' => Approval::required(
                'Enroll, drop, update grades, modify fees, delete, or transfer subject enrollment? This modifies official coursework.'
            ),
            'TransferStudentSectionTool' => Approval::required(
                'Transfer student to another class section?'
            ),
            'ManageClassScheduleTool' => Approval::required(
                'Modify class schedule or timetable assignment?'
            ),
            'ManageCurriculumSubjectTool' => Approval::required(
                'Modify curriculum subject catalog?'
            ),
            'ManageRoomTool' => Approval::required(
                'Create, update, or modify institutional room or facility record?'
            ),
            'ApplyApprovedCurriculumImportTool' => Approval::required(
                'Apply approved curriculum import to institution records?'
            ),
            'ManageStudentHoldsTool',
            'ManageGradeReleaseTool',
            'ManageTuitionUpdateRequestTool',
            'PreviewAndApplyTuitionAdjustmentBatchTool',
            'ManageEnrollmentLoadChangeTool',
            'ManageStudentDocumentReviewTool',
            'ManageCredentialRequestTool',
            'ResolveScheduleConflictTool',
            'PreviewAndMergeDuplicateStudentsTool',
            'AuditAndConfirmStagedImportTool',
            'ManageHelpTicketTool',
            'RecordClassAttendanceSessionTool',
            'ManageClassPostTool',
            'GradeAssignmentSubmissionTool',
            'EncodeAndSubmitClassGradesTool' => Approval::required(
                "Confirm executing {$toolName} ({$action})? This action modifies institutional records."
            ),
            'PlanAndSubmitContinuingEnrollmentTool' => Approval::required(
                'Submit your continuing enrollment plan for Registrar review?'
            ),
            'ManageMyCredentialRequestTool' => Approval::required(
                $action !== ''
                    ? "Confirm student credential request action ({$action})?"
                    : 'Submit or cancel your student credential request?'
            ),
            'ManageMyHelpTicketTool' => Approval::required(
                $action !== ''
                    ? "Confirm student help ticket action ({$action})?"
                    : 'Create or reply to your campus help ticket?'
            ),
            'ToggleCampusEventRsvpTool' => Approval::required(
                'Update your campus event RSVP response?'
            ),
            default => false,
        };
    }

    private function mayAutoApproveNonDestructive(): bool
    {
        if (! (bool) config('ai.mcp.allow_non_destructive_auto_approve', false)) {
            return false;
        }

        $user = Auth::user();
        if (! $user instanceof User || ! $user->isMcpAdmin()) {
            return false;
        }

        return (bool) session('ai_auto_approve_actions', false)
            || request()->boolean('auto_approve', false);
    }
}
