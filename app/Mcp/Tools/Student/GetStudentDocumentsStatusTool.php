<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Student;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Services\StudentDocumentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Inspect the authenticated student\'s required admissions/registrar document checklist and verification status (verified, pending, missing, rejected, waived). Strictly self-scoped.')]
#[IsReadOnly]
final class GetStudentDocumentsStatusTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(private ?StudentDocumentService $documents = null)
    {
        $this->documents ??= app(StudentDocumentService::class);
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

        $student = $this->resolveStudentForCaller($user);

        return Response::structured([
            'student_id' => $student->id,
            'dossier' => $this->documents->dossierFor($student, forStudentPortal: true, forAdminApi: false),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
