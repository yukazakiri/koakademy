<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\User;
use App\Services\Ai\InstitutionEntityResolver;
use App\Services\Ai\StudentFinancialSummaryService;
use App\Services\Audit\SensitiveAccess;
use App\Services\StudentFinanceAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get a student\'s real tuition assessment, outstanding balance, and payment history. Students automatically resolve their own record when student finance access is enabled; staff require finance permissions.')]
#[IsReadOnly]
final class GetStudentFinancialSummaryTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?StudentFinancialSummaryService $summary = null,
        private ?InstitutionEntityResolver $entities = null,
    ) {
        $this->summary ??= app(StudentFinancialSummaryService::class);
        $this->entities ??= app(InstitutionEntityResolver::class);
    }

    public function shouldRegister(): bool
    {
        $user = $this->currentRegistrationUser();
        if ($user instanceof User && $user->isStudentRole()) {
            return $user->suspended_at === null && app(StudentFinanceAccessService::class)->isEnabledForUser($user);
        }

        return $this->canRegisterForAdmin(['View:Cashier', 'view_tuition_fees']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);

        if ($user->isStudentRole()) {
            if (! app(StudentFinanceAccessService::class)->isEnabledForUser($user)) {
                throw new AuthorizationException('Student tuition and financial viewing is currently disabled for your account.');
            }
        } else {
            if (! $user->isMcpAdmin()) {
                throw new AuthorizationException('You are not permitted to view tuition, balances, or payment records.');
            }

            $this->requireAnyPermission(
                $user,
                ['View:Cashier', 'view_tuition_fees'],
                'You are not permitted to view tuition, balances, or payment records.'
            );
        }

        $validated = $request->validate([
            'student' => ['nullable', 'string', 'max:120'],
            'student_id' => ['nullable'],
            'school_year' => ['nullable', 'string', 'max:20'],
            'semester' => ['nullable', 'integer', 'in:1,2,3'],
            'include_payments' => ['nullable', 'boolean'],
            'payment_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        if ($user->isStudentRole()) {
            $rawStudentId = $validated['student_id'] ?? $validated['student'] ?? null;
            $student = $this->resolveStudentForCaller($user, is_numeric($rawStudentId) ? (int) $rawStudentId : null);

            if (filled($rawStudentId) && ! is_numeric($rawStudentId)) {
                $needle = mb_strtolower(mb_trim((string) $rawStudentId));
                $matchesSelf = $needle === mb_strtolower((string) $student->student_id)
                    || $needle === mb_strtolower((string) $student->email)
                    || $needle === mb_strtolower((string) $student->full_name);

                if (! $matchesSelf) {
                    throw new AuthorizationException('Students can only access their own financial records.');
                }
            }
        } else {
            $identifier = $validated['student'] ?? $validated['student_id'] ?? null;

            if (blank($identifier)) {
                throw new ValidationException(
                    Validator::make([], ['student' => 'A student number, name, or email is required.']),
                );
            }

            $student = $this->entities->student($identifier, $this->school());
        }

        $summary = $this->summary->summarize(
            student: $student,
            schoolYear: $validated['school_year'] ?? null,
            semester: isset($validated['semester']) ? (int) $validated['semester'] : null,
            includePayments: (bool) ($validated['include_payments'] ?? true),
            paymentLimit: (int) ($validated['payment_limit'] ?? 10),
        );

        SensitiveAccess::record($user, 'student_finance_viewed', $student, ['tool_name' => 'get-student-financial-summary-tool']);

        return Response::structured($summary);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'student' => $schema->string()->max(120)->description('Student number, full name, or email (staff only; students automatically resolve themselves).'),
            'student_id' => $schema->string()->description('Alias for "student"; accepts the internal student record ID as well.'),
            'school_year' => $schema->string()->max(20)->description('Optional school year filter (e.g. 2026-2027). Omit to return every term on record.'),
            'semester' => $schema->integer()->enum([1, 2, 3])->description('Optional semester filter (1, 2, or 3).'),
            'include_payments' => $schema->boolean()->description('Include the payment history list. Default true.'),
            'payment_limit' => $schema->integer()->min(1)->max(50)->description('Maximum payment records to return. Default 10.'),
        ];
    }
}
