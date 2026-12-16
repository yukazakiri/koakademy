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

#[Name('executive-analytics-app')]
#[Uri('ui://koakademy/analytics/executive')]
#[Description('Interactive executive analytics dashboard displaying live campus KPIs, enrollment trends, demographics, clearances, and data quality alerts for administrators.')]
#[AppMeta(prefersBorder: true, libraries: [Library::Tailwind, Library::Alpine])]
final class ExecutiveAnalyticsApp extends AppResource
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

        return Response::view('mcp.apps.executive-analytics-app', [
            'schoolName' => $school->name,
            'schoolCode' => $school->code,
        ]);
    }
}
