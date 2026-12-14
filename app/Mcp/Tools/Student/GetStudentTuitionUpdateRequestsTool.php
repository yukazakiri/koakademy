<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\StudentTuitionUpdateRequest;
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

#[Description('List the authenticated student\'s submitted tuition/billing update requests and their review status. Respects the student-tuition feature flag. Strictly self-scoped.')]
#[IsReadOnly]
final class GetStudentTuitionUpdateRequestsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentFinanceAccessService $financeAccess = null)
    {
        $this->financeAccess ??= app(StudentFinanceAccessService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForStudent();
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        if (! $user->isStudentRole()) {
            throw new AuthorizationException('This tool is restricted to students.');
        }

        if (! $this->financeAccess->isEnabledForUser($user)) {
            throw new AuthorizationException('Student tuition and finance features are currently disabled for your account.');
        }

        $student = $this->resolveStudentForCaller($user);

        $requests = StudentTuitionUpdateRequest::query()
            ->where('student_id', $student->id)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (StudentTuitionUpdateRequest $r): array => [
                'id' => $r->id,
                'school_year' => $r->school_year,
                'semester' => $r->semester,
                'concern_type' => $r->concern_type,
                'status' => $r->status,
                'amount' => $r->amount !== null ? (float) $r->amount : null,
                'receipt_number' => $r->receipt_number,
                'details' => $r->details,
                'resolution_note' => $r->resolution_note,
                'created_at' => $r->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'student_id' => $student->id,
            'count' => count($requests),
            'requests' => $requests,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
