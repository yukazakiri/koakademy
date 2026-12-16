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

#[Name('scheduling-utilization-app')]
#[Uri('ui://koakademy/analytics/scheduling')]
#[Description('Interactive room utilization heatmap, conflict triage table, and unscheduled class summary for school administrators.')]
#[AppMeta(prefersBorder: true, libraries: [Library::Tailwind, Library::Alpine])]
final class SchedulingUtilizationApp extends AppResource
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin('ViewAny:Classes');
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'ViewAny:Classes', 'You are not permitted to access scheduling utilization analytics.');
        $school = $this->school();

        return Response::view('mcp.apps.scheduling-utilization-app', [
            'schoolName' => $school->name,
            'schoolCode' => $school->code,
        ]);
    }
}
