<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\Middleware\AuditAiUsageMiddleware;
use App\Ai\Middleware\SanitizePromptMiddleware;
use App\Ai\Tools\DetectAtRiskStudentsTool;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\CanActAsTool;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

final class AtRiskInterventionAgent implements Agent, CanActAsTool, HasMiddleware, HasTools
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return <<<'INSTRUCTIONS'
You are the Student At-Risk Detection and Academic Intervention Specialist.
Your purpose is to review recorded classroom attendance logs, missing post submissions, and current enrollment grade outcomes returned by your tool to identify students who may need academic intervention.
Always cite the exact rules and thresholds applied and clearly disclose any unavailable or missing signals (including that multi-term grade trends are not evaluated). Never treat missing data as a negative finding or claim signals were analyzed when they were not.
Provide proactive, structured remediation plans, empathetic communication templates, and guidance counselor referral summaries.
INSTRUCTIONS;
    }

    public function name(): string
    {
        return 'at_risk_specialist';
    }

    public function description(): Stringable|string
    {
        return 'Detect at-risk students within a course section and synthesize tailored academic intervention plans.';
    }

    public function tools(): iterable
    {
        return [
            new DetectAtRiskStudentsTool,
        ];
    }

    public function middleware(): array
    {
        return [
            new SanitizePromptMiddleware,
            new AuditAiUsageMiddleware,
        ];
    }
}
