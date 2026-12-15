<?php

declare(strict_types=1);

namespace App\Mcp\Prompts\Admin;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('financial-reconciliation')]
#[Description('Guided finance workflow for reviewing collections, outstanding receivables, pending tuition update requests, and previewing ledger adjustments safely.')]
final class FinancialReconciliationPrompt extends Prompt
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Cashier', 'view_tuition_fees', 'view_payments', 'manage_tuition_fees']);
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument(name: 'range', description: 'Optional provenance window (today, 7d, 30d, term).', required: false),
        ];
    }

    /** @return array<int, Response> */
    public function handle(Request $request): array
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission(
            $user,
            ['View:Cashier', 'view_tuition_fees', 'view_payments', 'manage_tuition_fees'],
            'You are not permitted to run financial reconciliation workflows.'
        );
        $school = $this->school();
        $range = (string) ($request->get('range') ?: '30d');

        return [
            Response::text(
                "You are supporting financial reconciliation for {$school->name} ({$school->code}). Never invent payment totals, always capture state_hash from preview before committing tuition adjustments, and require explicit administrator confirmation for any ledger mutation."
            )->asAssistant(),
            Response::text(<<<TEXT
Execute a financial reconciliation review (window: {$range}):
1. Call `get-campus-analytics-tool` with `category="finance"` for headline assessed tuition, adjustments, collections, and collection efficiency.
2. Call `get-finance-analytics-report-tool` with `report="transaction_provenance"` and `range="{$range}"`, then `report="outstanding_balances"`.
3. Call `manage-tuition-update-request-tool` with `action="list"` and `status="pending"` to surface unresolved student billing disputes or missing receipts.
4. For any suspect student account, call `investigate-student-finances-tool` to detect ledger balance desynchronization.
5. Present reconciled totals, anomalies, and proposed adjustments. Only run `preview-and-apply-tuition-adjustment-batch-tool` with `action="preview"` first, and wait for explicit approval before `action="commit"` with `confirm=true`.
TEXT),
        ];
    }
}
