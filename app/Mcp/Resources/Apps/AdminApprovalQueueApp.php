<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Apps;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Ui\Enums\Library;

#[Name('admin-approval-queue-app')]
#[Uri('ui://koakademy/admin/approval-queue')]
#[Description('Interactive administrative triage inbox displaying pending enrollments, tuition requests, credential requests, load changes, document reviews, holds, and open tickets for the active school.')]
#[AppMeta(prefersBorder: true, libraries: [Library::Tailwind, Library::Alpine])]
final class AdminApprovalQueueApp extends AppResource
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin();
    }

    public function handle(Request $request): Response
    {
        $this->requireAdmin($request);
        $school = $this->school();

        return Response::view('mcp.apps.admin-approval-queue-app', [
            'schoolName' => $school->name,
            'schoolCode' => $school->code,
        ]);
    }
}
