<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enrollment\EnrollmentPolicyPreset;
use App\Enrollment\EnrollmentPolicyRegistry;
use App\Enrollment\EnrollmentPolicyRolloutService;
use App\Enums\NotificationChannel;
use App\Enums\PaymentMethod;
use App\Enums\SchoolLevel;
use App\Enums\StudentType;
use App\Enums\UserRole;
use App\Exceptions\ObservabilitySnapshotException;
use App\Features\DynamicEnrollmentPolicies;
use App\Http\Requests\Administrators\CleanSystemLogsRequest;
use App\Http\Requests\Administrators\FetchAiModelsRequest;
use App\Http\Requests\Administrators\PreviewEnrollmentEmailTemplateRequest;
use App\Http\Requests\Administrators\StoreSchoolRequest;
use App\Http\Requests\Administrators\TestAiConnectionRequest;
use App\Http\Requests\Administrators\TestObservabilityToolRequest;
use App\Http\Requests\Administrators\ToggleTrailRecordingRequest;
use App\Http\Requests\Administrators\UpdateAiSettingsRequest;
use App\Http\Requests\Administrators\UpdateApiManagementRequest;
use App\Http\Requests\Administrators\UpdateDocumentTemplateSettingsRequest;
use App\Http\Requests\Administrators\UpdateEnrollmentEmailTemplateRequest;
use App\Http\Requests\Administrators\UpdateEnrollmentPipelineRequest;
use App\Http\Requests\Administrators\UpdateFinanceDocumentSettingsRequest;
use App\Http\Requests\Administrators\UpdateGradingPolicyRequest;
use App\Http\Requests\Administrators\UpdateLogRetentionRequest;
use App\Http\Requests\Administrators\UpdateNewsletterSettingsRequest;
use App\Http\Requests\Administrators\UpdateObservabilityToolsRequest;
use App\Http\Requests\Administrators\UpdateSchoolCurriculumCapabilitiesRequest;
use App\Http\Requests\Administrators\UpdateSchoolLevelRequest;
use App\Http\Requests\Administrators\UpdateSchoolRequest;
use App\Http\Requests\Administrators\UpdateSchoolStatusRequest;
use App\Http\Requests\Administrators\UpdateSentrySettingsRequest;
use App\Http\Requests\Administrators\UpdateTuitionPaymentScheduleSettingsRequest;
use App\Http\Requests\Administrators\UpsertMcpServerRequest;
use App\Models\AnalyticsProviderInstance;
use App\Models\Course;
use App\Models\EnrollmentPolicy;
use App\Models\EnrollmentPolicyVersion;
use App\Models\GeneralSetting;
use App\Models\McpServer;
use App\Models\School;
use App\Models\SchoolCurriculumCapability;
use App\Models\User;
use App\Services\Ai\AiModelFetchService;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\McpServerService;
use App\Services\AnalyticsSettingsService;
use App\Services\ApplicationIntegrationSettingsService;
use App\Services\CurriculumCapabilityResolver;
use App\Services\Documents\DocumentTemplatePreviewService;
use App\Services\Documents\DocumentTemplateRegistry;
use App\Services\Documents\DocumentTemplateSettingsService;
use App\Services\EnrollmentEmailTemplatePreviewService;
use App\Services\EnrollmentEmailTemplateService;
use App\Services\EnrollmentPipelineService;
use App\Services\ErrorReportingService;
use App\Services\FacultyCustomFieldDefinitionService;
use App\Services\FinanceDocumentSettingsService;
use App\Services\GeneralSettingsService;
use App\Services\GradingSystemService;
use App\Services\IdentifierGenerator;
use App\Services\LogoConversionService;
use App\Services\LogRetentionService;
use App\Services\Newsletter\NewsletterProviderManager;
use App\Services\Newsletter\NewsletterSettingsService;
use App\Services\ObservabilityToolsSettingsService;
use App\Services\RegistrarReportingSettingsService;
use App\Services\SocialiteProviderService;
use App\Services\TuitionPaymentScheduleSettingsService;
use App\Settings\SiteSettings;
use App\Support\Analytics\AnalyticsProviderCatalog;
use App\Support\EnvironmentFileWriter;
use App\Support\IsoAlpha2CountryCodes;
use App\Support\SystemManagementPermissions;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Laravel\Pennant\Feature;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

final class AdministratorSystemManagementController extends Controller
{
    public function __construct(
        private readonly SiteSettings $siteSettings,
        private readonly EnrollmentPipelineService $enrollmentPipelineService
    ) {}

    public function index(): Response
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        $this->authorize('viewAny', GeneralSetting::class);

        return Inertia::render('administrators/system-management/index', [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url ?? null,
                'role' => $user->role?->getLabel() ?? 'Administrator',
                'permissions' => $user->getAllPermissionNames(),
            ],
            'access' => [
                'active_section' => null,
                'sections' => $this->getSectionAccessMap($user),
            ],
        ]);
    }

    public function school(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/school', 'school', 'viewSchool');
    }

    public function enrollmentPipeline(
        EnrollmentPolicyRegistry $registry,
        EnrollmentPolicyRolloutService $rollout,
        GeneralSettingsService $generalSettings,
    ): Response {
        $optionList = static fn (array $options): array => collect($options)
            ->map(fn (string $label, string|int $value): array => ['value' => (string) $value, 'label' => $label])
            ->values()
            ->all();
        $policyModels = EnrollmentPolicy::query()
            ->with(['school:id,name', 'course:id,code,title', 'activeVersion', 'versions' => fn ($query) => $query->latest('version')])
            ->orderBy('name')
            ->get();
        $permissionNames = $policyModels
            ->flatMap(fn (EnrollmentPolicy $policy) => $policy->versions)
            ->flatMap(fn (EnrollmentPolicyVersion $version) => collect(data_get($version->configuration, 'workflow.steps', []))->pluck('permission'))
            ->filter(fn (mixed $permission): bool => is_string($permission) && $permission !== '')
            ->unique()
            ->values();
        $rolesWithPolicyPermissions = $permissionNames->isEmpty()
            ? collect()
            : Role::query()
                ->whereHas('permissions', fn ($query) => $query->whereIn('name', $permissionNames))
                ->with(['permissions' => fn ($query) => $query->whereIn('name', $permissionNames)])
                ->get();
        $permissionRoles = collect();
        foreach ($rolesWithPolicyPermissions as $role) {
            foreach ($role->permissions as $permission) {
                $permissionRoles->put(
                    $permission->name,
                    [...$permissionRoles->get($permission->name, []), (string) $role->id],
                );
            }
        }
        $serializeVersion = function (?EnrollmentPolicyVersion $version) use ($permissionRoles): ?array {
            if (! $version instanceof EnrollmentPolicyVersion) {
                return null;
            }

            $serialized = $version->toArray();
            $configuration = $version->configuration;
            foreach (data_get($configuration, 'workflow.steps', []) as $index => $step) {
                $permission = $step['permission'] ?? null;
                if (! isset($step['authorized_role_ids']) && is_string($permission)) {
                    $configuration['workflow']['steps'][$index]['authorized_role_ids'] = $permissionRoles->get($permission, []);
                }
            }
            $serialized['configuration'] = $configuration;

            return $serialized;
        };
        $policies = $policyModels
            ->map(fn (EnrollmentPolicy $policy): array => [
                'id' => $policy->id,
                'name' => $policy->name,
                'scope' => $policy->scopeLabels(),
                'scope_values' => [
                    'school_id' => $policy->school_id,
                    'student_type' => $policy->student_type,
                    'course_id' => $policy->course_id,
                    'school_year' => $policy->school_year,
                    'semester' => $policy->semester,
                ],
                'is_enabled' => $policy->is_enabled,
                'active_version_id' => $policy->active_version_id,
                'active_version' => $serializeVersion($policy->activeVersion),
                'versions' => $policy->versions->map($serializeVersion)->values(),
            ]);

        return $this->renderSystemManagementPage(
            'administrators/system-management/enrollment-pipeline',
            'pipeline',
            'viewEnrollmentPipeline',
            [
                'enrollment_policies' => $policies,
                'enrollment_registry' => $registry->manifest(),
                'enrollment_rollout' => $rollout->report(),
                'enrollment_presets' => EnrollmentPolicyPreset::catalog(),
                'has_global_published_policy' => $policyModels->contains(fn (EnrollmentPolicy $policy): bool => $policy->scope_key === EnrollmentPolicy::scopeKey([]) && $policy->active_version_id !== null),
                'enrollment_documentation_url' => mb_rtrim((string) config('app.documentation_url'), '/'),
                'enrollment_operator_options' => [
                    'enrollment_channels' => $optionList(['public' => 'Public registration', 'administrator' => 'Administrator', 'continuing' => 'Continuing student', 'api' => 'API']),
                    'student_types' => $optionList(StudentType::asSelectOptions()),
                    'schools' => School::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn (string $label, int $id): array => [(string) $id => $label])->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values(),
                    'programs' => Course::query()->orderBy('code')->toBase()->get(['id', 'code', 'title'])->map(fn ($course): array => ['value' => (string) $course->id, 'label' => "{$course->code} · {$course->title}"]),
                    'periods' => [[
                        'value' => $generalSettings->getCurrentSchoolYearString().'|'.$generalSettings->getCurrentSemester(),
                        'label' => $generalSettings->getCurrentSchoolYearString().' · Semester '.$generalSettings->getCurrentSemester(),
                    ]],
                    'year_levels' => collect(range(1, 6))->map(fn (int $year): array => ['value' => (string) $year, 'label' => "Year {$year}"]),
                    'payment_methods' => collect(PaymentMethod::cases())->map(fn (PaymentMethod $method): array => ['value' => $method->value, 'label' => $method->value]),
                    'roles' => Role::query()->orderBy('name')->toBase()->get(['id', 'name'])->map(fn ($role): array => ['value' => (string) $role->id, 'label' => str($role->name)->headline()->toString()]),
                    'permissions' => Permission::query()->orderBy('name')->toBase()->pluck('name')->map(fn (string $name): array => ['value' => $name, 'label' => str($name)->headline()->toString()]),
                    'notification_channels' => collect(NotificationChannel::cases())
                        ->whereIn('value', [NotificationChannel::Mail->value, NotificationChannel::Database->value])
                        ->map(fn (NotificationChannel $channel): array => ['value' => $channel->value, 'label' => $channel->getLabel() ?? $channel->value])
                        ->values(),
                ],
            ],
        );
    }

    public function seo(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/seo', 'seo', 'viewSeo');
    }

    public function analytics(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/analytics', 'analytics', 'viewAnalytics');
    }

    public function brand(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/brand', 'brand', 'viewBrand');
    }

    public function socialite(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/socialite', 'socialite', 'viewSocialite');
    }

    public function integrations(ApplicationIntegrationSettingsService $service): Response
    {
        return $this->renderSystemManagementPage(
            'administrators/system-management/integrations',
            'integrations',
            'viewIntegrations',
            [
                'application_integrations' => $service->get(),
            ]
        );
    }

    public function mail(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/mail', 'mail', 'viewMail');
    }

    public function emailTemplates(EnrollmentEmailTemplateService $emailTemplates): Response
    {
        $policies = EnrollmentPolicy::query()
            ->with(['versions' => fn ($query) => $query->latest('version'), 'activeVersion'])
            ->orderBy('name')
            ->get();

        return $this->renderSystemManagementPage(
            'administrators/system-management/email-templates',
            'email_templates',
            'viewEmailTemplates',
            [
                'email_template_policies' => $policies
                    ->map(fn (EnrollmentPolicy $policy): array => [
                        'id' => $policy->id,
                        'name' => $policy->name,
                        'scope' => $policy->scopeLabels(),
                        'is_enabled' => $policy->is_enabled,
                        'templates' => $emailTemplates->templatesFor($policy),
                    ])
                    ->values(),
                'email_template_notification_types' => EnrollmentEmailTemplateService::NOTIFICATION_TYPES,
                'email_template_documentation_url' => mb_rtrim((string) config('app.documentation_url'), '/'),
            ],
        );
    }

    public function editEmailTemplate(
        Request $request,
        EnrollmentPolicy $policy,
        EnrollmentEmailTemplateService $emailTemplates,
        EnrollmentEmailTemplatePreviewService $preview,
    ): Response {
        $this->authorize('viewEmailTemplates', GeneralSetting::class);

        $stepKey = (string) $request->query('step_key', '');
        $template = collect($emailTemplates->templatesFor($policy))->firstWhere('step_key', $stepKey);

        if (! is_array($template)) {
            $available = array_column($emailTemplates->templatesFor($policy), 'step_key');

            abort(404, 'That workflow step has no email template to edit. Available steps: '.implode(', ', $available));
        }

        return $this->renderSystemManagementPage(
            'administrators/system-management/email-template-editor',
            'email_templates',
            'viewEmailTemplates',
            [
                'email_template' => $template,
                'email_template_editor' => $preview->editorProps($template),
            ],
        );
    }

    public function previewEmailTemplate(
        PreviewEnrollmentEmailTemplateRequest $request,
        EnrollmentPolicy $policy,
        EnrollmentEmailTemplateService $emailTemplates,
        EnrollmentEmailTemplatePreviewService $preview,
    ): JsonResponse {
        $validated = $request->validated();
        $template = collect($emailTemplates->templatesFor($policy))->firstWhere('step_key', $validated['step_key']);

        if (! is_array($template)) {
            throw ValidationException::withMessages([
                'step_key' => 'That workflow step does not exist in this policy.',
            ]);
        }

        return response()->json($preview->preview($template, $validated['configuration']));
    }

    public function updateEmailTemplate(
        UpdateEnrollmentEmailTemplateRequest $request,
        EnrollmentPolicy $policy,
        EnrollmentEmailTemplateService $emailTemplates,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $validated = $request->validated();
        $emailTemplates->update(
            $policy,
            $validated['step_key'],
            $validated['configuration'],
            $validated['change_notes'] ?? null,
            $user,
        );

        return Redirect::back()->with('success', 'Email template saved to the policy draft.');
    }

    public function newsletter(NewsletterSettingsService $newsletterSettings): Response
    {
        return $this->renderSystemManagementPage(
            'administrators/system-management/newsletter',
            'newsletter',
            'viewNewsletter',
            ['newsletter_config' => $newsletterSettings->forAdministration()],
        );
    }

    public function pulse(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/pulse', 'pulse', 'viewPulse');
    }

    public function observability(
        ErrorReportingService $errorReporting,
        ObservabilityToolsSettingsService $observabilityTools,
    ): Response {
        return $this->renderSystemManagementPage(
            'administrators/system-management/observability',
            'observability',
            'viewObservability',
            [
                'sentry' => $errorReporting->get()['providers']['sentry'],
                'error_reporting' => $errorReporting->forAdministration(),
                'observability_tools' => $observabilityTools->forAdministration(request()->user()),
            ],
        );
    }

    public function updateObservability(
        UpdateSentrySettingsRequest $request,
        ErrorReportingService $errorReporting,
    ): RedirectResponse {
        $errorReporting->save($request->validated());

        return Redirect::back()->with('success', 'Error reporting settings updated successfully.');
    }

    public function updateObservabilityTools(
        UpdateObservabilityToolsRequest $request,
        ObservabilityToolsSettingsService $observabilityTools,
    ): RedirectResponse {
        try {
            $observabilityTools->save($request->validated(), $request->user());
        } catch (ObservabilitySnapshotException $e) {
            report($e);

            return Redirect::back()->withErrors([
                'observability_tools' => $e->getMessage(),
            ]);
        }

        return Redirect::back()->with('success', 'Observability tools configuration updated successfully.');
    }

    public function resetObservabilityTools(
        Request $request,
        ObservabilityToolsSettingsService $observabilityTools,
    ): RedirectResponse {
        $this->authorize('updateObservability', GeneralSetting::class);

        try {
            $observabilityTools->resetToDefaults($request->user());
        } catch (ObservabilitySnapshotException $e) {
            report($e);

            return Redirect::back()->withErrors([
                'observability_tools' => $e->getMessage(),
            ]);
        }

        return Redirect::back()->with('success', 'Observability tools reset to deployment (.env) defaults.');
    }

    public function testObservabilityTool(
        TestObservabilityToolRequest $request,
        ObservabilityToolsSettingsService $observabilityTools,
    ): JsonResponse {
        $validated = $request->validated();
        $tool = (string) $validated['tool'];
        $candidate = is_array($validated['candidate'] ?? null) ? $validated['candidate'] : [];

        try {
            $result = $observabilityTools->testConnection($tool, $candidate);

            return response()->json($result);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], $e instanceof RuntimeException ? 422 : 500);
        }
    }

    public function toggleTrailRecording(
        ToggleTrailRecordingRequest $request,
        ObservabilityToolsSettingsService $observabilityTools,
    ): JsonResponse {
        try {
            $result = $observabilityTools->toggleTrailRecording(
                (string) $request->validated('action'),
                $request->user(),
            );

            return response()->json($result);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function logRetention(LogRetentionService $retention): Response
    {
        return $this->renderSystemManagementPage(
            'administrators/system-management/log-retention',
            'log_retention',
            'viewLogRetention',
            ['log_retention' => $retention->overview()],
        );
    }

    public function updateLogRetention(UpdateLogRetentionRequest $request, LogRetentionService $retention): RedirectResponse
    {
        $retention->save($request->validated('policies'), $request->user());

        return Redirect::back()->with('success', 'Log retention schedules saved.');
    }

    public function cleanSystemLogs(CleanSystemLogsRequest $request, LogRetentionService $retention): RedirectResponse
    {
        $validated = $request->validated();
        $retention->queue($validated['source'], $validated['mode'], $request->user());

        return Redirect::back()->with('success', 'Log cleanup queued. Check cleanup history for progress.');
    }

    public function ai(AiSettingsService $aiSettings, McpServerService $mcpServers): Response
    {
        $trailAvailable = class_exists(\Astro\Trail\Trail::class)
            && (bool) config('trail.enabled', true)
            && (bool) config('trail.dashboard.enabled', true)
            && Gate::allows('viewTrail');
        $trailPath = mb_trim((string) config('trail.path', 'trail'), '/');

        return $this->renderSystemManagementPage(
            'administrators/system-management/ai',
            'ai',
            'viewAi',
            [
                'ai_config' => $aiSettings->forAdministration(),
                'mcp_servers' => $mcpServers->forAdministration(),
                'trail_dashboard_url' => $trailAvailable ? url($trailPath !== '' ? $trailPath : 'trail') : null,
            ],
        );
    }

    public function updateAi(
        UpdateAiSettingsRequest $request,
        AiSettingsService $aiSettings,
    ): RedirectResponse {
        $aiSettings->merge($request->validated());
        $aiSettings->applyRuntimeConfig();

        return Redirect::back()->with('success', 'AI provider settings updated successfully.');
    }

    public function fetchAiModels(
        FetchAiModelsRequest $request,
        AiModelFetchService $fetchService,
    ): JsonResponse {
        $validated = $request->validated();
        $result = $fetchService->fetchModels(
            provider: $validated['provider'],
            apiKey: $validated['api_key'] ?? null,
            baseUrl: $validated['base_url'] ?? null,
            headers: $validated['headers'] ?? [],
        );

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['error'] ?? 'Failed to fetch models.',
                'models' => [],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'models' => $result['models'],
            'count' => $result['count'],
            'message' => "Successfully fetched {$result['count']} models.",
        ]);
    }

    public function testAiConnection(
        TestAiConnectionRequest $request,
        AiModelFetchService $fetchService,
    ): JsonResponse {
        $validated = $request->validated();
        $result = $fetchService->testConnection(
            provider: $validated['provider'],
            apiKey: $validated['api_key'] ?? null,
            baseUrl: $validated['base_url'] ?? null,
            headers: $validated['headers'] ?? [],
        );

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'latency_ms' => $result['latency_ms'],
        ]);
    }

    /**
     * External MCP servers the AI assistants may call.
     */
    public function storeMcpServer(
        UpsertMcpServerRequest $request,
        McpServerService $mcpServers,
    ): RedirectResponse {
        $server = $mcpServers->create($request->validated());

        return Redirect::back()->with('success', "MCP server \"{$server->name}\" saved.");
    }

    public function updateMcpServer(
        UpsertMcpServerRequest $request,
        McpServer $mcpServer,
        McpServerService $mcpServers,
    ): RedirectResponse {
        $server = $mcpServers->update($mcpServer, $request->validated());

        return Redirect::back()->with('success', "MCP server \"{$server->name}\" updated.");
    }

    public function destroyMcpServer(
        McpServer $mcpServer,
        McpServerService $mcpServers,
    ): RedirectResponse {
        $this->authorize('updateAi', GeneralSetting::class);

        $mcpServers->delete($mcpServer);

        return Redirect::back()->with('success', 'MCP server removed.');
    }

    /**
     * List the tools a server advertises so they can be allowlisted.
     */
    public function discoverMcpServerTools(
        McpServer $mcpServer,
        McpServerService $mcpServers,
    ): JsonResponse {
        $this->authorize('updateAi', GeneralSetting::class);

        $result = $mcpServers->discover($mcpServer);

        if ($result['error'] !== null) {
            return response()->json([
                'success' => false,
                'message' => $result['error'],
                'tools' => [],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => count($result['tools']).' tools discovered.',
            'tools' => $result['tools'],
        ]);
    }

    public function testObservability(
        UpdateSentrySettingsRequest $request,
        ErrorReportingService $errorReporting,
    ): JsonResponse {
        $validated = $request->validated();
        $provider = $validated['provider'] ?? 'sentry';

        if (! is_string($provider) || ! in_array($provider, ErrorReportingService::PROVIDER_KEYS, true)) {
            return response()->json([
                'message' => 'Select a valid provider to test.',
            ], 422);
        }

        try {
            $candidates = $errorReporting->sanitizeProviders($validated['providers'] ?? []);
            $errorReporting->testProvider($provider, $candidates);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Test event failed: '.$e->getMessage(),
            ], $e instanceof RuntimeException ? 422 : 500);
        }

        $label = $errorReporting->meta()[$provider]['label'] ?? $provider;

        return response()->json([
            'message' => "Test event sent to {$label}. Check the issue stream in your {$label} project.",
        ]);
    }

    public function grading(): Response
    {
        $this->authorize('viewGrading', GeneralSetting::class);

        return $this->renderSystemManagementPage('administrators/system-management/grading', 'grading', 'viewGrading');
    }

    public function identifiers(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/identifiers', 'identifiers', 'viewIdentifiers', ['identifier_year' => now()->format('Y')]);
    }

    public function studentConfiguration(): Response
    {
        $studentConfiguration = app(\App\Services\StudentConfigurationService::class);
        $generator = app(IdentifierGenerator::class);

        return $this->renderSystemManagementPage('administrators/system-management/student-configuration', 'student_configuration', 'viewStudentConfiguration', [
            'student_configuration' => $studentConfiguration->get(),
            'student_presets' => [
                'neutral' => \App\Services\StudentConfigurationService::defaults(),
                'legacy_ph' => \App\Services\StudentConfigurationService::defaults(legacy: true),
            ],
            'external_identifier_presets' => \App\Services\StudentConfigurationService::externalIdentifierPresets(),
            'identifier_policies' => [
                'student' => $generator->studentPolicy(),
                'staff' => $generator->staffPolicy(),
            ],
        ]);
    }

    public function updateStudentConfiguration(\App\Http\Requests\Administrators\UpdateStudentConfigurationRequest $request, \App\Services\StudentConfigurationService $configuration): RedirectResponse
    {
        DB::transaction(function () use ($request, $configuration): void {
            app(IdentifierGenerator::class)->sequenceFor(IdentifierGenerator::Student, lock: true);
            $configuration->forget();
            $current = $configuration->get();
            $settings = $request->validated();
            $settings['custom_fields'] ??= $current['custom_fields'];
            $settings['external_identifier'] = array_replace(
                $current['external_identifier'],
                $settings['external_identifier'],
            );
            $settings['signup'] = array_replace(
                $current['signup'],
                $settings['signup'] ?? [],
            );
            $mergedDocuments = $current['documents'];
            foreach ($settings['documents'] ?? [] as $slotKey => $slotConfig) {
                if (isset($mergedDocuments[$slotKey]) && is_array($slotConfig)) {
                    $mergedDocuments[$slotKey] = array_replace($mergedDocuments[$slotKey], [
                        'label' => $slotConfig['label'],
                        'description' => (string) ($slotConfig['description'] ?? ''),
                        'visible' => (bool) $slotConfig['visible'],
                        'required' => (bool) $slotConfig['required'],
                    ]);
                }
            }
            $settings['documents'] = $mergedDocuments;
            $configuration->validateCustomFieldChanges($settings['custom_fields']);
            $configuration->validateIdentifierCompatibility($settings);
            $configuration->update($settings);
        });

        return Redirect::back()->with('success', 'Student configuration updated. Existing records and identifiers were not changed.');
    }

    public function facultyFields(FacultyCustomFieldDefinitionService $definitions, \App\Services\TenantContext $tenantContext): Response
    {
        $this->authorize('viewFacultyFields', GeneralSetting::class);

        $schoolId = $tenantContext->getCurrentSchoolId();
        abort_if($schoolId === null, 422, 'Choose an active school before configuring faculty fields.');

        return $this->renderSystemManagementPage(
            'administrators/system-management/faculty-fields',
            'faculty_fields',
            'viewFacultyFields',
            ['field_definitions' => $definitions->allForSchool($schoolId)->map(fn ($definition): array => [
                'id' => $definition->id,
                'key' => $definition->key,
                'label' => $definition->label,
                'field_type' => $definition->field_type,
                'help_text' => $definition->help_text,
                'options' => $definition->options ?? [],
                'source_header_aliases' => $definition->source_header_aliases ?? [],
                'is_required' => $definition->is_required,
                'is_sensitive' => $definition->is_sensitive,
                'is_active' => $definition->is_active,
                'display_order' => $definition->display_order,
            ])->values()->all()],
        );
    }

    public function updateIdentifiers(Request $request, IdentifierGenerator $identifierGenerator): RedirectResponse
    {
        $this->authorize('updateIdentifiers', GeneralSetting::class);

        $validated = $request->validate([
            'student' => ['required', 'array'],
            'student.start_number' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'student.next_number' => ['required', 'integer', 'gte:student.start_number', 'max:999999999999'],
            'student.expected_next_number' => ['nullable', 'integer'],
            'student.type_next_numbers' => ['sometimes', 'array:college,shs,tesda,dhrt'],
            'student.type_next_numbers.*' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'student.expected_type_next_numbers' => ['sometimes', 'array:college,shs,tesda,dhrt'],
            'student.expected_type_next_numbers.*' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'student.assignment_mode' => ['sometimes', 'required', 'in:automatic,manual,hybrid'],
            'student.character_set' => ['sometimes', 'required', 'in:numeric,alphanumeric'],
            'student.display_label' => ['sometimes', 'required', 'string', 'max:80'],
            'student.counter_scope' => ['sometimes', 'required', 'in:shared,by_type'],
            'student.legacy_format' => ['sometimes', 'required', 'boolean'],
            'student.increment_by' => ['required', 'integer', 'min:1', 'max:1000'],
            'student.padding' => ['nullable', 'integer', 'min:0', 'max:12'],
            'student.prefix_mode' => ['nullable', 'string', 'in:none,static,year,by_type'],
            'student.prefix_value' => ['nullable', 'string', 'max:10'],
            'student.enforce_prefix' => ['nullable', 'boolean'],
            'student.enforce_length' => ['nullable', 'boolean'],
            'student.exact_length' => ['required_if:student.enforce_length,true', 'nullable', 'integer', 'min:1', 'max:64'],
            'student.min_length' => ['nullable', 'integer', 'min:1', 'max:64'],
            'student.max_length' => ['nullable', 'integer', 'gte:student.min_length', 'max:64'],
            'student.type_prefixes' => ['nullable', 'array:college,tesda,dhrt,shs'],
            'student.type_prefixes.college' => ['nullable', 'string', 'max:10'],
            'student.type_prefixes.tesda' => ['nullable', 'string', 'max:10'],
            'student.type_prefixes.dhrt' => ['nullable', 'string', 'max:10'],
            'student.type_prefixes.shs' => ['nullable', 'string', 'max:10'],
            'staff' => ['required', 'array'],
            'staff.expected_next_number' => ['nullable', 'integer'],
            'staff.start_number' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'staff.next_number' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'staff.increment_by' => ['required', 'integer', 'min:1', 'max:1000'],
            'staff.padding' => ['nullable', 'integer', 'min:0', 'max:12'],
        ]);

        $identifierGenerator->updateConfiguration([
            IdentifierGenerator::Student => $validated['student'],
            IdentifierGenerator::Staff => $validated['staff'],
        ]);

        return Redirect::back()->with('success', 'Identifier sequences updated successfully.');
    }

    public function updateGrading(UpdateGradingPolicyRequest $request, GradingSystemService $gradingSystem): RedirectResponse
    {
        $gradingSystem->update($request->validated(), author: $request->user());

        return Redirect::back()->with('success', 'A new grading policy version has been published successfully.');
    }

    public function notifications(Request $request): Response
    {
        $pushOverview = app(\App\Services\Push\AdminPushBroadcastService::class)
            ->buildOverview($request->user()?->school_id);

        return $this->renderSystemManagementPage(
            'administrators/system-management/notifications',
            'notifications',
            'viewNotifications',
            ['push_notifications' => $pushOverview],
        );
    }

    public function financeDocuments(): Response
    {
        return $this->renderSystemManagementPage(
            'administrators/system-management/finance-documents',
            'finance_documents',
            'viewFinanceDocuments',
        );
    }

    public function updateFinanceDocuments(
        UpdateFinanceDocumentSettingsRequest $request,
        FinanceDocumentSettingsService $settings,
    ): RedirectResponse {
        $settings->update($request->safe()->only([
            'automatic_receipts_enabled',
            'require_paper_or_reference',
            'manual_invoices_enabled',
        ]));

        return Redirect::back()->with('success', 'Finance document settings updated successfully.');
    }

    public function documentTemplates(
        DocumentTemplateSettingsService $settings,
        DocumentTemplateRegistry $registry,
    ): Response {
        return $this->renderSystemManagementPage(
            'administrators/system-management/document-templates',
            'document_templates',
            'viewDocumentTemplates',
            [
                'document_template_settings' => $settings->get(),
                'document_template_providers' => $registry->providers(),
                'document_template_types' => $registry->documentTypes(),
                'document_template_audit_logs' => $settings->auditHistory(20),
            ],
        );
    }

    public function updateDocumentTemplates(
        UpdateDocumentTemplateSettingsRequest $request,
        DocumentTemplateSettingsService $settings,
    ): RedirectResponse {
        $validated = $request->validated();
        $reason = is_string($validated['change_reason'] ?? null) ? $validated['change_reason'] : null;
        unset($validated['change_reason']);

        $settings->update($validated, $request->user(), $reason);

        return Redirect::back()->with('success', 'Document template provider settings updated and logged.');
    }

    public function resetDocumentTemplates(
        Request $request,
        DocumentTemplateSettingsService $settings,
    ): RedirectResponse {
        $this->authorize('updateDocumentTemplates', GeneralSetting::class);

        $validated = $request->validate([
            'change_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $settings->resetToDefaults(
            $request->user(),
            is_string($validated['change_reason'] ?? null) ? $validated['change_reason'] : null,
        );

        return Redirect::back()->with('success', 'Document template settings reset to KoAkademy Assessment Classic defaults.');
    }

    public function previewDocumentTemplate(
        Request $request,
        DocumentTemplatePreviewService $preview,
    ): \Illuminate\Http\Response {
        $this->authorize('viewDocumentTemplates', GeneralSetting::class);

        $documentType = (string) $request->query('document_type', 'assessment_form');
        $provider = $request->filled('provider') ? (string) $request->query('provider') : null;
        $template = $request->filled('template') ? (string) $request->query('template') : null;

        $options = [];
        if ($request->filled('paper_size')) {
            $options['paper_size'] = (string) $request->query('paper_size');
        }
        if ($request->filled('accent_color')) {
            $options['accent_color'] = (string) $request->query('accent_color');
        }
        if ($request->has('use_school_brand_color')) {
            $options['use_school_brand_color'] = $request->boolean('use_school_brand_color');
        }
        if ($request->has('show_logo')) {
            $options['show_logo'] = $request->boolean('show_logo');
        }
        if ($request->has('show_qr_verification')) {
            $options['show_qr_verification'] = $request->boolean('show_qr_verification');
        }
        if ($request->has('show_signatories')) {
            $options['show_signatories'] = $request->boolean('show_signatories');
        }
        if ($request->has('show_document_control_number')) {
            $options['show_document_control_number'] = $request->boolean('show_document_control_number');
        }
        if ($request->has('footer_note')) {
            $options['footer_note'] = (string) $request->query('footer_note', '');
        }

        $signatories = [];
        foreach (['assessed_by_label', 'registrar_label', 'registrar_name', 'cashier_label', 'cashier_name'] as $sigField) {
            if ($request->has($sigField)) {
                $signatories[$sigField] = (string) $request->query($sigField, '');
            }
        }
        if ($signatories !== []) {
            $options['signatories'] = $signatories;
        }

        $html = $preview->renderPreviewHtml($documentType, [
            'provider' => $provider,
            'template' => $template,
            'options' => $options,
        ]);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function tuitionPaymentSchedule(): Response
    {
        return $this->renderSystemManagementPage(
            'administrators/system-management/tuition-payment-schedule',
            'tuition_payment_schedule',
            'viewTuitionPaymentSchedule',
        );
    }

    public function updateTuitionPaymentSchedule(
        UpdateTuitionPaymentScheduleSettingsRequest $request,
        TuitionPaymentScheduleSettingsService $settings,
    ): RedirectResponse {
        $settings->update($request->validated());

        return Redirect::back()->with('success', 'Tuition payment schedule settings updated successfully.');
    }

    public function api(): Response
    {
        return $this->renderSystemManagementPage('administrators/system-management/api', 'api', 'viewApi');
    }

    public function storeSchool(StoreSchoolRequest $request)
    {
        $validated = $request->validated();

        School::create([
            'name' => $validated['name'],
            'code' => $validated['code'],
            'country_code' => $validated['country_code'] ?? null,
            'school_level' => $validated['school_level'],
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'dean_name' => $validated['dean_name'] ?? null,
            'dean_email' => $validated['dean_email'] ?? null,
            'is_active' => false, // New schools are inactive by default
        ]);

        return Redirect::back()->with('success', 'New school created successfully.');
    }

    public function updateSchool(Request $request)
    {
        $this->authorize('updateSchool', GeneralSetting::class);

        $request->validate([
            'school_id' => 'required|exists:schools,id',
        ]);

        $schoolId = (int) $request->school_id;
        $generalSettingsService = app(GeneralSettingsService::class);
        $generalSettingsService->updateActiveSchoolId($schoolId);

        try {
            $tenantContext = app(\App\Services\TenantContext::class);
            $tenantContext->setCurrentSchoolId($schoolId);
        } catch (Exception) {
            // Ignore if service not available
        }

        return Redirect::back()->with('success', 'Active school updated successfully.');
    }

    public function updateSchoolDetails(Request $request)
    {
        $this->authorize('updateSchool', GeneralSetting::class);

        if ($request->exists('country_code')) {
            $request->merge(['country_code' => IsoAlpha2CountryCodes::normalize($request->input('country_code'))]);
        }

        $validated = $request->validate([
            'school_id' => 'required|exists:schools,id',
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50',
            'country_code' => IsoAlpha2CountryCodes::nullableRules(),
            'school_level' => ['required', Rule::enum(SchoolLevel::class)],
            'description' => 'nullable|string',
            'location' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
        ]);

        $school = School::findOrFail($validated['school_id']);
        $updates = [
            'name' => $validated['name'],
            'code' => $validated['code'],
            'school_level' => $validated['school_level'],
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
        ];

        if ($request->exists('country_code')) {
            $updates['country_code'] = $validated['country_code'] ?? null;
        }

        $school->update($updates);

        return Redirect::back()->with('success', 'School details updated successfully.');
    }

    public function updateManagedSchool(UpdateSchoolRequest $request, School $school)
    {
        $validated = $request->validated();

        $updates = [
            'name' => $validated['name'],
            'code' => $validated['code'],
            'school_level' => $validated['school_level'],
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'dean_name' => $validated['dean_name'] ?? null,
            'dean_email' => $validated['dean_email'] ?? null,
        ];

        if ($request->exists('country_code')) {
            $updates['country_code'] = $validated['country_code'] ?? null;
        }

        $school->update($updates);

        return Redirect::back()->with('success', 'School record updated successfully.');
    }

    public function updateSchoolLevel(UpdateSchoolLevelRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $school = School::query()->findOrFail($validated['school_id']);
        $school->update(['school_level' => $validated['school_level']]);

        app(GeneralSettingsService::class)->updateActiveSchoolId($school->id);
        app(\App\Services\TenantContext::class)->setCurrentSchoolId($school->id);

        return Redirect::back()->with('success', 'Institution school level configured successfully.');
    }

    public function updateSchoolCurriculumCapabilities(
        UpdateSchoolCurriculumCapabilitiesRequest $request,
        School $school,
    ): RedirectResponse {
        $validated = $request->validated();
        $activeCapabilityIds = [];

        foreach ($validated['capabilities'] as $capability) {
            $model = SchoolCurriculumCapability::query()->updateOrCreate(
                [
                    'school_id' => $school->id,
                    'school_level' => $capability['school_level'],
                    'curriculum_framework' => $capability['curriculum_framework'],
                ],
                [
                    'curriculum_reference' => $capability['curriculum_reference'] ?? null,
                    'is_enabled' => true,
                ],
            );

            $activeCapabilityIds[] = $model->id;
        }

        $school->curriculumCapabilities()
            ->whereNotIn('id', $activeCapabilityIds)
            ->update(['is_enabled' => false]);

        return Redirect::back()->with('success', 'Supported curriculum pathways updated successfully.');
    }

    public function updateSchoolStatus(UpdateSchoolStatusRequest $request, School $school)
    {
        $validated = $request->validated();
        $isActive = (bool) $validated['is_active'];

        if (! $isActive) {
            $generalSettingsService = app(GeneralSettingsService::class);
            $currentActiveSchoolId = $generalSettingsService->getActiveSchoolId();

            if ($currentActiveSchoolId === $school->id) {
                return Redirect::back()->withErrors([
                    'school' => 'Please switch your active school before deactivating this school.',
                ]);
            }
        }

        $school->update([
            'is_active' => $isActive,
        ]);

        return Redirect::back()->with('success', 'School status updated successfully.');
    }

    public function destroySchool(School $school)
    {
        $this->authorize('updateSchool', GeneralSetting::class);

        if (School::query()->count() <= 1) {
            return Redirect::back()->withErrors([
                'school' => 'At least one school must remain in the system.',
            ]);
        }

        $replacementSchoolId = School::query()->whereKeyNot($school->id)->value('id');
        $generalSettingsService = app(GeneralSettingsService::class);

        if ($generalSettingsService->getActiveSchoolId() === $school->id) {
            $generalSettingsService->updateActiveSchoolId($replacementSchoolId ? (int) $replacementSchoolId : null);
        }

        if (Schema::hasTable('user_settings') && Schema::hasColumn('user_settings', 'active_school_id')) {
            DB::table('user_settings')
                ->where('active_school_id', $school->id)
                ->update(['active_school_id' => $replacementSchoolId]);
        }

        $school->delete();

        return Redirect::back()->with('success', 'School archived successfully.');
    }

    public function forceDestroySchool(int $school)
    {
        $this->authorize('updateSchool', GeneralSetting::class);

        $schoolToDelete = School::withTrashed()->findOrFail($school);

        if (School::query()->whereKeyNot($schoolToDelete->id)->count() <= 0) {
            return Redirect::back()->withErrors([
                'school' => 'At least one school must remain in the system.',
            ]);
        }

        DB::transaction(function () use ($schoolToDelete): void {
            $replacementSchoolId = School::query()
                ->whereKeyNot($schoolToDelete->id)
                ->value('id');

            $generalSettingsService = app(GeneralSettingsService::class);
            if ($generalSettingsService->getActiveSchoolId() === $schoolToDelete->id) {
                $generalSettingsService->updateActiveSchoolId($replacementSchoolId ? (int) $replacementSchoolId : null);
            }

            if (Schema::hasTable('user_settings') && Schema::hasColumn('user_settings', 'active_school_id')) {
                DB::table('user_settings')
                    ->where('active_school_id', $schoolToDelete->id)
                    ->update(['active_school_id' => $replacementSchoolId]);
            }

            if (Schema::hasTable('users') && Schema::hasColumn('users', 'school_id')) {
                DB::table('users')
                    ->where('school_id', $schoolToDelete->id)
                    ->update(['school_id' => $replacementSchoolId]);
            }

            $this->deleteSchoolScopedRecords($schoolToDelete->id);

            $schoolToDelete->forceDelete();
        });

        return Redirect::back()->with('success', 'School permanently deleted with related records.');
    }

    public function updateSeo(Request $request)
    {
        $this->authorize('updateSeo', GeneralSetting::class);

        $settings = GeneralSetting::firstOrCreateGlobal([
            'site_name' => $this->siteSettings->getAppName(),
        ]);

        $validated = $request->validate([
            'site_name' => 'required|string|max:255',
            'site_description' => 'nullable|string|max:500',
            'seo_title' => 'nullable|string|max:255',
            'seo_keywords' => 'nullable|string|max:500',
            'seo_metadata' => 'nullable|array',
            'seo_metadata.robots' => ['nullable', 'string', Rule::in(['index, follow', 'index, nofollow', 'noindex, follow', 'noindex, nofollow'])],
            'seo_metadata.og_image' => 'nullable|string|max:2048',
            'seo_metadata.twitter_handle' => 'nullable|string|max:255',
            'seo_metadata.twitter_card' => ['nullable', 'string', Rule::in(['summary', 'summary_large_image'])],
            'seo_metadata.canonical_url' => 'nullable|string|max:2048',
        ]);

        $metadata = $validated['seo_metadata'] ?? [];
        $normalize = static fn (mixed $value): ?string => is_string($value) && mb_trim($value) !== ''
            ? mb_trim($value)
            : null;

        $twitterHandle = $normalize($metadata['twitter_handle'] ?? null);
        if ($twitterHandle !== null && ! str_starts_with($twitterHandle, '@')) {
            $twitterHandle = '@'.$twitterHandle;
        }

        $settings->update([
            'site_name' => mb_trim($validated['site_name']),
            'site_description' => $normalize($validated['site_description'] ?? null),
            'seo_title' => $normalize($validated['seo_title'] ?? null),
            'seo_keywords' => $normalize($validated['seo_keywords'] ?? null),
            'seo_metadata' => [
                'robots' => $metadata['robots'] ?? 'index, follow',
                'og_image' => $normalize($metadata['og_image'] ?? null),
                'twitter_handle' => $twitterHandle,
                'twitter_card' => $metadata['twitter_card'] ?? 'summary_large_image',
                'canonical_url' => $normalize($metadata['canonical_url'] ?? null),
            ],
        ]);

        return Redirect::back()->with('success', 'SEO settings updated successfully.');
    }

    /**
     * Persist the global analytics switch plus the full list of provider
     * instances.
     *
     * The instance list is sent wholesale from the admin UI and reconciled
     * here: rows keep their id when one is sent, new rows are created, and rows
     * that are no longer present are deleted. This lets an operator add,
     * remove, reorder, and toggle any number of providers in one request.
     */
    public function updateAnalytics(Request $request)
    {
        $this->authorize('updateAnalytics', GeneralSetting::class);

        $settings = GeneralSetting::firstOrCreateGlobal([
            'site_name' => $this->siteSettings->getAppName(),
        ]);

        $rules = $this->analyticsProviderRules();

        $validated = $request->validate($rules);

        $submitsRawScript = collect($validated['providers'])->contains(static function (array $provider): bool {
            if (filled($provider['script'] ?? null)) {
                return true;
            }

            return ($provider['provider'] ?? null) === 'custom'
                && (filled($provider['settings']['snippet'] ?? null) || filled($provider['settings']['script'] ?? null));
        });

        if ($submitsRawScript) {
            $user = $request->user();
            $canManageRawScripts = $user instanceof User
                && (in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true)
                    || $user->hasAnyRole([UserRole::SuperAdmin, UserRole::Developer]));

            abort_unless(
                $canManageRawScripts,
                403,
                'Only Super Administrators or Developers may configure raw analytics scripts.',
            );
        }

        $settings->update([
            'analytics_enabled' => (bool) $validated['analytics_enabled'],
        ]);

        $this->syncAnalyticsProviderInstances($settings, $validated['providers']);

        return Redirect::back()->with('success', 'Analytics settings updated successfully.');
    }

    public function updateBrand(Request $request)
    {
        $this->authorize('updateBrand', GeneralSetting::class);

        $this->ensureSiteSettingExists('auth_layout', 'split');
        app()->forgetInstance(SiteSettings::class);
        $siteSettings = app(SiteSettings::class);

        $validated = $request->validate([
            'app_name' => 'nullable|string|max:255',
            'app_short_name' => 'nullable|string|max:50',
            'organization_name' => 'nullable|string|max:255',
            'organization_short_name' => 'nullable|string|max:50',
            'organization_address' => 'nullable|string|max:500',
            'support_email' => 'nullable|email|max:255',
            'support_phone' => 'nullable|string|max:50',
            'tagline' => 'nullable|string|max:255',
            'copyright_text' => 'nullable|string|max:255',
            'theme_color' => 'nullable|string|max:50',
            'currency' => ['nullable', 'string', \App\Support\Currency::rule()],
            'auth_layout' => 'nullable|string|in:card,split,minimal',
            'default_country_code' => 'nullable|string|max:10',
            'logo' => 'nullable|file|mimes:jpeg,png,gif,webp,svg|max:5120',
        ]);

        // Handle single logo upload — generates all formats automatically
        if ($request->hasFile('logo')) {
            $paths = app(LogoConversionService::class)->process($request->file('logo'));
            $siteSettings->logo = $paths['logo'];
            $siteSettings->favicon = $paths['favicon'];
            $siteSettings->og_image = $paths['og_image'];
        }

        $normalizedCurrency = isset($validated['currency']) && $validated['currency'] !== ''
            ? \App\Support\Currency::normalize((string) $validated['currency'])
            : null;

        // Update Spatie Settings
        $siteSettings->app_name = $validated['app_name'] ?? null;
        $siteSettings->app_short_name = $validated['app_short_name'] ?? null;
        $siteSettings->organization_name = $validated['organization_name'] ?? null;
        $siteSettings->organization_short_name = $validated['organization_short_name'] ?? null;
        $siteSettings->organization_address = $validated['organization_address'] ?? null;
        $siteSettings->support_email = $validated['support_email'] ?? null;
        $siteSettings->support_phone = $validated['support_phone'] ?? null;
        $siteSettings->tagline = $validated['tagline'] ?? null;
        $siteSettings->copyright_text = $validated['copyright_text'] ?? null;
        $siteSettings->theme_color = $validated['theme_color'] ?? null;
        $siteSettings->currency = $normalizedCurrency;
        $siteSettings->auth_layout = $validated['auth_layout'] ?? 'split';
        $siteSettings->default_country_code = $validated['default_country_code'] ?? null;
        $siteSettings->save();

        if ($normalizedCurrency !== null) {
            app(GeneralSettingsService::class)->syncCurrency($normalizedCurrency, saveSiteSettings: false);
        }

        return Redirect::back()->with('success', 'Brand settings updated successfully. Logo has been converted for all formats — favicon, PWA icons, and OG image.');
    }

    /**
     * Update Socialite provider configuration and synchronize with environment.
     *
     *
     * @throws ValidationException
     */
    public function updateSocialite(Request $request): RedirectResponse
    {
        $this->authorize('updateSocialite', GeneralSetting::class);

        $settings = GeneralSetting::firstOrCreateGlobal([
            'site_name' => $this->siteSettings->getAppName(),
        ]);

        $socialiteProviders = app(SocialiteProviderService::class);
        $validated = $request->validate([
            'facebook_client_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'facebook_client_secret' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'facebook_enabled' => ['nullable', 'boolean'],
            'facebook_redirect_uri' => ['nullable', 'url', 'not_regex:/[\r\n]/'],
            'google_client_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'google_client_secret' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'google_enabled' => ['nullable', 'boolean'],
            'google_redirect_uri' => ['nullable', 'url', 'not_regex:/[\r\n]/'],
            'twitter_client_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'twitter_client_secret' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'twitter_enabled' => ['nullable', 'boolean'],
            'twitter_redirect_uri' => ['nullable', 'url', 'not_regex:/[\r\n]/'],
            'github_client_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'github_client_secret' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'github_enabled' => ['nullable', 'boolean'],
            'github_redirect_uri' => ['nullable', 'url', 'not_regex:/[\r\n]/'],
            'linkedin_client_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'linkedin_client_secret' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'linkedin_enabled' => ['nullable', 'boolean'],
            'linkedin_redirect_uri' => ['nullable', 'url', 'not_regex:/[\r\n]/'],
        ]);

        $socialNetwork = array_merge($socialiteProviders->config(), $validated);

        foreach (array_keys($socialiteProviders->providers()) as $provider) {
            $isConfigured = filled($socialNetwork["{$provider}_client_id"] ?? null)
                && filled($socialNetwork["{$provider}_client_secret"] ?? null);

            $socialNetwork["{$provider}_enabled"] = $isConfigured
                && (bool) ($validated["{$provider}_enabled"] ?? false);
            $socialNetwork["{$provider}_redirect_uri"] = filled($socialNetwork["{$provider}_redirect_uri"] ?? null)
                ? $socialNetwork["{$provider}_redirect_uri"]
                : url("/auth/{$provider}/callback");
        }

        // Validate effective environment values before saving to database
        $envUpdates = [
            'FACEBOOK_CLIENT_ID' => $socialNetwork['facebook_client_id'] ?? null,
            'FACEBOOK_CLIENT_SECRET' => $socialNetwork['facebook_client_secret'] ?? null,
            'FACEBOOK_REDIRECT_URI' => $socialNetwork['facebook_redirect_uri'] ?? null,
            'GOOGLE_CLIENT_ID' => $socialNetwork['google_client_id'] ?? null,
            'GOOGLE_CLIENT_SECRET' => $socialNetwork['google_client_secret'] ?? null,
            'GOOGLE_REDIRECT_URI' => $socialNetwork['google_redirect_uri'] ?? null,
            'TWITTER_CLIENT_ID' => $socialNetwork['twitter_client_id'] ?? null,
            'TWITTER_CLIENT_SECRET' => $socialNetwork['twitter_client_secret'] ?? null,
            'TWITTER_REDIRECT_URI' => $socialNetwork['twitter_redirect_uri'] ?? null,
            'GITHUB_CLIENT_ID' => $socialNetwork['github_client_id'] ?? null,
            'GITHUB_CLIENT_SECRET' => $socialNetwork['github_client_secret'] ?? null,
            'GITHUB_REDIRECT_URI' => $socialNetwork['github_redirect_uri'] ?? null,
            'LINKEDIN_CLIENT_ID' => $socialNetwork['linkedin_client_id'] ?? null,
            'LINKEDIN_CLIENT_SECRET' => $socialNetwork['linkedin_client_secret'] ?? null,
            'LINKEDIN_REDIRECT_URI' => $socialNetwork['linkedin_redirect_uri'] ?? null,
        ];

        try {
            app(EnvironmentFileWriter::class)->validate($envUpdates);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'socialite' => $e->getMessage(),
            ]);
        }

        // Save to Database
        $settings->update(['social_network' => $socialNetwork]);

        // Update .env file
        $this->updateEnvironmentFile($envUpdates);

        // Clear config cache to apply changes
        Artisan::call('config:clear');

        return Redirect::back()->with('success', 'Socialite configuration updated and environment synced.');
    }

    public function updateIntegrations(Request $request, ApplicationIntegrationSettingsService $service): RedirectResponse
    {
        $this->authorize('updateIntegrations', GeneralSetting::class);

        $service->update($request->all());

        return Redirect::back()->with('success', 'Application integrations updated successfully.');
    }

    public function updateNewsletter(
        UpdateNewsletterSettingsRequest $request,
        NewsletterSettingsService $newsletterSettings,
        NewsletterProviderManager $providers,
    ): RedirectResponse {
        $previous = $newsletterSettings->get();
        $candidate = $newsletterSettings->merge($request->validated());
        $provider = $providers->forSettings($candidate);

        if ((bool) $candidate['enabled'] && (! $provider->isConfigured() || ! $provider->testConnection())) {
            throw ValidationException::withMessages([
                'provider' => 'The selected newsletter provider could not be verified. Check its credentials and destination, then try again.',
            ]);
        }

        $newsletterSettings->save($candidate);
        $providerChanged = $previous['provider'] !== $candidate['provider'];

        $response = Redirect::back()->with('success', 'Newsletter settings updated successfully.');

        if ($providerChanged) {
            $response->with(
                'warning',
                'The provider was changed for future signups only. Existing subscribed and declined records were not synchronized.',
            );
        }

        return $response;
    }

    public function testNewsletterConnection(
        UpdateNewsletterSettingsRequest $request,
        NewsletterSettingsService $newsletterSettings,
        NewsletterProviderManager $providers,
    ): JsonResponse {
        $candidate = $newsletterSettings->merge($request->validated());
        $provider = $providers->forSettings($candidate);

        if (! $provider->isConfigured() || ! $provider->testConnection()) {
            return response()->json([
                'message' => 'Connection failed. Check the provider credentials and destination.',
            ], 422);
        }

        return response()->json([
            'message' => ucfirst($provider->name()->value).' connection verified.',
        ]);
    }

    public function updateEnrollmentPipeline(UpdateEnrollmentPipelineRequest $request): RedirectResponse
    {
        if (Feature::active(DynamicEnrollmentPolicies::class)) {
            return Redirect::back()->withErrors([
                'enrollment_pipeline' => 'The legacy enrollment pipeline is read-only while the policy engine is active.',
            ]);
        }

        $generalSettingsService = app(GeneralSettingsService::class);
        $settings = $generalSettingsService->getGlobalSettingsModel();
        if (! $settings instanceof GeneralSetting) {
            $settings = GeneralSetting::firstOrCreateGlobal(['site_name' => $this->siteSettings->getAppName()]);
            $generalSettingsService->replaceGlobalSettings($settings);
        }

        $validated = $request->validated();
        $moreConfigs = $settings->more_configs ?? [];
        $moreConfigs['enrollment_pipeline'] = $this->enrollmentPipelineService->sanitizeForStorage($validated);
        $moreConfigs['enrollment_stats'] = $this->enrollmentPipelineService->sanitizeStatsForStorage($validated['enrollment_stats'] ?? []);
        $courseIds = collect($validated['enrollment_courses'] ?? [])->map(fn (mixed $id): int => (int) $id)->filter()->unique()->values();
        $existingCourseIds = Course::query()->whereIn('id', $courseIds->all())->pluck('id')->map(fn (mixed $id): int => (int) $id);

        $settings->update([
            'more_configs' => $moreConfigs,
            'enrollment_courses' => $courseIds->intersect($existingCourseIds)->values()->all(),
        ]);

        return Redirect::back()->with('success', 'Legacy enrollment settings updated successfully.');
    }

    /**
     * Update notification channels configuration and synchronize Pusher environment.
     *
     *
     * @throws ValidationException
     */
    public function updateNotificationChannels(Request $request): RedirectResponse
    {
        $this->authorize('updateNotifications', GeneralSetting::class);

        $settings = GeneralSetting::first();
        $validated = $request->validate([
            'enabled_channels' => ['required', 'array'],
            'enabled_channels.*' => ['string', 'in:'.implode(',', NotificationChannel::values())],
            'pusher' => ['nullable', 'array'],
            'pusher.app_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'pusher.key' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'pusher.secret' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'pusher.cluster' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'sms' => ['nullable', 'array'],
            'sms.provider' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'sms.api_key' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'sms.sender_id' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
            'third_party_services' => ['nullable', 'array'],
        ]);

        $enabledChannels = $validated['enabled_channels'] ?? [];
        $envUpdates = [];
        if (
            (in_array('broadcast', $enabledChannels) || in_array('pusher', $enabledChannels))
            && ! empty($validated['pusher'])
        ) {
            $pusher = $validated['pusher'];
            $envUpdates = [
                'BROADCAST_CONNECTION' => 'pusher',
                'PUSHER_APP_ID' => $pusher['app_id'] ?? null,
                'PUSHER_APP_KEY' => $pusher['key'] ?? null,
                'PUSHER_APP_SECRET' => $pusher['secret'] ?? null,
                'PUSHER_APP_CLUSTER' => $pusher['cluster'] ?? null,
            ];

            try {
                app(EnvironmentFileWriter::class)->validate($envUpdates);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages([
                    'pusher' => $e->getMessage(),
                ]);
            }
        }

        $moreConfigs = $settings->more_configs ?? [];

        $notificationChannelsConfig = $validated;
        unset($notificationChannelsConfig['third_party_services']);
        $moreConfigs['notification_channels'] = $notificationChannelsConfig;

        if (isset($validated['third_party_services'])) {
            $moreConfigs['third_party_services'] = $validated['third_party_services'];
        }

        $settings->update(['more_configs' => $moreConfigs]);

        if (! empty($envUpdates)) {
            $this->updateEnvironmentFile($envUpdates);
        }

        Artisan::call('config:clear');

        return Redirect::back()->with('success', 'Notification channels updated successfully.');
    }

    public function updateApiManagement(UpdateApiManagementRequest $request)
    {
        $generalSettingsService = app(GeneralSettingsService::class);

        $validated = $request->validated();

        $generalSettingsService->updateApiManagementConfig($validated);
        $generalSettingsService->updatePublicWebsiteSettings($validated);

        if (array_key_exists('mobile_passkeys', $validated) && is_array($validated['mobile_passkeys'])) {
            app(\App\Services\MobilePasskeySettingsService::class)->updateConfig($validated['mobile_passkeys']);
        }

        return Redirect::back()->with('success', 'API management settings updated successfully.');
    }

    public function updateAcademicCalendar(Request $request, RegistrarReportingSettingsService $registrarReportingSettings)
    {
        $this->authorize('updateSchool', GeneralSetting::class);

        $validated = $request->validate([
            'semester' => \App\Support\AcademicTerm::validationRules(required: true),
            'school_starting_date' => ['required', 'date'],
            'school_ending_date' => ['required', 'date', 'after_or_equal:school_starting_date'],
            'maximum_registrar_year_level' => ['nullable', 'integer', 'between:2,7'],
        ]);

        $generalSettingsService = app(GeneralSettingsService::class);
        $generalSettingsService->updateGlobalAcademicCalendar($validated);
        if (($validated['maximum_registrar_year_level'] ?? null) !== null) {
            $registrarReportingSettings->updateMaximumYearLevel((int) $validated['maximum_registrar_year_level']);
        }

        return Redirect::back()->with('success', 'Academic calendar defaults updated successfully.');
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSystemManagementPayload(string $activeSection): array
    {
        return $this->getSystemManagementPayload($activeSection);
    }

    /**
     * Build the validation rules for the provider list.
     *
     * Per-provider field rules are derived from the catalog, so validation
     * stays in step with the provider list without repeating it here. Rows
     * whose provider key is unknown to the catalog are rejected rather than
     * silently stored, which keeps the table free of orphaned keys.
     *
     * @return array<string, mixed>
     */
    private function analyticsProviderRules(): array
    {
        $rules = [
            'analytics_enabled' => 'required|boolean',
            'providers' => 'present|array|max:50',
            'providers.*.id' => 'nullable|integer',
            'providers.*.provider' => ['required', 'string', 'max:64', Rule::in(AnalyticsProviderCatalog::keys())],
            'providers.*.label' => 'nullable|string|max:255',
            'providers.*.enabled' => 'required|boolean',
            'providers.*.script' => 'nullable|string|max:20000',
            'providers.*.settings' => 'nullable|array',
        ];

        $submitted = request()->input('providers');

        if (! is_array($submitted)) {
            return $rules;
        }

        foreach (array_values($submitted) as $index => $provider) {
            $key = is_array($provider) && is_string($provider['provider'] ?? null) ? $provider['provider'] : '';

            $rules = array_merge($rules, AnalyticsProviderCatalog::rulesFor($key, "providers.{$index}.settings."));
        }

        return $rules;
    }

    /**
     * Reconcile the submitted provider rows against what is stored.
     *
     * @param  array<int, array<string, mixed>>  $providers
     */
    private function syncAnalyticsProviderInstances(GeneralSetting $settings, array $providers): void
    {
        $keptIds = [];

        foreach (array_values($providers) as $position => $provider) {
            $key = $provider['provider'];
            $settingsPayload = is_array($provider['settings'] ?? null) ? $provider['settings'] : [];

            $attributes = [
                'provider' => $key,
                'label' => filled($provider['label'] ?? null) ? $provider['label'] : null,
                'enabled' => (bool) $provider['enabled'],
                'settings' => $settingsPayload === [] ? null : $settingsPayload,
                'script' => filled($provider['script'] ?? null) ? $provider['script'] : null,
                'position' => $position,
            ];

            $id = $provider['id'] ?? null;

            $instance = AnalyticsProviderInstance::query()
                ->where('general_setting_id', $settings->id)
                ->find($id);

            if ($instance instanceof AnalyticsProviderInstance) {
                $instance->update($attributes);
                $keptIds[] = $instance->id;

                continue;
            }

            // The owning settings row is server-side state, so it is written
            // directly rather than mass-assigned from a request payload.
            $created = new AnalyticsProviderInstance($attributes);
            $created->general_setting_id = $settings->id;
            $created->save();

            $keptIds[] = $created->id;
        }

        AnalyticsProviderInstance::query()
            ->where('general_setting_id', $settings->id)
            ->when($keptIds !== [], fn (Builder $query) => $query->whereNotIn('id', $keptIds))
            ->delete();

        // Keep the legacy Google column in step for any consumer that still
        // reads it, such as older API responses and SEO templates.
        $googleId = collect($providers)
            ->firstWhere('provider', 'google')['settings']['measurement_id'] ?? null;

        $settings->update([
            'google_analytics_id' => filled($googleId) ? $googleId : null,
        ]);
    }

    private function ensureSiteSettingExists(string $name, mixed $value): void
    {
        $exists = DB::table('settings')
            ->where('group', SiteSettings::group())
            ->where('name', $name)
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('settings')->insert([
            'group' => SiteSettings::group(),
            'name' => $name,
            'locked' => false,
            'payload' => json_encode($value, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $additional */
    private function renderSystemManagementPage(string $component, string $section, string $ability, array $additional = []): Response
    {
        $this->authorize($ability, GeneralSetting::class);

        return Inertia::render($component, [...$this->getSystemManagementPayload($section), ...$additional]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getSystemManagementPayload(string $activeSection): array
    {
        $generalSettingsService = app(GeneralSettingsService::class);
        $settings = $generalSettingsService->getGlobalSettingsModel();

        if (! $settings) {
            $settings = GeneralSetting::firstOrCreateGlobal([
                'site_name' => $this->siteSettings->getAppName(),
            ]);
            GeneralSetting::clearCache();
            $generalSettingsService->replaceGlobalSettings($settings);
        }
        $activeSchoolId = $generalSettingsService->getActiveSchoolId();
        $activeSchool = $activeSchoolId
            ? School::find($activeSchoolId)
            : School::where('is_active', true)->first();

        // Fallback if no active school is set and no active school found
        if (! $activeSchool) {
            $activeSchool = School::first();
        }

        $schools = School::all();
        $curriculumCapabilities = ($activeSection === 'school' && $activeSchool instanceof School)
            ? app(CurriculumCapabilityResolver::class)->forSchool($activeSchool)->values()->all()
            : [];

        $socialiteConfig = app(SocialiteProviderService::class)->config();

        // Mail transport belongs to the deployment. Do not read historical
        // database values: immutable Swarm tasks receive credentials as secrets.
        $finalMailConfig = [
            'driver' => config('mail.default'),
            'email_from_address' => config('mail.from.address'),
            'email_from_name' => config('mail.from.name'),
            'delivery_mode' => config('mail.default') === 'log' ? 'log' : 'external',
            'managed_by' => 'deployment',
        ];

        $frontendSettings = $settings->toArray();
        $frontendSettings['email_settings'] = Arr::except(
            $settings->email_settings ?? [],
            ['password', 'sequenzy_api_key'],
        );

        // Auto-detect third party services (excluding those configured elsewhere)
        $allServices = config('services', []);
        $excludedServices = ['github', 'facebook', 'twitter', 'linkedin', 'google'];
        $thirdPartyServices = array_diff_key($allServices, array_flip($excludedServices));
        $user = Auth::user();
        $analyticsService = app(AnalyticsSettingsService::class);

        abort_unless($user instanceof User, 403);

        $permissions = $user->getAllPermissionNames();

        return [
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar_url ?? null,
                'role' => $user->role?->getLabel() ?? 'Administrator',
                'permissions' => $permissions,
            ],
            'general_settings' => $frontendSettings,
            'active_school' => $activeSchool,
            'schools' => $schools,
            'curriculum_capabilities' => $curriculumCapabilities,
            'access' => [
                'active_section' => $activeSection,
                'sections' => $this->getSectionAccessMap($user),
            ],
            'socialite_config' => $socialiteConfig,
            'mail_config' => $finalMailConfig,
            'analytics' => $analyticsService->getFrontendConfig(),
            'analytics_catalog' => AnalyticsProviderCatalog::toFrontend(),
            'analytics_providers' => $analyticsService
                ->instances()
                ->map(static fn (AnalyticsProviderInstance $instance): array => [
                    'id' => $instance->id,
                    'provider' => $instance->provider,
                    'label' => $instance->label ?? '',
                    'enabled' => $instance->enabled,
                    'settings' => is_array($instance->settings) ? $instance->settings : [],
                    'script' => $instance->manualScript(),
                    'position' => $instance->position,
                ])
                ->values()
                ->all(),
            'error_reporting' => app(ErrorReportingService::class)->forAdministration(),
            'sentry' => app(ErrorReportingService::class)->get()['providers']['sentry'],
            'enrollment_pipeline' => $this->enrollmentPipelineService->getConfiguration(),
            'enrollment_stats' => $this->enrollmentPipelineService->getStatsConfiguration(),
            'api_management' => $activeSection === 'api'
                ? $generalSettingsService->getApiManagementConfig()
                : ($settings->more_configs['api_management'] ?? $generalSettingsService->getApiManagementConfig()),
            'mobile_passkeys' => $activeSection === 'api'
                ? app(\App\Services\MobilePasskeySettingsService::class)->adminPayload(request())
                : null,
            'grading_config' => $activeSection === 'grading'
                ? ($activeSchool instanceof School
                    ? app(GradingSystemService::class)->activeConfigurationForSchool($activeSchool, createWhenMissing: false)
                    : app(GradingSystemService::class)->getConfig())
                : ($settings->more_configs['grading'] ?? app(GradingSystemService::class)->getConfig()),
            'grade_release_clearance_required' => app(\App\Services\GradeReleaseService::class)->requiresClearance(),
            'grade_release_settings' => app(\App\Services\GradeReleaseService::class)->config(),
            'id_sequences' => $activeSection === 'identifiers'
                ? app(IdentifierGenerator::class)->configuration()
                : null,
            'student_configuration' => in_array($activeSection, ['identifiers', 'student_configuration'], true)
                ? app(\App\Services\StudentConfigurationService::class)->get()
                : null,
            'courses_with_subjects' => $activeSection === 'grading'
                ? app(GradingSystemService::class)->getCoursesWithSubjects()
                : [],
            'available_enrollment_courses' => $activeSection === 'pipeline'
                ? Course::query()
                    ->where('is_active', true)
                    ->orderBy('title')
                    ->get(['id', 'code', 'title'])
                    ->map(fn (Course $course): array => [
                        'id' => $course->id,
                        'code' => $course->code,
                        'title' => $course->title,
                    ])
                    ->values()
                    ->all()
                : [],
            'system_semester' => $generalSettingsService->getSystemDefaultSemester(),
            'system_school_year_start' => $generalSettingsService->getSystemDefaultSchoolYearStart(),
            'system_school_year_end' => $generalSettingsService->getSystemDefaultSchoolYearStart() + 1,
            'system_school_starting_date' => $generalSettingsService->getGlobalSchoolStartingDate()?->format('Y-m-d'),
            'system_school_ending_date' => $generalSettingsService->getGlobalSchoolEndingDate()?->format('Y-m-d'),
            'available_semesters' => $generalSettingsService->getAvailableSemesters(),
            'available_school_years' => $generalSettingsService->getAvailableSchoolYears(),
            'registrar_reporting' => $activeSection === 'school'
                ? app(RegistrarReportingSettingsService::class)->get()
                : ($settings->more_configs['registrar_reporting'] ?? ['maximum_year_level' => 4]),
            'public_api_url' => url('/api/v1/public/settings'),
            'mcp_server_url' => url('/mcp/koakademy'),
            'public_api_fields' => GeneralSettingsService::publicApiFieldDefinitions(),
            'available_roles' => Role::query()->orderBy('name')->pluck('name')->values(),
            // Branding settings from Spatie Settings
            'notification_channels' => $settings->more_configs['notification_channels'] ?? [
                'enabled_channels' => array_map(
                    fn (NotificationChannel $channel): string => $channel->value,
                    NotificationChannel::defaultChannels()
                ),
                'pusher' => [
                    'app_id' => config('broadcasting.connections.pusher.app_id', ''),
                    'key' => config('broadcasting.connections.pusher.key', ''),
                    'secret' => config('broadcasting.connections.pusher.secret', ''),
                    'cluster' => config('broadcasting.connections.pusher.options.cluster', 'mt1'),
                ],
                'sms' => [
                    'provider' => '',
                    'api_key' => '',
                    'sender_id' => '',
                ],
            ],
            'finance_document_settings' => $activeSection === 'finance_documents'
                ? app(FinanceDocumentSettingsService::class)->get()
                : ($settings->more_configs['finance_documents'] ?? []),
            'document_template_settings' => $activeSection === 'document_templates'
                ? app(DocumentTemplateSettingsService::class)->get()
                : ($settings->more_configs['document_templates'] ?? []),
            'tuition_payment_schedule_settings' => $activeSection === 'tuition_payment_schedule'
                ? app(TuitionPaymentScheduleSettingsService::class)->get()
                : ($settings->more_configs['tuition_payment_schedule'] ?? []),
            'application_integrations' => app(ApplicationIntegrationSettingsService::class)->get(),
            'third_party_services' => $settings->more_configs['third_party_services'] ?? $thirdPartyServices,
            'branding' => [
                'app_name' => $this->siteSettings->app_name,
                'app_short_name' => $this->siteSettings->app_short_name,
                'organization_name' => $this->siteSettings->organization_name,
                'organization_short_name' => $this->siteSettings->organization_short_name,
                'organization_address' => $this->siteSettings->organization_address,
                'support_email' => $this->siteSettings->support_email,
                'support_phone' => $this->siteSettings->support_phone,
                'tagline' => $this->siteSettings->tagline,
                'copyright_text' => $this->siteSettings->copyright_text,
                'theme_color' => $this->siteSettings->theme_color,
                'currency' => $this->siteSettings->currency,
                'auth_layout' => $this->siteSettings->getAuthLayout(),
                'default_country_code' => $this->siteSettings->getDefaultCountryCode(),
                'logo' => $this->siteSettings->getLogo(),
                'favicon' => $this->siteSettings->getFavicon(),
            ],
        ];
    }

    /**
     * @return array<string, array{can_view: bool, can_update: bool, view_permission: string, update_permission: string|null}>
     */
    private function getSectionAccessMap(User $user): array
    {
        $superAdminRoleName = (string) config('filament-shield.super_admin.name', 'super_admin');
        $hasFullAccess = $user->role === UserRole::SuperAdmin
            || $user->role === UserRole::Developer
            || $user->hasRole($superAdminRoleName)
            || $user->hasRole(UserRole::Developer->value);

        $definitions = SystemManagementPermissions::definitions();
        $access = [];

        if ($hasFullAccess) {
            foreach ($definitions as $section => $permission) {
                $access[$section] = [
                    'can_view' => true,
                    'can_update' => $permission['update'] !== null,
                    'view_permission' => $permission['view'],
                    'update_permission' => $permission['update'],
                ];
            }

            return $access;
        }

        $userPermissions = array_fill_keys(
            $user->getAllPermissionNames(),
            true,
        );

        foreach ($definitions as $section => $permission) {
            $viewPermission = $permission['view'];
            $updatePermission = $permission['update'];

            $hasUpdate = $updatePermission !== null && isset($userPermissions[$updatePermission]);
            $hasView = isset($userPermissions[$viewPermission]) || $hasUpdate;

            $access[$section] = [
                'can_view' => $hasView,
                'can_update' => $hasUpdate,
                'view_permission' => $viewPermission,
                'update_permission' => $updatePermission,
            ];
        }

        return $access;
    }

    private function deleteSchoolScopedRecords(int $schoolId): void
    {
        $tables = collect(Schema::getTableListing())
            ->filter(fn (string $table): bool => Str::afterLast($table, '.') !== 'schools' && Schema::hasColumn($table, 'school_id'))
            ->reject(fn (string $table): bool => in_array(Str::afterLast($table, '.'), ['users', 'enrollment_consent_records'], true))
            ->values();

        $pendingTables = $tables->all();

        while ($pendingTables !== []) {
            $remainingTables = [];
            $deletedAnyTable = false;

            foreach ($pendingTables as $table) {
                try {
                    DB::table($table)->where('school_id', $schoolId)->delete();
                    $deletedAnyTable = true;
                } catch (QueryException) {
                    $remainingTables[] = $table;
                }
            }

            if (! $deletedAnyTable && $remainingTables !== []) {
                $unresolved = implode(', ', $remainingTables);

                throw new RuntimeException("Unable to delete school-scoped records due to FK constraints for tables: {$unresolved}");
            }

            $pendingTables = $remainingTables;
        }
    }

    /**
     * Update .env file with given key-value pairs.
     *
     * @param  array<string, string|int|float|bool|null>  $values
     */
    private function updateEnvironmentFile(array $values): void
    {
        app(EnvironmentFileWriter::class)->update($values);
    }
}
