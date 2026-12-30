<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Audit\SensitiveAccess;
use App\Services\EnrollmentBillingService;
use App\Services\StudentFinanceAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the actual statement-of-account summary for an enrollment. Students may inspect their own enrollment SOA when student finance access is enabled; staff require finance permissions.')]
#[IsReadOnly]
final class GetStatementOfAccountTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?EnrollmentBillingService $billing = null)
    {
        $this->billing ??= app(EnrollmentBillingService::class);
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
        $school = $this->school();

        if ($user->isStudentRole()) {
            if (! app(StudentFinanceAccessService::class)->isEnabledForUser($user)) {
                throw new AuthorizationException('Student tuition and statement-of-account viewing is currently disabled for your account.');
            }

            $student = $this->resolveStudentForCaller($user);
            $validated = $request->validate(['enrollment_id' => ['nullable', 'integer', 'min:1']]);

            $query = StudentEnrollment::query()
                ->where('school_id', $school->id)
                ->with([
                    'student:id,student_id,first_name,middle_name,last_name,suffix',
                    'studentTuition',
                    'additionalFees:id,enrollment_id,amount',
                ]);

            if (isset($validated['enrollment_id'])) {
                $enrollment = $query->find($validated['enrollment_id']);
                if (! $enrollment instanceof StudentEnrollment || (int) $enrollment->student_id !== (int) $student->id) {
                    throw new AuthorizationException('Students can only view statements of account for their own enrollments.');
                }
            } else {
                $enrollment = $query->where('student_id', (string) $student->id)->latest('id')->first();
                if (! $enrollment instanceof StudentEnrollment) {
                    return Response::structured([
                        'statement_available' => false,
                        'message' => 'No enrollment record found for your account.',
                    ]);
                }
            }
        } else {
            if (! $user->isMcpAdmin()) {
                throw new AuthorizationException('You are not permitted to view statements of account.');
            }

            $this->requireAnyPermission(
                $user,
                ['View:Cashier', 'view_tuition_fees'],
                'You are not permitted to view statements of account.'
            );

            $validated = $request->validate(['enrollment_id' => ['required', 'integer', 'min:1']]);
            $enrollment = StudentEnrollment::query()
                ->where('school_id', $school->id)
                ->with([
                    'student:id,student_id,first_name,middle_name,last_name,suffix',
                    'studentTuition',
                    'additionalFees:id,enrollment_id,amount',
                ])
                ->findOrFail($validated['enrollment_id']);
        }

        if ($enrollment->studentTuition === null) {
            return Response::structured([
                'enrollment_id' => $enrollment->id,
                'statement_available' => false,
                'message' => 'No tuition assessment is available for this enrollment.',
            ]);
        }

        $summary = $this->billing->toSummaryArray(
            $enrollment->studentTuition,
            (float) $enrollment->additionalFees->sum('amount'),
        );

        SensitiveAccess::record($user, 'statement_of_account_response', $enrollment, ['tool_name' => 'get-statement-of-account-tool']);

        return Response::structured([
            'enrollment_id' => $enrollment->id,
            'statement_available' => true,
            'student' => $enrollment->student === null ? null : [
                'id' => $enrollment->student->id,
                'student_number' => (string) $enrollment->student->student_id,
                'name' => $enrollment->student->full_name,
            ],
            'academic_period' => [
                'school_year' => $enrollment->school_year,
                'semester' => $enrollment->semester,
            ],
            'summary' => $summary,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'enrollment_id' => $schema->integer()->min(1)->description('The internal enrollment ID. Optional for student callers (defaults to latest own enrollment).'),
        ];
    }
}
