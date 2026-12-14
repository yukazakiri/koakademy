<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\McpServer;
use App\Models\User;
use App\Services\Ai\AiEndpointGuard;
use App\Services\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creating or updating an external MCP server.
 *
 * The tool and agent allowlists are validated as closed vocabularies rather
 * than free strings, so a typo cannot silently create a server that exposes
 * nothing and looks configured.
 */
final class UpsertMcpServerRequest extends FormRequest
{
    /**
     * Shell and script interpreters that must never be invoked via local MCP transport.
     *
     * @var list<string>
     */
    public const array DISALLOWED_LOCAL_INTERPRETERS = [
        'sh',
        'bash',
        'zsh',
        'dash',
        'fish',
        'cmd',
        'cmd.exe',
        'powershell',
        'powershell.exe',
        'pwsh',
        'pwsh.exe',
        'php',
        'php.exe',
        'python',
        'python3',
        'node',
        'ruby',
        'perl',
    ];

    public static function isCommandAllowed(string $command): bool
    {
        $trimmed = mb_trim($command);
        if ($trimmed === '') {
            return false;
        }

        $baseName = mb_strtolower(basename(str_replace('\\', '/', $trimmed)));
        if (in_array($baseName, self::DISALLOWED_LOCAL_INTERPRETERS, true)) {
            return false;
        }

        /** @var array<int, string> $allowlist */
        $allowlist = array_values(array_filter(
            (array) config('ai.mcp.allowed_local_commands', []),
            static fn (mixed $item): bool => is_string($item) && mb_trim($item) !== '',
        ));

        return in_array($trimmed, $allowlist, true);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('updateAi', GeneralSetting::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $serverId = $this->existingServer()?->id;

        return [
            'name' => [
                'required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/',
                Rule::unique('mcp_servers', 'name')
                    ->where('school_id', $this->currentSchoolId())
                    ->ignore($serverId),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'transport' => ['required', Rule::in([McpServer::TRANSPORT_WEB, McpServer::TRANSPORT_LOCAL])],
            'url' => ['nullable', 'url', 'max:500', 'required_if:transport,web'],
            'command' => ['nullable', 'string', 'max:500', 'required_if:transport,local'],
            'command_arguments' => ['nullable', 'array', 'max:20'],
            'command_arguments.*' => ['string', 'max:200'],
            'auth_type' => ['required', Rule::in([
                McpServer::AUTH_NONE,
                McpServer::AUTH_BEARER,
            ])],
            // Required when creating a bearer-authenticated server, switching a server
            // without a stored token to bearer auth, or changing the endpoint URL/transport
            // (prevents exfiltrating a write-only stored token by pointing URL elsewhere).
            'token' => [
                'nullable', 'string', 'max:4096',
                Rule::requiredIf(
                    $this->input('auth_type') === McpServer::AUTH_BEARER
                    && ($this->isCreating()
                        || $this->existingServer()?->bearerToken() === null
                        || $this->endpointChanged()),
                ),
            ],
            'enabled_tools' => ['nullable', 'array', 'max:200'],
            'enabled_tools.*' => ['string', 'max:120'],
            'read_only_tools' => ['nullable', 'array', 'max:200'],
            'read_only_tools.*' => ['string', 'max:120'],
            'allowed_agents' => ['nullable', 'array', 'max:10'],
            'allowed_agents.*' => [Rule::in($this->agentKeys())],
            'is_active' => ['nullable', 'boolean'],
            'timeout_seconds' => ['nullable', 'integer', 'between:1,120'],
            'cache_ttl_seconds' => ['nullable', 'integer', 'between:0,3600'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->isCreating() && $this->currentSchoolId() === null) {
                    $validator->errors()->add(
                        'school_id',
                        'Select an active school before configuring an external MCP server.',
                    );
                }

                if ($this->input('transport') === McpServer::TRANSPORT_LOCAL) {
                    if ($this->input('auth_type') === McpServer::AUTH_BEARER) {
                        $validator->errors()->add(
                            'auth_type',
                            'Bearer authentication requires the web transport. Configure local MCP servers without HTTP bearer authentication.',
                        );
                    }

                    $this->validateLocalTransportSecurity($validator);
                }

                if ($this->input('transport') === McpServer::TRANSPORT_WEB && is_string($this->input('url')) && filled($this->input('url'))) {
                    $guard = app(AiEndpointGuard::class);
                    $reason = $guard->unsafeReason($guard->normalize($this->input('url')), resolveDns: false);

                    if ($reason !== null) {
                        $validator->errors()->add('url', $guard->rejectionMessage($reason));
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'Use lowercase letters, numbers, hyphens, and underscores only, so the name can be used as an MCP client key.',
            'enabled_tools.max' => 'Select at most 200 tools. Select none to keep the server disconnected from the AI assistants.',
        ];
    }

    private function validateLocalTransportSecurity(Validator $validator): void
    {
        if (! (bool) config('ai.mcp.allow_local_transport', false)) {
            $validator->errors()->add(
                'transport',
                'Local command-based MCP servers are disabled for security. Use the web transport or explicitly enable AI_MCP_ALLOW_LOCAL_TRANSPORT.',
            );

            return;
        }

        $user = $this->user();
        $isPlatformSuperAdmin = $user instanceof User
            && ($user->hasAnyRole([UserRole::SuperAdmin->value, UserRole::Developer->value])
                || in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true));

        if (! $isPlatformSuperAdmin) {
            $validator->errors()->add(
                'transport',
                'Only platform super administrators may configure local MCP servers.',
            );

            return;
        }

        $command = $this->input('command');
        if (is_string($command) && filled($command) && ! self::isCommandAllowed($command)) {
            $validator->errors()->add(
                'command',
                'The specified local MCP command is not on the operator allowlist (AI_MCP_ALLOWED_LOCAL_COMMANDS).',
            );
        }
    }

    private function endpointChanged(): bool
    {
        $existing = $this->existingServer();
        if (! $existing instanceof McpServer) {
            return false;
        }

        if ((string) $this->input('transport') !== (string) $existing->transport) {
            return true;
        }

        if ($this->input('transport') !== McpServer::TRANSPORT_WEB) {
            return false;
        }

        $guard = app(AiEndpointGuard::class);
        $incomingUrl = is_string($this->input('url')) ? $guard->normalize($this->input('url')) : '';
        $existingUrl = is_string($existing->url) ? $guard->normalize($existing->url) : '';

        return $incomingUrl !== $existingUrl;
    }

    private function existingServer(): ?McpServer
    {
        $route = $this->route('mcpServer');

        return $route instanceof McpServer ? $route : null;
    }

    private function isCreating(): bool
    {
        return $this->existingServer() === null;
    }

    /**
     * @return list<string>
     */
    private function agentKeys(): array
    {
        return ['admin_executive', 'registrar_auditor', 'bursar_finance', 'campus_support'];
    }

    private function currentSchoolId(): ?int
    {
        return app(TenantContext::class)->getCurrentSchoolId();
    }
}
