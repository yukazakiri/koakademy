<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Mcp\McpOAuth;
use App\Mcp\ModuleMcpRegistry;
use App\Services\CurriculumCapabilityResolver;
use App\Services\GeneralSettingsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Passport\AccessToken;
use Laravel\Sanctum\PersonalAccessToken;

#[Description('Get the authenticated account, persona, selected school, current academic period, and MCP capabilities. Call this before working with school records.')]
#[IsReadOnly]
final class GetMyContextTool extends Tool
{
    use AuthorizesMcpRequests;

    public function __construct(
        private ?CurriculumCapabilityResolver $curriculumCapabilities = null,
        private ?GeneralSettingsService $settings = null,
    ) {
        $this->curriculumCapabilities ??= app(CurriculumCapabilityResolver::class);
        $this->settings ??= app(GeneralSettingsService::class);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        $school = $this->school();
        $token = $user->currentAccessToken();
        $hasWriteAbility = $this->tokenHasExplicitAbility($user, (string) config('api.mcp.abilities.write', 'mcp:write'));
        $hasStudentActionAbility = $this->tokenHasExplicitAbility($user, (string) config('api.mcp.abilities.student_action', McpOAuth::STUDENT_ACTION));
        $canWrite = $this->settings->isMcpWriteEnabled() && McpOAuth::userMayWrite($user) && $hasWriteAbility;
        $canStudentAction = $this->settings->isMcpStudentSelfServiceEnabled() && $user->isStudentRole() && $hasStudentActionAbility;

        $persona = $user->isMcpAdmin()
            ? 'admin'
            : ($user->isFaculty() ? 'faculty' : ($user->isStudentRole() ? 'student' : 'other'));

        return Response::structured([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role->value,
                'persona' => $persona,
            ],
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
            ],
            'academic_period' => [
                'school_year' => $this->settings->getCurrentSchoolYearString(),
                'semester' => $this->settings->getCurrentSemester(),
            ],
            'mcp' => [
                'token_name' => $token instanceof AccessToken ? 'OAuth connection' : ($token instanceof PersonalAccessToken ? $token->name : null),
                'abilities' => $token instanceof AccessToken ? array_values(array_filter([
                    'mcp:read',
                    $hasWriteAbility ? 'mcp:write' : null,
                    $hasStudentActionAbility ? McpOAuth::STUDENT_ACTION : null,
                ])) : ($token instanceof PersonalAccessToken ? $token->abilities : []),
                'can_write' => $canWrite,
                'can_student_action' => $canStudentAction,
            ],
            'curriculum_capabilities' => $this->curriculumCapabilities->forSchool($school)->values()->all(),
            'active_modules' => app(ModuleMcpRegistry::class)->activeModuleSummaryFor($user),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
