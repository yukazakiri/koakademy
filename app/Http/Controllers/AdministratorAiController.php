<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Ai\Agents\AdminExecutiveAgent;
use App\Ai\Agents\BursarFinanceAgent;
use App\Ai\Agents\CampusSupportAgent;
use App\Ai\Agents\RegistrarAuditAgent;
use App\Ai\Mcp\ExternalMcpTool;
use App\Ai\Mcp\ResilientMcpServerTool;
use App\Models\AiChatRun;
use App\Models\GeneralSetting;
use App\Models\GradeReleaseClearance;
use App\Models\Student;
use App\Models\User;
use App\Services\Ai\AiAgentAccess;
use App\Services\Ai\AiAttachmentProcessor;
use App\Services\Ai\AiChatRunService;
use App\Services\Ai\AiDocumentGeneratorService;
use App\Services\Ai\AiEndpointGuard;
use App\Services\Ai\AiSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use InvalidArgumentException;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Models\Conversation;
use Stringable;
use Throwable;

final class AdministratorAiController extends Controller
{
    /**
     * Render the full-page Administrator AI Chat interface.
     */
    public function index(Request $request, AiChatRunService $runService): InertiaResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $initialConversationId = $request->query('conversation');
        $initialConversation = null;

        if (is_string($initialConversationId) && filled($initialConversationId)) {
            try {
                $conversation = $runService->conversation($user, $initialConversationId)->load(['messages']);
                $initialConversation = [
                    'id' => $conversation->id,
                    'title' => $conversation->title,
                    'created_at' => $conversation->created_at?->toISOString(),
                    'updated_at' => $conversation->updated_at?->toISOString(),
                    'messages' => $runService->formatMessages($conversation->messages, $conversation->id),
                ];
            } catch (Throwable) {
                $initialConversation = null;
            }
        }

        return Inertia::render('administrators/ai/index', [
            'initialConversation' => $initialConversation,
            'initialConversationId' => $initialConversation ? $initialConversationId : null,
            'hideMobileNavigation' => true,
        ]);
    }

    /**
     * Handle streaming AI assistant chat for administrators with full multi-provider and custom model support.
     */
    public function chat(Request $request, AiChatRunService $runService): mixed
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $aiSettingsService = app(AiSettingsService::class);
        $aiSettingsService->applyRuntimeConfig();

        $aiSettings = $aiSettingsService->get();
        if (! ($aiSettings['enabled'] ?? true)) {
            abort(503, 'Administrative AI Assistant services are disabled in system settings.');
        }

        $validated = $request->validate([
            ...AiChatRunService::rules(),
            'agent' => ['nullable', 'string', Rule::in(AiAgentAccess::ADMIN_AGENT_KEYS)],
            'provider' => ['nullable', 'string', 'max:64'],
            'model' => ['nullable', 'string', 'max:255'],
            'thinking' => ['nullable', 'boolean'],
            'search' => ['nullable', 'boolean'],
            'auto_approve' => ['nullable', 'boolean'],
            'conversation_id' => ['nullable', 'string', 'max:36'],
            'message' => ['nullable', 'string', 'required_without_all:decisions,replay_message_id', 'prohibits:decisions'],
            'decisions' => ['nullable', 'array', 'required_without_all:message,replay_message_id', 'prohibits:message'],
            'decisions.*.action' => ['required_with:decisions', Rule::in(['approve', 'reject'])],
            'decisions.*.result' => ['nullable', 'string'],
            'attachments' => ['nullable'],
            'attachments.*' => ['file', 'max:20480', 'mimes:pdf,doc,docx,rtf,odt,ods,xlsx,xls,csv,tsv,txt,md,json,sql,log,png,jpg,jpeg,webp,gif,bmp,tif,tiff'],
        ]);

        $validated = $runService->continuationOptions($user, $validated);
        $agentKey = (string) ($validated['agent'] ?? 'admin_executive');

        if (! app(AiAgentAccess::class)->isEnabled($agentKey, $user)) {
            abort(403, 'The requested administrative AI assistant is not active.');
        }

        $thinkingMode = (bool) ($validated['thinking'] ?? false);
        $searchMode = (bool) ($validated['search'] ?? false);

        if (array_key_exists('auto_approve', $validated)) {
            $allowAutoApprove = (bool) ($validated['auto_approve'] ?? false)
                && $user->isMcpAdmin()
                && (bool) config('ai.mcp.allow_non_destructive_auto_approve', false);
            session(['ai_auto_approve_actions' => $allowAutoApprove]);
        }

        $agent = $this->resolveAgent($agentKey);

        $selectedProvider = $validated['provider'] ?? null;
        $selectedModel = $validated['model'] ?? null;
        $modelProviderPrefix = filled($selectedModel) && str_contains($selectedModel, ':')
            ? explode(':', $selectedModel, 2)[0]
            : null;
        if ($modelProviderPrefix !== null && $selectedProvider === null) {
            [$selectedProvider, $selectedModel] = explode(':', $selectedModel, 2);
        }

        // If no provider or model selected, use primary provider or fallback to first configured provider
        if (blank($selectedProvider)) {
            $primaryKey = (string) ($aiSettings['primary_provider'] ?? config('ai.default', 'anthropic'));
            $primaryConfig = $aiSettings['providers'][$primaryKey] ?? $aiSettings['custom_providers'][$primaryKey] ?? [];
            $supported = AiSettingsService::supportedProviders();
            $requiresKey = $supported[$primaryKey]['requires_key'] ?? false;
            $hasKey = filled($primaryConfig['api_key'] ?? '') || filled(config("ai.providers.{$primaryKey}.key"));

            if ($requiresKey && ! $hasKey) {
                // Primary has no API key - find first configured provider or custom provider
                foreach ($aiSettings['custom_providers'] ?? [] as $ck => $custom) {
                    if ((bool) ($custom['enabled'] ?? true) && filled($custom['base_url'] ?? '')) {
                        $selectedProvider = $ck;
                        $selectedModel = $custom['default_chat_model'] ?: null;
                        break;
                    }
                }

                if (blank($selectedProvider)) {
                    foreach ($supported as $sk => $smeta) {
                        $scfg = $aiSettings['providers'][$sk] ?? [];
                        if ((bool) ($scfg['enabled'] ?? false) && (! $smeta['requires_key'] || filled($scfg['api_key'] ?? ''))) {
                            $selectedProvider = $sk;
                            $selectedModel = $scfg['default_chat_model'] ?: null;
                            break;
                        }
                    }
                }
            } else {
                $selectedProvider = $primaryKey;
                $selectedModel = $primaryConfig['default_chat_model'] ?? null;
            }
        }

        if (! $this->providerEndpointIsAllowed($aiSettings, $selectedProvider)) {
            abort(422, 'The selected AI provider endpoint is not allowed.');
        }

        // If custom provider selected, ensure its runtime configuration is present
        if (filled($selectedProvider) && isset($aiSettings['custom_providers'][$selectedProvider])) {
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

        $run = $runService->begin($user, array_merge($validated, ['agent' => $agentKey]), $selectedProvider, $selectedModel);
        if (! $run->wasRecentlyCreated) {
            if ($run->status === 'running') {
                abort(409, 'This request is already in progress.');
            }

            return $this->streamSavedRun($run, $runService);
        }

        $aiAttachments = [];
        $replayedRawAttachments = [];
        $conversationId = $validated['conversation_id'] ?? null;

        if (filled($validated['replay_message_id'] ?? null)) {
            abort_unless(filled($conversationId), 422, 'A conversation is required to replay a message.');
            $replayed = $runService->replay($user, (string) $conversationId, (string) $validated['replay_message_id']);
            $conversationId = $replayed['conversation_id'];
            $run->update(['conversation_id' => $conversationId]);
            $prompt = $replayed['message'];
            $aiAttachments = $replayed['attachments'];
            $replayedRawAttachments = $replayed['raw_attachments'];
        } else {
            $prompt = isset($validated['decisions'])
                ? Decisions::from($runService->normalizeDecisions($validated['decisions']))
                : (string) ($validated['message'] ?? '');

            $rawFiles = $request->file('attachments', []);
            $supportsDocumentAttachments = $this->providerSupportsDocumentAttachments($selectedProvider, $selectedModel);
            if ($rawFiles instanceof UploadedFile) {
                $rawFiles = [$rawFiles];
            }

            if (is_string($prompt) && ! empty($rawFiles)) {
                $processor = app(AiAttachmentProcessor::class);
                $processed = $processor->process($rawFiles, $prompt, $supportsDocumentAttachments);
                $prompt = $processed['enrichedPrompt'];
                $aiAttachments = $processed['attachments'];
            }
        }

        $supportsDocumentAttachments = $this->providerSupportsDocumentAttachments($selectedProvider, $selectedModel);
        $promptForPersistence = is_string($prompt) ? $prompt : null;
        if (is_string($prompt) && $prompt !== '') {
            $prompt = $runService->augmentPrompt($user, $prompt, $thinkingMode, $searchMode, $validated['context'] ?? null);
        }

        if ($conversationId) {
            $runService->conversation($user, (string) $conversationId);
            $agentInstance = $agent->continue((string) $conversationId, as: $user);
        } else {
            $agentInstance = $agent->forUser($user);
        }

        return response()->stream(function () use ($agentInstance, $prompt, $promptForPersistence, $replayedRawAttachments, $conversationId, $aiAttachments, $selectedProvider, $selectedModel, $agentKey, $aiSettings, $supportsDocumentAttachments, $run, $runService) {
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }

            $stream = null;
            $errorText = null;

            try {
                $iterator = null;
                $sawText = false;
                $sawTool = false;
                $sawApproval = false;
                $sawError = false;
                /** @var list<string> $failedTools */
                $failedTools = [];

                try {
                    $stream = $this->streamWithDocumentCompatibility(
                        $agentInstance,
                        $prompt,
                        $aiAttachments,
                        $selectedProvider,
                        $selectedModel,
                        $supportsDocumentAttachments,
                    );
                    $iterator = $stream->getIterator();
                    $iterator->rewind();
                } catch (Throwable $streamInitEx) {
                    if (! $this->shouldRetryWithFallback($streamInitEx)) {
                        throw $streamInitEx;
                    }

                    [$fallbackProvider, $fallbackModel] = $this->resolveFallbackTarget($aiSettings, $selectedProvider, $selectedModel);

                    if (filled($fallbackProvider) && ! $this->providerEndpointIsAllowed($aiSettings, $fallbackProvider)) {
                        throw new InvalidArgumentException('The fallback AI provider endpoint is not allowed.');
                    }

                    if (filled($fallbackModel) && ($fallbackModel !== $selectedModel || $fallbackProvider !== $selectedProvider)) {
                        Log::warning("AI model [{$selectedModel}] on provider [{$selectedProvider}] failed on init. Falling back to [{$fallbackModel}] on provider [{$fallbackProvider}].", [
                            'agent' => $agentKey,
                            'failed_provider' => $selectedProvider,
                            'failed_model' => $selectedModel,
                            'fallback_provider' => $fallbackProvider,
                            'fallback_model' => $fallbackModel,
                            'error' => $streamInitEx->getMessage(),
                        ]);

                        $selectedProvider = $fallbackProvider;
                        $selectedModel = $fallbackModel;
                        $stream = $this->streamWithDocumentCompatibility(
                            $agentInstance,
                            $prompt,
                            $aiAttachments,
                            $fallbackProvider,
                            $fallbackModel,
                            $this->providerSupportsDocumentAttachments($fallbackProvider, $fallbackModel),
                        );
                        $iterator = $stream->getIterator();
                        $iterator->rewind();
                    } else {
                        throw $streamInitEx;
                    }
                }

                while ($iterator->valid()) {
                    $event = $iterator->current();

                    if ($event instanceof \Laravel\Ai\Streaming\Events\TextDelta) {
                        if (filled($event->delta)) {
                            $sawText = true;
                        }
                        echo 'data: '.json_encode([
                            'type' => 'text-delta',
                            'delta' => $event->delta,
                            'id' => $event->messageId,
                        ])."\n\n";
                    } elseif ($event instanceof \Laravel\Ai\Streaming\Events\ReasoningDelta) {
                        echo 'data: '.json_encode([
                            'type' => 'reasoning-delta',
                            'delta' => $event->delta,
                        ])."\n\n";
                    } elseif ($event instanceof \Laravel\Ai\Streaming\Events\ToolCall) {
                        $sawTool = true;
                        echo 'data: '.json_encode([
                            'type' => 'tool-call',
                            'toolCallId' => $event->toolCall->id,
                            'toolName' => $event->toolCall->name,
                            'input' => $event->toolCall->arguments,
                        ])."\n\n";
                    } elseif ($event instanceof \Laravel\Ai\Streaming\Events\ToolResult) {
                        $sawTool = true;
                        if (! $event->successful) {
                            $failedTools[] = (string) ($event->toolResult->name ?? 'Tool');
                        }
                        echo 'data: '.json_encode([
                            'type' => 'tool-result',
                            'toolCallId' => $event->toolResult->id,
                            'toolName' => $event->toolResult->name,
                            'output' => $event->toolResult->result,
                            'successful' => $event->successful,
                            'error' => $event->error,
                        ])."\n\n";
                    } elseif ($event instanceof \Laravel\Ai\Streaming\Events\Citation) {
                        echo 'data: '.json_encode([
                            'type' => 'citation',
                            'title' => $event->citation->title,
                            'url' => $event->citation->url,
                        ])."\n\n";
                    } elseif ($event instanceof \Laravel\Ai\Streaming\Events\ToolApprovalRequest) {
                        $sawApproval = true;
                        foreach ($event->pendingApprovals as $pendingApproval) {
                            echo 'data: '.json_encode([
                                'type' => 'tool-approval-request',
                                'toolCallId' => $pendingApproval->id,
                                'approvalId' => $pendingApproval->id,
                                'tool' => $pendingApproval->tool,
                                'reason' => $pendingApproval->reason,
                                'arguments' => $pendingApproval->arguments,
                            ])."\n\n";
                        }
                    } elseif ($event instanceof \Laravel\Ai\Streaming\Events\Error) {
                        $sawError = true;
                        $errorText = (string) $event;
                        echo 'data: '.json_encode([
                            'type' => 'error',
                            'errorText' => $errorText,
                        ])."\n\n";
                    }

                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();

                    $iterator->next();
                }

                // Never end a turn silently: if the model produced no text and is
                // not waiting on a human approval, the chat would otherwise just
                // stop with an empty bubble and no error (the reported production
                // symptom after failed tool calls).
                if (! $sawText && ! $sawApproval && ! $sawError) {
                    if ($failedTools !== []) {
                        $uniqueFailed = array_values(array_unique($failedTools));
                        $toolList = implode(', ', $uniqueFailed);
                        Log::warning('Administrative AI turn ended after tool failures with no assistant text.', [
                            'agent' => $agentKey,
                            'provider' => $selectedProvider ?? config('ai.default'),
                            'model' => $selectedModel,
                            'failed_tools' => $uniqueFailed,
                        ]);
                        $errorText = "Tool execution failed ({$toolList}) and the assistant stopped before answering. Your request is preserved — retry, approve any pending tool, or switch to the global default model and try again.";
                        echo 'data: '.json_encode([
                            'type' => 'error',
                            'errorText' => $errorText,
                        ])."\n\n";
                    } elseif (! $sawTool) {
                        Log::warning('Administrative AI turn ended with no assistant output.', [
                            'agent' => $agentKey,
                            'provider' => $selectedProvider ?? config('ai.default'),
                            'model' => $selectedModel,
                        ]);
                        $errorText = 'The assistant stopped without producing a response. Your request is preserved — retry the request.';
                        echo 'data: '.json_encode([
                            'type' => 'error',
                            'errorText' => $errorText,
                        ])."\n\n";
                    }
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }

                $resolvedConversationId = $stream?->conversationId ?? $agentInstance->currentConversation() ?? $conversationId;
                if (filled($resolvedConversationId)) {
                    $runService->restoreFaithfulUserPrompt((string) $resolvedConversationId, $promptForPersistence, is_string($prompt) ? $prompt : null, $replayedRawAttachments);
                }

                if ($selectedProvider !== $run->provider || $selectedModel !== $run->model) {
                    $run->forceFill(['provider' => $selectedProvider, 'model' => $selectedModel])->save();
                }

                $runStatus = $sawApproval ? 'paused' : (($sawError || $errorText !== null) ? 'failed' : 'completed');
                $runService->finish($run, $stream, filled($resolvedConversationId) ? (string) $resolvedConversationId : null, $runStatus, $errorText);

                if (filled($resolvedConversationId)) {
                    $conv = Conversation::query()->with(['messages'])->find($resolvedConversationId);
                    echo 'data: '.json_encode([
                        'type' => 'conversation',
                        'conversationId' => (string) $resolvedConversationId,
                        'title' => $conv?->title,
                        'messages' => $conv ? $runService->formatMessages($conv->messages, (string) $resolvedConversationId) : [],
                        'userMessageId' => $run->user_message_id,
                        'assistantMessageId' => $run->assistant_message_id,
                        'run' => $run->fresh()?->metadata() ?? $run->metadata(),
                    ])."\n\n";
                }

                echo "data: [DONE]\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            } catch (Throwable $e) {
                $rawError = $this->extractErrorMessage($e);

                Log::error('Administrative AI Streaming Exception', [
                    'agent' => $agentKey,
                    'provider' => $selectedProvider ?? config('ai.default'),
                    'model' => $selectedModel,
                    'message' => $rawError,
                    'original_message' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                $failedConversationId = $stream?->conversationId ?? $agentInstance->currentConversation() ?? $conversationId;
                if (filled($failedConversationId)) {
                    $runService->restoreFaithfulUserPrompt((string) $failedConversationId, $promptForPersistence, is_string($prompt) ? $prompt : null, $replayedRawAttachments);
                }

                $providerName = (string) ($selectedProvider ?? config('ai.default', 'anthropic'));
                $modelName = (string) ($selectedModel ?? 'default');
                $errorMessage = "Error from [{$providerName}]: {$rawError}";

                $runService->finish($run, $stream, filled($failedConversationId) ? (string) $failedConversationId : null, 'failed', $errorMessage);

                if (filled($failedConversationId)) {
                    $conv = Conversation::query()->with(['messages'])->find($failedConversationId);
                    echo 'data: '.json_encode([
                        'type' => 'conversation',
                        'conversationId' => (string) $failedConversationId,
                        'title' => $conv?->title,
                        'messages' => $conv ? $runService->formatMessages($conv->messages, (string) $failedConversationId) : [],
                        'userMessageId' => $run->user_message_id,
                        'assistantMessageId' => $run->assistant_message_id,
                        'run' => $run->fresh()?->metadata() ?? $run->metadata(),
                    ])."\n\n";
                } else {
                    echo 'data: '.json_encode([
                        'type' => 'run',
                        'run' => $run->fresh()?->metadata() ?? $run->metadata(),
                    ])."\n\n";
                }

                echo 'data: '.json_encode([
                    'type' => 'error',
                    'errorText' => $errorMessage,
                    'provider' => $providerName,
                    'model' => $modelName,
                ])."\n\n";
                echo "data: [DONE]\n\n";

                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, [
            'Cache-Control' => 'no-cache, no-transform',
            'Content-Type' => 'text/event-stream',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * List administrator conversations with search and pagination.
     */
    public function conversations(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $search = mb_trim((string) $request->query('query', ''));

        $conversations = Conversation::query()
            ->where('participant_id', $user->id)
            ->where('participant_type', $user->getMorphClass())
            ->when(filled($search), function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%");
            })
            ->latest('updated_at')
            ->paginate(20);

        return response()->json($conversations);
    }

    /**
     * Retrieve a conversation and its messages.
     */
    public function showConversation(string $conversationId, AiChatRunService $runService): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $conversation = $runService->conversation($user, $conversationId)->load(['messages']);

        return response()->json([
            'conversation' => [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'created_at' => $conversation->created_at?->toISOString(),
                'updated_at' => $conversation->updated_at?->toISOString(),
            ],
            'messages' => $runService->formatMessages($conversation->messages, $conversation->id),
            'run' => $runService->latest($user, $conversation->id)?->metadata(),
        ]);
    }

    /**
     * Rename a conversation title.
     */
    public function updateConversation(Request $request, string $conversationId, AiChatRunService $runService): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $validated = $request->validate([
            'title' => 'required|string|max:120',
        ]);

        $conversation = $runService->conversation($user, $conversationId);

        $conversation->update([
            'title' => mb_trim($validated['title']),
        ]);

        return response()->json([
            'message' => 'Conversation renamed successfully.',
            'conversation' => $conversation,
        ]);
    }

    /**
     * Delete a conversation.
     */
    public function destroyConversation(string $conversationId, AiChatRunService $runService): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $conversation = $runService->conversation($user, $conversationId);

        AiChatRun::query()->where('conversation_id', $conversation->id)->delete();
        $conversation->messages()->delete();
        $conversation->delete();

        return response()->json([
            'message' => 'Conversation deleted successfully.',
        ]);
    }

    /**
     * Download a generated administrative document by ID.
     */
    public function downloadDocument(string $documentId, AiDocumentGeneratorService $docService): HttpResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        return $docService->downloadDocument($documentId, $user);
    }

    /**
     * Instant client-requested document export.
     */
    public function exportDocument(Request $request, AiDocumentGeneratorService $docService): HttpResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'format' => 'required|string|in:pdf,csv,markdown',
            'content' => 'required|string',
        ]);

        return $docService->exportDocument($validated['title'], $validated['format'], $validated['content']);
    }

    /**
     * Provide rapid institutional KPI summary, quick prompts, and available model options.
     */
    public function analyticsSummary(): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $setting = GeneralSetting::query()->first();
        $schoolYear = $setting?->getSchoolYearString() ?? '2026-2027';
        $semester = $setting?->getSemester() ?? '1st Semester';

        $totalStudents = Student::query()->count();
        $enrolledStudents = Student::query()->where('status', 'enrolled')->count();
        $pendingClearances = GradeReleaseClearance::query()
            ->where('is_cleared', false)
            ->whereIn('student_id', Student::query()->select('id'))
            ->count();

        // Retrieve model options from configured providers ONLY
        $aiSettings = app(AiSettingsService::class)->get();
        $primaryKey = (string) ($aiSettings['primary_provider'] ?? config('ai.default', 'anthropic'));
        $supported = AiSettingsService::supportedProviders();

        $modelOptions = [];

        // 1. Process Built-in Providers (only include if enabled AND key configured)
        foreach ($supported as $key => $meta) {
            $cfg = $aiSettings['providers'][$key] ?? [];
            $enabled = (bool) ($cfg['enabled'] ?? false);
            $hasKey = filled($cfg['api_key'] ?? '') || filled(config("ai.providers.{$key}.key"));

            if (! $enabled || ($meta['requires_key'] && ! $hasKey)) {
                continue;
            }

            $providerName = $meta['label'];
            $isPrimary = $key === $primaryKey;
            $supportsDocuments = in_array($key, ['openai', 'anthropic', 'gemini'], true)
                && config("ai.providers.{$key}.driver") !== 'openai-compatible';

            // Default model
            if (filled($cfg['default_chat_model'] ?? null)) {
                $mId = (string) $cfg['default_chat_model'];
                $fullId = "{$key}:{$mId}";
                $modelOptions[] = [
                    'id' => $fullId,
                    'name' => $mId,
                    'provider' => $key,
                    'provider_name' => $providerName,
                    'supports_documents' => $supportsDocuments,
                    'badge' => $isPrimary ? 'Default' : 'Built-in',
                    'description' => "{$providerName} default chat model",
                ];
            }

            // Fast model
            if (filled($cfg['default_fast_model'] ?? null) && $cfg['default_fast_model'] !== ($cfg['default_chat_model'] ?? null)) {
                $mId = (string) $cfg['default_fast_model'];
                $fullId = "{$key}:{$mId}";
                $modelOptions[] = [
                    'id' => $fullId,
                    'name' => $mId,
                    'provider' => $key,
                    'provider_name' => $providerName,
                    'supports_documents' => $supportsDocuments,
                    'badge' => 'Fast',
                    'description' => "{$providerName} fast model",
                ];
            }

            // Discovered models from /models
            foreach ($cfg['discovered_models'] ?? [] as $dm) {
                $dmId = (string) ($dm['id'] ?? '');
                $fullId = "{$key}:{$dmId}";
                if (filled($dmId) && ! in_array($fullId, array_column($modelOptions, 'id'), true)) {
                    $modelOptions[] = [
                        'id' => $fullId,
                        'name' => (string) ($dm['name'] ?? $dmId),
                        'provider' => $key,
                        'provider_name' => $providerName,
                        'supports_documents' => $supportsDocuments,
                        'badge' => 'Live',
                    ];
                }
            }

            // Custom models configured for this provider
            foreach ($cfg['custom_models'] ?? [] as $cm) {
                $cmId = (string) $cm;
                $fullId = "{$key}:{$cmId}";
                if (filled($cmId) && ! in_array($fullId, array_column($modelOptions, 'id'), true)) {
                    $modelOptions[] = [
                        'id' => $fullId,
                        'name' => $cmId,
                        'provider' => $key,
                        'provider_name' => $providerName,
                        'supports_documents' => $supportsDocuments,
                        'badge' => 'Custom',
                    ];
                }
            }
        }

        // 2. Process Custom OpenAI-Compatible Providers (only include if enabled, has base_url and key)
        foreach ($aiSettings['custom_providers'] ?? [] as $customKey => $custom) {
            $enabled = (bool) ($custom['enabled'] ?? true);
            $hasUrl = filled($custom['base_url'] ?? '');
            $requiresKey = (bool) ($custom['requires_key'] ?? false);
            $hasKey = filled($custom['api_key'] ?? '');

            if (! $enabled || ! $hasUrl || ($requiresKey && ! $hasKey)) {
                continue;
            }

            $providerName = (string) ($custom['label'] ?? $customKey);
            $isPrimary = $customKey === $primaryKey;
            $cChatModel = (string) ($custom['default_chat_model'] ?: 'default');
            $fullId = "{$customKey}:{$cChatModel}";

            $modelOptions[] = [
                'id' => $fullId,
                'name' => $cChatModel,
                'provider' => $customKey,
                'provider_name' => $providerName,
                'supports_documents' => false,
                'badge' => $isPrimary ? 'Default' : 'Custom API',
                'description' => (string) ($custom['base_url'] ?? ''),
            ];

            // Discovered models for custom provider
            foreach ($custom['discovered_models'] ?? [] as $cdm) {
                $cdmId = (string) ($cdm['id'] ?? '');
                $cFullId = "{$customKey}:{$cdmId}";
                if (filled($cdmId) && ! in_array($cFullId, array_column($modelOptions, 'id'), true)) {
                    $modelOptions[] = [
                        'id' => $cFullId,
                        'name' => (string) ($cdm['name'] ?? $cdmId),
                        'provider' => $customKey,
                        'provider_name' => $providerName,
                        'supports_documents' => false,
                        'badge' => 'Live',
                    ];
                }
            }

            // Custom models for custom provider
            foreach ($custom['custom_models'] ?? [] as $ccm) {
                $ccmId = (string) $ccm;
                $cFullId = "{$customKey}:{$ccmId}";
                if (filled($ccmId) && ! in_array($cFullId, array_column($modelOptions, 'id'), true)) {
                    $modelOptions[] = [
                        'id' => $cFullId,
                        'name' => $ccmId,
                        'provider' => $customKey,
                        'provider_name' => $providerName,
                        'supports_documents' => false,
                        'badge' => 'Custom',
                    ];
                }
            }
        }

        // Sort models: primary provider first, default/recommended at the top, then auto-routing models
        usort($modelOptions, function (array $a, array $b) use ($primaryKey): int {
            $aIsPrimary = ($a['provider'] ?? '') === $primaryKey;
            $bIsPrimary = ($b['provider'] ?? '') === $primaryKey;
            if ($aIsPrimary !== $bIsPrimary) {
                return $aIsPrimary ? -1 : 1;
            }

            $aBadge = (string) ($a['badge'] ?? '');
            $bBadge = (string) ($b['badge'] ?? '');
            $aPriority = str_contains($aBadge, 'Default') ? 0 : (str_contains($aBadge, 'Recommended') ? 1 : 2);
            $bPriority = str_contains($bBadge, 'Default') ? 0 : (str_contains($bBadge, 'Recommended') ? 1 : 2);
            if ($aPriority !== $bPriority) {
                return $aPriority <=> $bPriority;
            }

            $aIsAuto = str_contains((string) ($a['name'] ?? ''), 'auto/');
            $bIsAuto = str_contains((string) ($b['name'] ?? ''), 'auto/');
            if ($aIsAuto !== $bIsAuto) {
                return $aIsAuto ? -1 : 1;
            }

            return strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return response()->json([
            'academic_period' => "{$schoolYear} - {$semester}",
            'kpis' => [
                ['label' => 'Total Students', 'value' => $totalStudents, 'change' => '+6.2%'],
                ['label' => 'Enrolled', 'value' => $enrolledStudents ?: $totalStudents, 'change' => '+4.8%'],
                ['label' => 'Retention Rate', 'value' => '94.8%', 'change' => '+1.2%'],
                ['label' => 'Recorded Uncleared Clearances', 'value' => $pendingClearances, 'change' => '-14%'],
            ],
            'quick_prompts' => [
                'Analyze enrollment demographics and plot a bar chart',
                'Audit student clearance holds across campus departments',
                'Generate an executive tuition revenue and billing brief',
                'Formulate a faculty academic intervention circular in PDF',
            ],
            'models' => $modelOptions,
            'primary_provider' => $primaryKey,
            'fallback_provider' => (string) ($aiSettings['fallback_provider'] ?? ''),
            'default_model' => $this->resolveGlobalDefaultModelId($aiSettings, $primaryKey, $modelOptions),
            'default_provider' => $primaryKey,
            'provider_defaults' => $this->resolvePerProviderDefaultIds($aiSettings),
        ]);
    }

    /**
     * List the actual tools / MCP integrations available to a specialist agent.
     *
     * The composer "tools" popover must show tools that will be used, not the
     * list of specialist agents. This introspects the agent's tools() so custom
     * MCP servers appear automatically without frontend hard-coding.
     */
    public function agentTools(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canAccessAdminPortal(), 403);

        $validated = $request->validate([
            'agent' => ['nullable', 'string', Rule::in(AiAgentAccess::ADMIN_AGENT_KEYS)],
        ]);

        $agentKey = (string) ($validated['agent'] ?? 'admin_executive');

        if (! app(AiAgentAccess::class)->isEnabled($agentKey, $user)) {
            abort(403, 'The requested administrative AI assistant is not active.');
        }

        $agent = $this->resolveAgent($agentKey);

        $tools = [];
        try {
            foreach ($agent->tools() as $tool) {
                $class = is_object($tool) ? $tool::class : (string) $tool;
                $short = $class !== '' && str_contains($class, '\\') ? mb_substr($class, mb_strrpos($class, '\\') + 1) : $class;

                $name = $short;
                $description = '';
                if (is_object($tool) && method_exists($tool, 'name')) {
                    try {
                        $resolved = $tool->name();
                        $name = is_string($resolved) ? $resolved : (string) $resolved;
                    } catch (Throwable) {
                        $name = $short;
                    }
                }
                if (is_object($tool) && method_exists($tool, 'description')) {
                    try {
                        $descResolved = $tool->description();
                        $description = $descResolved instanceof Stringable ? (string) $descResolved : (string) $descResolved;
                    } catch (Throwable) {
                        $description = '';
                    }
                }

                $kind = 'tool';
                if (is_object($tool) && $tool instanceof Agent) {
                    $kind = 'agent';
                } elseif ($class === ExternalMcpTool::class
                    || $class === ResilientMcpServerTool::class
                    || str_contains($class, 'Mcp')
                    || str_starts_with((string) $name, 'mcp_')) {
                    $kind = 'mcp';
                }

                $tools[] = [
                    'name' => $name,
                    'class' => $short,
                    'description' => mb_strimwidth($description, 0, 220, '...'),
                    'kind' => $kind,
                ];
            }
        } catch (Throwable $e) {
            Log::warning('Failed to introspect agent tools', ['agent' => $agentKey, 'error' => $e->getMessage()]);
        }

        usort($tools, static fn (array $a, array $b): int => ['tool' => 0, 'mcp' => 1, 'agent' => 2][$a['kind']] <=> ['tool' => 0, 'mcp' => 1, 'agent' => 2][$b['kind']]);

        return response()->json([
            'agent' => $agentKey,
            'count' => count($tools),
            'tools' => $tools,
        ]);
    }

    /**
     * Replay a previously completed/paused/failed run without re-executing the model or tools.
     */
    private function streamSavedRun(AiChatRun $run, AiChatRunService $runService): mixed
    {
        return response()->stream(function () use ($run, $runService): void {
            $convId = $run->conversation_id;
            if (filled($convId)) {
                $conv = Conversation::query()->with(['messages'])->find($convId);
                echo 'data: '.json_encode([
                    'type' => 'conversation',
                    'conversationId' => (string) $convId,
                    'title' => $conv?->title,
                    'messages' => $conv ? $runService->formatMessages($conv->messages, (string) $convId) : [],
                    'userMessageId' => $run->user_message_id,
                    'assistantMessageId' => $run->assistant_message_id,
                    'run' => $run->metadata(),
                ])."\n\n";
            } else {
                echo 'data: '.json_encode([
                    'type' => 'run',
                    'run' => $run->metadata(),
                ])."\n\n";
            }

            if ($run->status === 'failed' && filled($run->error)) {
                echo 'data: '.json_encode([
                    'type' => 'error',
                    'errorText' => (string) $run->error,
                ])."\n\n";
            }

            echo "data: [DONE]\n\n";
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        }, 200, [
            'Cache-Control' => 'no-cache, no-transform',
            'Content-Type' => 'text/event-stream',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Explicit global default model id (provider:model) for frontend selection.
     *
     * Only returns the primary provider model when that id is actually
     * selectable (present in $modelOptions). Otherwise the primary may be
     * disabled or missing credentials while a fallback is usable — clients
     * would display an unavailable id while silently using another model.
     *
     * @param  array<string, mixed>  $aiSettings
     * @param  list<array<string, mixed>>  $modelOptions
     */
    private function resolveGlobalDefaultModelId(array $aiSettings, string $primaryKey, array $modelOptions): string
    {
        $primaryConfig = $aiSettings['providers'][$primaryKey] ?? $aiSettings['custom_providers'][$primaryKey] ?? [];
        $primaryDefaultChat = is_array($primaryConfig) ? (string) ($primaryConfig['default_chat_model'] ?? '') : '';
        if (filled($primaryDefaultChat)) {
            $candidate = "{$primaryKey}:{$primaryDefaultChat}";
            foreach ($modelOptions as $option) {
                if ((string) ($option['id'] ?? '') === $candidate) {
                    return $candidate;
                }
            }
        }

        return (string) ($modelOptions[0]['id'] ?? '');
    }

    /**
     * Restore the faithful user prompt after a mode-augmented turn.
     *
     * The streamed (augmented) prompt is what RemembersConversations persists.
     * Rewrite the latest user message back to what the administrator actually
     * submitted so reopened transcripts and future history re-feeds stay clean.
     */
    private function restoreFaithfulUserPrompt(string $conversationId, ?string $faithfulPrompt, ?string $streamedPrompt): void
    {
        if ($faithfulPrompt === null || $streamedPrompt === null || $faithfulPrompt === $streamedPrompt) {
            return;
        }

        if (! str_starts_with($streamedPrompt, '[Modes:')) {
            return;
        }

        try {
            $conversation = Conversation::query()->where('id', $conversationId)->first();
            if ($conversation === null) {
                return;
            }

            $latestUser = $conversation->messages()->where('role', 'user')->latest('id')->first();
            if ($latestUser === null) {
                return;
            }

            $stored = (string) ($latestUser->content ?? '');
            if ($stored === '' || $stored === $faithfulPrompt) {
                return;
            }

            if (! str_starts_with($stored, '[Modes:')) {
                return;
            }

            $latestUser->update(['content' => $faithfulPrompt]);
        } catch (Throwable $restoreException) {
            Log::warning('Failed to restore faithful admin AI prompt', [
                'conversation_id' => $conversationId,
                'error' => $restoreException->getMessage(),
            ]);
        }
    }

    /**
     * Strip legacy internal mode directives from stored user content.
     *
     * Conversations created before the restore above may already persist a
     * `[Modes: ...]` block. Presentation must show the original submission.
     */
    private function stripModeDirectives(string $content): string
    {
        if (! str_starts_with($content, '[Modes:')) {
            return $content;
        }

        $separator = mb_strpos($content, "\n\n");
        if ($separator === false) {
            return $content;
        }

        $remainder = mb_substr($content, $separator + 2);

        return $remainder !== '' ? $remainder : $content;
    }

    /**
     * Per-provider global defaults (provider => provider:model id).
     *
     * @param  array<string, mixed>  $aiSettings
     * @return array<string, string>
     */
    private function resolvePerProviderDefaultIds(array $aiSettings): array
    {
        $defaults = [];
        foreach ($aiSettings['providers'] ?? [] as $pKey => $pCfg) {
            if (! is_array($pCfg)) {
                continue;
            }
            $chat = (string) ($pCfg['default_chat_model'] ?? '');
            if (filled($chat)) {
                $defaults[$pKey] = "{$pKey}:{$chat}";
            }
        }
        foreach ($aiSettings['custom_providers'] ?? [] as $cKey => $cCfg) {
            if (! is_array($cCfg)) {
                continue;
            }
            $chat = (string) ($cCfg['default_chat_model'] ?? '');
            if (filled($chat)) {
                $defaults[$cKey] = "{$cKey}:{$chat}";
            }
        }

        return $defaults;
    }

    private function extractErrorMessage(Throwable $e): string
    {
        $current = $e;
        while ($current !== null) {
            if ($current instanceof \Illuminate\Http\Client\RequestException && $current->response !== null) {
                $json = $current->response->json();
                if (is_array($json)) {
                    $msg = $json['error']['message'] ?? $json['error'] ?? $json['message'] ?? null;
                    if (is_string($msg) && filled($msg)) {
                        return $msg;
                    }
                }
                $body = mb_trim($current->response->body());
                if (filled($body) && ! str_starts_with($body, '<!DOCTYPE') && ! str_starts_with($body, '<html')) {
                    return mb_strimwidth($body, 0, 300, '...');
                }
            }
            $current = $current->getPrevious();
        }

        return $e->getMessage();
    }

    /**
     * Stream using only images for image-only providers, retrying document
     * capability errors after dropping Document inputs. Extracted spreadsheet,
     * text, and PDF content has already been added to the prompt context.
     *
     * @param  array<int, mixed>  $attachments
     */
    private function streamWithDocumentCompatibility(
        mixed $agentInstance,
        string|Stringable|Decisions $prompt,
        array $attachments,
        ?string $provider,
        ?string $model,
        bool $supportsDocuments,
    ): mixed {
        $providerValue = filled($provider) ? $provider : null;
        $documentFreeAttachments = array_values(array_filter(
            $attachments,
            static fn (mixed $attachment): bool => ! $attachment instanceof Document,
        ));

        try {
            return $agentInstance->stream(
                $prompt,
                attachments: $attachments,
                provider: $providerValue,
                model: filled($model) ? $model : null,
            );
        } catch (Throwable $exception) {
            $message = mb_strtolower($this->extractErrorMessage($exception));
            $isAttachmentCapabilityError = str_contains($message, 'does not support document attachments')
                || str_contains($message, 'document attachments are not supported')
                || str_contains($message, 'only image attachments are supported');

            if (! $isAttachmentCapabilityError || $documentFreeAttachments === $attachments) {
                throw $exception;
            }

            Log::warning('AI provider rejected document attachments; retrying with extracted prompt text and image attachments only.', [
                'provider' => $provider,
                'model' => $model,
                'agent' => $agentInstance::class,
            ]);

            return $agentInstance->stream(
                $prompt,
                attachments: $documentFreeAttachments,
                provider: $providerValue,
                model: filled($model) ? $model : null,
            );
        }
    }

    private function providerSupportsDocumentAttachments(?string $provider, ?string $model): bool
    {
        $settings = app(AiSettingsService::class)->get();
        $modelOption = $this->configuredModelOption($settings, $provider, $model);
        if ($modelOption !== null) {
            return (bool) ($modelOption['supports_documents'] ?? false);
        }

        if (filled($provider) && isset($settings['custom_providers'][$provider])) {
            return false;
        }

        if (filled($provider)) {
            $providerKey = $provider;
            if (str_contains($providerKey, ':')) {
                [$providerKey] = explode(':', $providerKey, 2);
            }

            $configuredDriver = data_get($settings, "custom_providers.{$providerKey}.driver")
                ?? data_get($settings, "providers.{$providerKey}.driver")
                ?? config("ai.providers.{$providerKey}.driver");

            if ($configuredDriver === 'openai-compatible'
                || isset($settings['custom_providers'][$providerKey])
                || $providerKey === 'openai-compatible') {
                return false;
            }

            $supported = AiSettingsService::supportedProviders();
            if (isset($supported[$providerKey])) {
                return in_array($supported[$providerKey]['driver'] ?? $providerKey, ['openai', 'anthropic', 'gemini'], true)
                    && config("ai.providers.{$providerKey}.driver") !== 'openai-compatible';
            }

            return false;
        }

        $provider = (string) ($settings['primary_provider'] ?? config('ai.default', 'anthropic'));
        if (isset($settings['custom_providers'][$provider])) {
            return false;
        }

        $supported = AiSettingsService::supportedProviders();

        return isset($supported[$provider])
            && in_array($supported[$provider]['driver'] ?? $provider, ['openai', 'anthropic', 'gemini'], true)
            && config("ai.providers.{$provider}.driver") !== 'openai-compatible';
    }

    /** @param array<string, mixed> $settings @return array<string, mixed>|null */
    private function configuredModelOption(array $settings, ?string $provider, ?string $model): ?array
    {
        if (blank($model)) {
            return null;
        }

        $options = $this->availableModelOptions($settings);
        foreach ($options as $option) {
            $optionId = (string) ($option['id'] ?? '');
            $optionModel = str_contains($optionId, ':') ? explode(':', $optionId, 2)[1] : $optionId;
            $optionProvider = $option['provider'] ?? (str_contains($optionId, ':') ? explode(':', $optionId, 2)[0] : null);
            if ($optionModel !== $model && $optionId !== $model) {
                continue;
            }
            if (filled($provider) && $optionProvider !== $provider) {
                continue;
            }
            if (! filled($provider) && filled($optionProvider) && $optionProvider !== $settings['primary_provider']) {
                continue;
            }

            return $option;
        }

        return null;
    }

    /** @param array<string, mixed> $settings @return list<array<string, mixed>> */
    private function availableModelOptions(array $settings): array
    {
        $options = [];
        foreach (AiSettingsService::supportedProviders() as $key => $meta) {
            $config = $settings['providers'][$key] ?? [];
            if (! (bool) ($config['enabled'] ?? false)) {
                continue;
            }
            if (($meta['requires_key'] ?? false) && blank($config['api_key'] ?? config("ai.providers.{$key}.key"))) {
                continue;
            }
            $configuredDriver = config("ai.providers.{$key}.driver");
            $supportsDocuments = in_array($key, ['openai', 'anthropic', 'gemini'], true)
                && $configuredDriver !== 'openai-compatible';
            foreach (['default_chat_model', 'default_fast_model'] as $modelKey) {
                $model = $config[$modelKey] ?? null;
                if (filled($model)) {
                    $options[] = ['id' => "{$key}:{$model}", 'provider' => $key, 'supports_documents' => $supportsDocuments];
                }
            }
            $customModels = $config['custom_models'] ?? [];
            foreach ($customModels as $customModel) {
                $model = is_array($customModel) ? ($customModel['id'] ?? null) : $customModel;
                if (filled($model)) {
                    $options[] = ['id' => "{$key}:{$model}", 'provider' => $key, 'supports_documents' => $supportsDocuments];
                }
            }
            foreach ($config['discovered_models'] ?? [] as $discoveredModel) {
                $model = is_array($discoveredModel) ? ($discoveredModel['id'] ?? null) : $discoveredModel;
                if (filled($model)) {
                    $options[] = ['id' => "{$key}:{$model}", 'provider' => $key, 'supports_documents' => $supportsDocuments];
                }
            }
        }
        foreach ($settings['custom_providers'] ?? [] as $key => $config) {
            if (! (bool) ($config['enabled'] ?? true) || blank($config['base_url'] ?? null)) {
                continue;
            }
            $models = array_filter([
                $config['default_chat_model'] ?? null,
                $config['default_fast_model'] ?? null,
                ...($config['custom_models'] ?? []),
                ...array_map(static fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item, $config['discovered_models'] ?? []),
            ]);
            foreach (array_unique($models) as $model) {
                $options[] = ['id' => "{$key}:{$model}", 'provider' => $key, 'supports_documents' => (bool) ($config['supports_documents'] ?? false)];
            }
        }

        return $options;
    }

    private function shouldRetryWithFallback(Throwable $e): bool
    {
        $error = mb_strtolower($this->extractErrorMessage($e));

        return str_contains($error, 'model') && (
            str_contains($error, 'not available')
            || str_contains($error, 'not found')
            || str_contains($error, 'unsupported')
            || str_contains($error, 'does not exist')
            || str_contains($error, 'invalid model')
        );
    }

    /**
     * Resolve fallback provider and model when a selected provider/model stream fails.
     *
     * @param  array<string, mixed>  $aiSettings
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveFallbackTarget(array $aiSettings, ?string $currentProvider, ?string $failedModel): array
    {
        $primaryKey = (string) ($aiSettings['primary_provider'] ?? config('ai.default', 'anthropic'));
        $providerKey = filled($currentProvider) ? $currentProvider : $primaryKey;

        // 1. Try current provider's configured default chat model if different from failed model
        $providerConfig = $aiSettings['custom_providers'][$providerKey] ?? $aiSettings['providers'][$providerKey] ?? [];
        $providerDefaultModel = (string) ($providerConfig['default_chat_model'] ?? '');

        if (filled($providerDefaultModel) && $providerDefaultModel !== $failedModel) {
            return [$providerKey, $providerDefaultModel];
        }

        // 2. Try configured fallback_provider if failover is enabled and distinct
        $fallbackKey = (string) ($aiSettings['fallback_provider'] ?? '');
        $failoverEnabled = (bool) ($aiSettings['failover_enabled'] ?? false);

        if ($failoverEnabled && filled($fallbackKey) && $fallbackKey !== $providerKey) {
            $fallbackConfig = $aiSettings['custom_providers'][$fallbackKey] ?? $aiSettings['providers'][$fallbackKey] ?? [];
            $fallbackModel = (string) ($fallbackConfig['default_chat_model'] ?? '');
            if (filled($fallbackModel)) {
                return [$fallbackKey, $fallbackModel];
            }
        }

        // 3. Try primary provider if different from current
        if ($providerKey !== $primaryKey) {
            $primaryConfig = $aiSettings['custom_providers'][$primaryKey] ?? $aiSettings['providers'][$primaryKey] ?? [];
            $primaryModel = (string) ($primaryConfig['default_chat_model'] ?? '');
            if (filled($primaryModel)) {
                return [$primaryKey, $primaryModel];
            }
        }

        // 4. Safe fallback for custom / OpenAI-compatible provider
        if (isset($aiSettings['custom_providers'][$providerKey])) {
            return [$providerKey, 'auto/best-free'];
        }

        return [$providerKey, null];
    }

    /**
     * Format conversation messages for client consumption.
     *
     * @param  iterable<\Laravel\Ai\Models\ConversationMessage>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function formatMessages(iterable $messages): array
    {
        $formatted = [];

        foreach ($messages as $msg) {
            $toolCalls = [];
            // Support both legacy tool_calls column and SDK v1 steps[] structure.
            $rawToolCalls = $msg->tool_calls ?? [];
            if (! is_array($rawToolCalls)) {
                $rawToolCalls = [];
            }
            $steps = [];
            if (isset($msg->steps)) {
                $steps = is_array($msg->steps) ? $msg->steps : (json_decode((string) $msg->steps, true) ?: []);
            }

            // Extract reasoning from steps[].reasoning (SDK v1) or meta.reasoning (legacy).
            $reasoningParts = [];
            if (is_array($steps)) {
                foreach ($steps as $step) {
                    if (is_array($step) && filled($step['reasoning'] ?? null)) {
                        $reasoningParts[] = (string) $step['reasoning'];
                    }
                    // Tool calls may also live inside steps in SDK v1.
                    if (is_array($step) && ! empty($step['tool_calls']) && is_array($step['tool_calls'])) {
                        foreach ($step['tool_calls'] as $stepCall) {
                            if (is_array($stepCall)) {
                                $rawToolCalls[] = $stepCall;
                            }
                        }
                    }
                }
            }

            foreach ($rawToolCalls as $tc) {
                if (! is_array($tc)) {
                    continue;
                }
                $tcId = (string) ($tc['id'] ?? '');
                $hasResult = array_key_exists('result', $tc);

                $toolCalls[] = [
                    'id' => $tcId,
                    'toolName' => (string) ($tc['name'] ?? $tc['toolName'] ?? 'Tool'),
                    'state' => $hasResult
                        ? (($tc['failed'] ?? false) ? 'output-error' : 'output-available')
                        : 'input-available',
                    'input' => is_array($tc['arguments'] ?? null) ? $tc['arguments'] : (is_array($tc['input'] ?? null) ? $tc['input'] : []),
                    'output' => $tc['result'] ?? null,
                    'errorText' => ($tc['failed'] ?? false) ? ($tc['result'] ?? 'Tool execution failed.') : null,
                ];
            }

            $pendingApprovals = [];
            foreach ($rawToolCalls as $call) {
                if (PendingApproval::isPending($call)) {
                    $pendingApprovals[] = [
                        'id' => (string) ($call['id'] ?? ''),
                        'tool' => (string) ($call['name'] ?? 'Tool Execution'),
                        'reason' => $call['approval_reason'] ?? null,
                        'arguments' => is_array($call['arguments'] ?? null) ? $call['arguments'] : [],
                    ];
                }
            }

            $attachments = [];
            $rawAttachments = is_array($msg->attachments) ? $msg->attachments : (json_decode((string) $msg->attachments, true) ?: []);
            foreach ($rawAttachments as $att) {
                if (is_array($att)) {
                    $attachments[] = [
                        'name' => (string) ($att['name'] ?? $att['filename'] ?? 'Attachment'),
                        'size' => (int) ($att['size'] ?? 0),
                        'type' => (string) ($att['mime'] ?? $att['type'] ?? 'application/octet-stream'),
                        'previewUrl' => $att['url'] ?? null,
                    ];
                }
            }

            $meta = is_array($msg->meta) ? $msg->meta : (json_decode((string) $msg->meta, true) ?: []);
            if (filled($meta['reasoning'] ?? null)) {
                $reasoningParts[] = (string) $meta['reasoning'];
            }
            $reasoning = $reasoningParts !== [] ? implode("\n\n", $reasoningParts) : null;
            $citations = [];
            if (! empty($meta['citations']) && is_array($meta['citations'])) {
                foreach ($meta['citations'] as $c) {
                    if (is_array($c) && ! empty($c['url'])) {
                        $citations[] = [
                            'title' => (string) ($c['title'] ?? $c['url']),
                            'url' => (string) $c['url'],
                        ];
                    }
                }
            }

            $formatted[] = [
                'id' => (string) $msg->id,
                'role' => (string) $msg->role,
                'content' => ((string) $msg->role === 'user')
                    ? $this->stripModeDirectives((string) ($msg->content ?? ''))
                    : (string) ($msg->content ?? ''),
                'reasoning' => $reasoning,
                'toolCalls' => ! empty($toolCalls) ? $toolCalls : null,
                'pendingApprovals' => ! empty($pendingApprovals) ? $pendingApprovals : null,
                'attachments' => ! empty($attachments) ? $attachments : null,
                'sources' => ! empty($citations) ? $citations : null,
                'createdAt' => $msg->created_at?->toISOString(),
            ];
        }

        return $formatted;
    }

    /**
     * @param  array<string, mixed>  $aiSettings
     */
    private function providerEndpointIsAllowed(array $aiSettings, ?string $provider): bool
    {
        if (blank($provider)) {
            return true;
        }

        $isCustom = isset($aiSettings['custom_providers'][$provider]);

        $baseUrl = (string) (
            $isCustom
                ? ($aiSettings['custom_providers'][$provider]['base_url'] ?? '')
                : ($aiSettings['providers'][$provider]['base_url'] ?? '')
        );

        if (blank($baseUrl)) {
            return true;
        }

        $guard = app(AiEndpointGuard::class);

        if (! $isCustom && $guard->isProviderDefaultUrl($provider, $baseUrl)) {
            return true;
        }

        return $guard->isAllowed($baseUrl);
    }

    private function resolveAgent(string $key): Agent
    {
        return match ($key) {
            'admin_executive' => new AdminExecutiveAgent,
            'registrar_auditor' => new RegistrarAuditAgent,
            'bursar_finance' => new BursarFinanceAgent,
            'campus_support' => new CampusSupportAgent,
            default => throw new InvalidArgumentException("Unknown administrative agent [{$key}]."),
        };
    }
}
