<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\Agents\AdminExecutiveAgent;
use App\Ai\Agents\BursarFinanceAgent;
use App\Ai\Agents\CampusSupportAgent;
use App\Ai\Agents\FacultyCopilotAgent;
use App\Ai\Agents\RegistrarAuditAgent;
use App\Ai\Agents\StudentAdvisorAgent;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Ai\AiAgentAccess;
use App\Services\Ai\AiChatRunService;
use App\Services\Ai\AiEndpointGuard;
use App\Services\Ai\AiSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Streaming\Events\Citation;
use Laravel\Ai\Streaming\Events\Error as StreamErrorEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Throwable;

/**
 * Sanctum-authenticated mobile/desktop AI Copilot API exposing KoAkademy's
 * 6 role-gated AI agents & 43 domain tools with structured approval cards.
 */
final class AiCopilotApiController extends Controller
{
    /** @var array<string, array{label: string, subtitle: string, suggestions: list<string>}> */
    private const array AGENT_METADATA = [
        'admin_executive' => [
            'label' => 'Executive Copilot',
            'subtitle' => 'Institution-wide KPIs, enrollments, finance & operations',
            'suggestions' => ['Summarize today\'s campus pulse', 'Check pending enrollments & holds', 'Review tuition collection health'],
        ],
        'registrar_auditor' => [
            'label' => 'Registrar Auditor',
            'subtitle' => 'Student records, curriculum compliance, waitlists & holds',
            'suggestions' => ['Audit incomplete student requirements', 'Check waitlist bottlenecks', 'Inspect student enrollment standing'],
        ],
        'bursar_finance' => [
            'label' => 'Finance & Bursar Copilot',
            'subtitle' => 'Tuition ledgers, collections, payment verification & balances',
            'suggestions' => ['Summarize collection rate & balances', 'Review open tuition update requests', 'Check overdue accounts'],
        ],
        'campus_support' => [
            'label' => 'Campus Support Desk',
            'subtitle' => 'Help desk tickets, scheduling conflicts & room availability',
            'suggestions' => ['Find available rooms right now', 'Summarize open support tickets', 'Check schedule conflicts'],
        ],
        'faculty_copilot' => [
            'label' => 'Faculty Teaching Copilot',
            'subtitle' => 'At-risk alerts, attendance summaries, grading & assignments',
            'suggestions' => ['Who is at risk across my classes?', 'Summarize attendance for my sections', 'Draft an assignment rubric'],
        ],
        'student_advisor' => [
            'label' => 'Student Academic Advisor',
            'subtitle' => 'Grades, GWA standing, schedule, deadlines & tuition explanations',
            'suggestions' => ['Explain my Statement of Account', 'What assignments are due soon?', 'Review my curriculum progress'],
        ],
    ];

    public function agents(Request $request, AiAgentAccess $access, AiSettingsService $settingsService): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $settings = $settingsService->get();
        $aiEnabled = (bool) ($settings['enabled'] ?? true);
        [$provider, $model] = $this->resolveDefaultProviderAndModel($settings);
        $providerReady = $aiEnabled && filled($provider);

        $enabledKeys = $access->enabledKeys($user);
        $agents = [];

        foreach ($enabledKeys as $key) {
            $meta = self::AGENT_METADATA[$key] ?? [
                'label' => ucwords(str_replace('_', ' ', $key)),
                'subtitle' => 'KoAkademy AI Assistant',
                'suggestions' => [],
            ];
            $agents[] = [
                'key' => $key,
                'label' => $meta['label'],
                'subtitle' => $meta['subtitle'],
                'suggestions' => $meta['suggestions'],
            ];
        }

        return response()->json([
            'data' => [
                'ai_enabled' => $aiEnabled,
                'provider_ready' => $providerReady,
                'default_provider' => $provider,
                'default_model' => $model,
                'default_agent' => $this->pickDefaultAgentForUser($user, $enabledKeys),
                'agents' => $agents,
            ],
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! Schema::hasTable('agent_conversations')) {
            return response()->json(['data' => []]);
        }

        $rows = DB::table('agent_conversations')
            ->where('user_id', $user->id)
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get(['id', 'title', 'created_at', 'updated_at']);

        return response()->json([
            'data' => $rows->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'title' => (string) ($row->title ?: 'New Conversation'),
                'created_at' => (string) $row->created_at,
                'updated_at' => (string) $row->updated_at,
            ])->values()->all(),
        ]);
    }

    public function showConversation(Request $request, string $conversationId): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! Schema::hasTable('agent_conversations') || ! Schema::hasTable('agent_conversation_messages')) {
            return response()->json(['error' => true, 'message' => 'Conversation storage unavailable.'], 404);
        }

        $conversation = DB::table('agent_conversations')
            ->where('id', $conversationId)
            ->where('user_id', $user->id)
            ->first();

        if (! $conversation) {
            return response()->json(['error' => true, 'message' => 'Conversation not found.'], 404);
        }

        $messages = DB::table('agent_conversation_messages')
            ->where('conversation_id', $conversationId)
            ->orderBy('created_at')
            ->limit(100)
            ->get(['id', 'role', 'content', 'created_at'])
            ->map(static fn (object $msg): array => [
                'id' => (string) $msg->id,
                'role' => (string) $msg->role,
                'content' => (string) ($msg->content ?? ''),
                'created_at' => (string) $msg->created_at,
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'id' => (string) $conversation->id,
                'title' => (string) ($conversation->title ?: 'Conversation'),
                'messages' => $messages,
            ],
        ]);
    }

    public function chat(
        Request $request,
        AiAgentAccess $agentAccess,
        AiSettingsService $settingsService,
        AiChatRunService $runService,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $settingsService->applyRuntimeConfig();
        $aiSettings = $settingsService->get();

        if (! ($aiSettings['enabled'] ?? true)) {
            return response()->json([
                'error' => true,
                'message' => 'AI Assistant services are currently disabled by the administration.',
                'code' => 'AI_DISABLED',
            ], 503);
        }

        $validated = $request->validate([
            'agent' => ['nullable', 'string', Rule::in(AiAgentAccess::AGENT_KEYS)],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'message' => ['nullable', 'string', 'max:4000', 'required_without:decisions'],
            'decisions' => ['nullable', 'array', 'required_without:message'],
            'decisions.*.action' => ['required_with:decisions', Rule::in(['approve', 'reject'])],
            'decisions.*.result' => ['nullable', 'string'],
            'provider' => ['nullable', 'string', 'max:64'],
            'model' => ['nullable', 'string', 'max:255'],
        ]);

        $enabledKeys = $agentAccess->enabledKeys($user);
        $agentKey = (string) ($validated['agent'] ?? $this->pickDefaultAgentForUser($user, $enabledKeys) ?? '');

        if ($agentKey === '' || ! $agentAccess->isEnabled($agentKey, $user)) {
            return response()->json([
                'error' => true,
                'message' => 'No active AI copilot agent is enabled for your role.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $explicitProvider = isset($validated['provider']) && mb_trim((string) $validated['provider']) !== ''
            ? mb_trim((string) $validated['provider'])
            : null;
        $explicitModel = isset($validated['model']) && mb_trim((string) $validated['model']) !== ''
            ? mb_trim((string) $validated['model'])
            : null;

        if ($explicitProvider === null && $explicitModel !== null && str_contains($explicitModel, ':')) {
            [$p, $m] = explode(':', $explicitModel, 2);
            $explicitProvider = mb_trim($p);
            $explicitModel = mb_trim($m) !== '' ? mb_trim($m) : null;
        }

        if ($explicitProvider !== null && ! $this->isProviderAvailable($aiSettings, $explicitProvider)) {
            return response()->json([
                'error' => true,
                'message' => 'The requested AI provider is disabled or not configured on this server.',
                'code' => 'PROVIDER_UNAVAILABLE',
            ], 422);
        }

        [$selectedProvider, $selectedModel] = $this->resolveDefaultProviderAndModel(
            $aiSettings,
            $explicitProvider,
            $explicitModel,
        );

        if (blank($selectedProvider)) {
            return response()->json([
                'error' => true,
                'message' => 'No AI provider is currently configured on this server.',
                'code' => 'AI_UNCONFIGURED',
            ], 503);
        }

        $this->configureCustomProviderIfNeeded($aiSettings, (string) $selectedProvider, $selectedModel);

        $agent = $this->resolveAgent($agentKey);
        $conversationId = isset($validated['conversation_id']) && mb_trim((string) $validated['conversation_id']) !== ''
            ? mb_trim((string) $validated['conversation_id'])
            : null;

        if (isset($validated['decisions']) && $conversationId === null) {
            return response()->json([
                'error' => true,
                'message' => 'A conversation_id is required when submitting tool approval decisions.',
                'code' => 'CONVERSATION_REQUIRED',
            ], 422);
        }

        if ($conversationId !== null) {
            $runService->conversation($user, $conversationId);
            $agentInstance = $agent->continue($conversationId, as: $user);
        } else {
            $agentInstance = $agent->forUser($user);
        }

        $prompt = isset($validated['decisions'])
            ? Decisions::from($runService->normalizeDecisions($validated['decisions']))
            : (string) ($validated['message'] ?? '');

        $answerText = '';
        $toolCalls = [];
        $pendingApprovals = [];
        $citations = [];
        $errorText = null;

        try {
            $stream = $agentInstance->stream(
                prompt: $prompt,
                provider: $selectedProvider,
                model: $selectedModel,
            );

            foreach ($stream as $event) {
                if ($event instanceof TextDelta) {
                    $answerText .= (string) $event->delta;
                } elseif ($event instanceof ToolCall) {
                    $toolCalls[] = [
                        'id' => (string) $event->toolCall->id,
                        'name' => (string) $event->toolCall->name,
                        'arguments' => $event->toolCall->arguments,
                        'status' => 'called',
                    ];
                } elseif ($event instanceof ToolResult) {
                    $toolCalls[] = [
                        'id' => (string) $event->toolResult->id,
                        'name' => (string) $event->toolResult->name,
                        'successful' => (bool) $event->successful,
                        'error' => $event->error,
                        'status' => $event->successful ? 'succeeded' : 'failed',
                    ];
                } elseif ($event instanceof ToolApprovalRequest) {
                    foreach ($event->pendingApprovals as $approval) {
                        $pendingApprovals[] = [
                            'approval_id' => (string) $approval->id,
                            'tool' => (string) $approval->tool,
                            'reason' => (string) ($approval->reason ?? 'Requires your confirmation before modifying records.'),
                            'arguments' => $approval->arguments,
                        ];
                    }
                } elseif ($event instanceof Citation) {
                    $citations[] = [
                        'title' => (string) $event->citation->title,
                        'url' => (string) $event->citation->url,
                    ];
                } elseif ($event instanceof StreamErrorEvent) {
                    $errorText = (string) $event;
                }
            }

            $resolvedConversationId = $stream->conversationId ?? $agentInstance->currentConversation() ?? $conversationId;
        } catch (Throwable $e) {
            Log::warning('Mobile AI copilot request failed.', [
                'agent' => $agentKey,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            $payload = [
                'error' => true,
                'message' => 'AI Copilot could not complete that request right now.',
                'code' => 'AI_EXECUTION_FAILED',
            ];
            if (config('app.debug')) {
                $payload['detail'] = $e->getMessage();
            }

            return response()->json($payload, 502);
        }

        if ($errorText !== null && mb_trim($answerText) === '' && $pendingApprovals === []) {
            return response()->json([
                'error' => true,
                'message' => $errorText,
                'code' => 'AI_STREAM_ERROR',
            ], 502);
        }

        $meta = self::AGENT_METADATA[$agentKey] ?? ['suggestions' => []];

        return response()->json([
            'data' => [
                'conversation_id' => $resolvedConversationId,
                'agent' => $agentKey,
                'status' => $pendingApprovals !== [] ? 'approval_required' : 'completed',
                'answer' => mb_trim($answerText),
                'tool_calls' => $toolCalls,
                'pending_approvals' => $pendingApprovals,
                'citations' => $citations,
                'suggestions' => $meta['suggestions'],
            ],
        ]);
    }

    /**
     * @param  list<string>  $enabledKeys
     */
    private function pickDefaultAgentForUser(User $user, array $enabledKeys): ?string
    {
        if ($enabledKeys === []) {
            return null;
        }

        $preferred = match (true) {
            $user->isStudentRole() => 'student_advisor',
            $user->isFaculty() => 'faculty_copilot',
            default => 'admin_executive',
        };

        return in_array($preferred, $enabledKeys, true) ? $preferred : $enabledKeys[0];
    }

    private function resolveAgent(string $agentKey): Agent
    {
        return match ($agentKey) {
            'admin_executive' => new AdminExecutiveAgent,
            'student_advisor' => new StudentAdvisorAgent,
            'faculty_copilot' => new FacultyCopilotAgent,
            'registrar_auditor' => new RegistrarAuditAgent,
            'bursar_finance' => new BursarFinanceAgent,
            'campus_support' => new CampusSupportAgent,
            default => abort(404, 'Unknown AI assistant agent.'),
        };
    }

    /**
     * @param  array<string, mixed>  $aiSettings
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveDefaultProviderAndModel(array $aiSettings, ?string $requestedProvider = null, ?string $requestedModel = null): array
    {
        $selectedProvider = $requestedProvider;
        $selectedModel = $requestedModel;

        if (is_string($selectedModel) && str_contains($selectedModel, ':') && blank($selectedProvider)) {
            [$p, $m] = explode(':', $selectedModel, 2);
            $selectedProvider = mb_trim($p);
            $selectedModel = mb_trim($m) !== '' ? mb_trim($m) : null;
        }

        if (filled($selectedProvider)) {
            if (! $this->isProviderAvailable($aiSettings, (string) $selectedProvider)) {
                return [null, null];
            }

            $cfg = $aiSettings['providers'][$selectedProvider] ?? $aiSettings['custom_providers'][$selectedProvider] ?? [];

            return [
                (string) $selectedProvider,
                filled($selectedModel) ? $selectedModel : (($cfg['default_chat_model'] ?? null) ?: null),
            ];
        }

        $primaryKey = (string) ($aiSettings['primary_provider'] ?? config('ai.default', 'anthropic'));
        if ($primaryKey !== '' && $this->isProviderAvailable($aiSettings, $primaryKey)) {
            $primaryConfig = $aiSettings['providers'][$primaryKey] ?? $aiSettings['custom_providers'][$primaryKey] ?? [];

            return [$primaryKey, ($primaryConfig['default_chat_model'] ?? null) ?: null];
        }

        foreach ($aiSettings['custom_providers'] ?? [] as $ck => $custom) {
            if ($this->isProviderAvailable($aiSettings, (string) $ck)) {
                return [(string) $ck, ($custom['default_chat_model'] ?? null) ?: null];
            }
        }

        foreach (AiSettingsService::supportedProviders() as $sk => $_smeta) {
            if ($this->isProviderAvailable($aiSettings, (string) $sk)) {
                $scfg = $aiSettings['providers'][$sk] ?? [];

                return [(string) $sk, ($scfg['default_chat_model'] ?? null) ?: null];
            }
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $aiSettings
     */
    private function isProviderAvailable(array $aiSettings, string $providerKey): bool
    {
        if (isset($aiSettings['custom_providers'][$providerKey]) && is_array($aiSettings['custom_providers'][$providerKey])) {
            $custom = $aiSettings['custom_providers'][$providerKey];

            return (bool) ($custom['enabled'] ?? false) && filled($custom['base_url'] ?? '');
        }

        $supported = AiSettingsService::supportedProviders();
        if (! isset($supported[$providerKey])) {
            return false;
        }

        $cfg = is_array($aiSettings['providers'][$providerKey] ?? null) ? $aiSettings['providers'][$providerKey] : [];
        if (! (bool) ($cfg['enabled'] ?? false)) {
            return false;
        }

        if ($supported[$providerKey]['requires_key']) {
            $hasKey = filled($cfg['api_key'] ?? '') || filled(config("ai.providers.{$providerKey}.key"));
            if (! $hasKey) {
                return false;
            }
        }

        if ($providerKey === 'openai-compatible') {
            return filled($cfg['base_url'] ?? '') || filled(config("ai.providers.{$providerKey}.url"));
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $aiSettings
     */
    private function configureCustomProviderIfNeeded(array $aiSettings, string $selectedProvider, ?string $selectedModel): void
    {
        if (! isset($aiSettings['custom_providers'][$selectedProvider])) {
            return;
        }

        $custom = $aiSettings['custom_providers'][$selectedProvider];
        $chatModel = filled($selectedModel) ? $selectedModel : ($custom['default_chat_model'] ?: 'default');
        $cleanUrl = app(AiEndpointGuard::class)->normalize((string) $custom['base_url']);
        if (! str_ends_with($cleanUrl, '/v1')) {
            $cleanUrl .= '/v1';
        }

        config([
            "ai.providers.{$selectedProvider}" => [
                'driver' => 'openai-compatible',
                'url' => $cleanUrl,
                'key' => (string) ($custom['api_key'] ?? ''),
                'headers' => is_array($custom['headers'] ?? null) ? $custom['headers'] : [],
                'models' => [
                    'text' => [
                        'default' => $chatModel,
                    ],
                ],
            ],
        ]);
    }
}
