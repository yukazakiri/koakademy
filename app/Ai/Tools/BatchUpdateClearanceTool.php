<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\Student;
use App\Models\StudentClearance;
use App\Services\Audit\AuditEventContext;
use App\Services\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class BatchUpdateClearanceTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function description(): Stringable|string
    {
        return 'Sign off and resolve academic clearance holds for a batch of students. Requires registrar supervisor confirmation before committing.';
    }

    public function handle(Request $request): Stringable|string
    {
        $user = Auth::user();

        if (! $user || (! $user->hasRole('super_admin') && ! $user->can('manage_clearance'))) {
            return json_encode([
                'error' => true,
                'message' => 'Unauthorized: This tool requires the manage_clearance permission.',
            ], JSON_PRETTY_PRINT);
        }

        $validated = $request->validate([
            'clearance_ids' => 'required|array|min:1|max:500',
            'clearance_ids.*' => 'required|integer|min:1|distinct',
            'remarks' => 'nullable|string|max:500',
        ]);

        $tenant = app(TenantContext::class);
        $schoolId = $tenant->getCurrentSchoolId();
        if ($schoolId === null || ! $tenant->canAccessOrganization($schoolId)) {
            return json_encode(['error' => true, 'message' => 'Select an authorized school before clearing student records.'], JSON_PRETTY_PRINT);
        }

        $updatedCount = AuditEventContext::withAiTool(self::class, fn () => DB::transaction(function () use ($validated, $schoolId, $user): ?int {
            // Lock the students first, then their clearances. Every requested
            // record must belong to the active school; partial batches are refused.
            $studentIds = Student::query()->where('school_id', $schoolId)
                ->whereHas('clearances', fn ($query) => $query->whereIn('id', $validated['clearance_ids']))
                ->lockForUpdate()->pluck('id');
            $clearances = StudentClearance::query()->whereIn('id', $validated['clearance_ids'])
                ->whereIn('student_id', $studentIds)->lockForUpdate()->get();
            if ($clearances->count() !== count($validated['clearance_ids'])) {
                activity('ai-action')->causedBy($user)->event('clearance_batch_denied')
                    ->withProperties(['outcome' => 'denied', 'requested_count' => count($validated['clearance_ids'])])
                    ->log('AI clearance batch refused outside authorized school scope');

                return null;
            }

            foreach ($clearances as $clearance) {
                $clearance->markAsCleared($user->name, $validated['remarks'] ?? 'Cleared via AI Registrar Auditor upon supervisor verification.');
            }

            return $clearances->count();
        }));

        if ($updatedCount === null) {
            return json_encode(['error' => true, 'message' => 'One or more clearance records are unavailable in the selected school. No records were changed.'], JSON_PRETTY_PRINT);
        }

        return json_encode([
            'success' => true,
            'cleared_records_count' => $updatedCount,
            'message' => "Successfully resolved {$updatedCount} clearance holds.",
        ], JSON_PRETTY_PRINT);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'clearance_ids' => $schema->array()->items($schema->integer())->required(),
            'remarks' => $schema->string(),
        ];
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $count = count($request['clearance_ids'] ?? []);

        return Approval::required(
            "Signing off on {$count} clearance records will release administrative holds and permit students to register or receive official diplomas."
        );
    }
}
