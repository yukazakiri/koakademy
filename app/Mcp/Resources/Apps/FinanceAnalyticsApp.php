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

#[Name('finance-analytics-app')]
#[Uri('ui://koakademy/analytics/finance')]
#[Description('Interactive finance analytics explorer showing school-scoped collections, receivables, scholarships, fee breakdowns, and transaction provenance for authorized finance administrators.')]
#[AppMeta(prefersBorder: true, libraries: [Library::Tailwind, Library::Alpine])]
final class FinanceAnalyticsApp extends AppResource
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForAdmin(['View:Cashier', 'view_tuition_fees', 'view_payments']);
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission(
            $user,
            ['View:Cashier', 'view_tuition_fees', 'view_payments'],
            'You are not permitted to access financial analytics.'
        );
        $school = $this->school();

        return Response::view('mcp.apps.finance-analytics-app', [
            'schoolName' => $school->name,
            'schoolCode' => $school->code,
        ]);
    }
}
