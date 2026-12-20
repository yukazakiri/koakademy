<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Enums\UserRole;
use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\McpAuditLog;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spatie\Activitylog\Models\Activity;

#[Description('Query school-scoped Spatie activity logs and MCP request audit logs for security governance and operational forensics. Restricted to SuperAdmin, Admin, or accounts with View:ActivityLog / view_audit_logs.')]
#[IsReadOnly]
final class QueryAuditLogsTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        $user = $this->currentRegistrationUser();
        if (! $user instanceof User) {
            return true;
        }

        if ($user->suspended_at !== null || ! $user->isMcpAdmin()) {
            return false;
        }

        return $this->isPlatformSuperAdmin($user)
            || $user->role === UserRole::Admin
            || $user->can('View:ActivityLog')
            || $user->can('view_audit_logs');
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        if (! $this->isPlatformSuperAdmin($user) && $user->role !== UserRole::Admin) {
            $this->requireAnyPermission(
                $user,
                ['View:ActivityLog', 'view_audit_logs'],
                'You are not permitted to query security and activity audit logs.'
            );
        }

        $school = $this->school();

        $validated = $request->validate([
            'source' => ['nullable', 'string', 'in:mcp,activity,both'],
            'tool_name' => ['nullable', 'string', 'max:120'],
            'module' => ['nullable', 'string', 'max:100'],
            'outcome' => ['nullable', 'string', 'in:ok,success,error,denied'],
            'actor_user_id' => ['nullable', 'integer', 'min:1'],
            'log_name' => ['nullable', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $source = (string) ($validated['source'] ?? 'both');
        $limit = (int) ($validated['limit'] ?? 25);
        $schoolUserIds = User::query()->where('school_id', $school->id)->select('id');

        $mcpLogs = [];
        if (in_array($source, ['mcp', 'both'], true) && Schema::hasTable('mcp_audit_logs')) {
            $mcpQuery = McpAuditLog::query()
                ->where(function ($q) use ($school, $schoolUserIds): void {
                    $q->where('school_id', $school->id)
                        ->orWhere(function ($fallback) use ($schoolUserIds): void {
                            $fallback->whereNull('school_id')->whereIn('user_id', $schoolUserIds);
                        });
                })
                ->with('user:id,name,email');

            if (filled($validated['tool_name'] ?? null)) {
                $mcpQuery->where('tool_name', (string) $validated['tool_name']);
            }
            if (filled($validated['module'] ?? null) && Schema::hasColumn('mcp_audit_logs', 'module_name')) {
                $mcpQuery->where('module_name', (string) $validated['module']);
            }
            if (filled($validated['outcome'] ?? null)) {
                $statusFilter = $validated['outcome'] === 'success' ? 'ok' : (string) $validated['outcome'];
                $mcpQuery->where('status', $statusFilter);
            }
            if (isset($validated['actor_user_id'])) {
                $mcpQuery->where('user_id', (int) $validated['actor_user_id']);
            }

            $mcpLogs = $mcpQuery->latest('id')->limit($limit)->get()
                ->map(fn (McpAuditLog $log): array => [
                    'id' => $log->id,
                    'user_id' => $log->user_id,
                    'actor' => $log->user?->name,
                    'user_role' => $log->user_role,
                    'auth_guard' => $log->auth_guard,
                    'token_or_client_id' => $log->token_or_client_id,
                    'rpc_method' => $log->rpc_method,
                    'tool_name' => $log->tool_name,
                    'module_name' => $log->module_name,
                    'status' => $log->status,
                    'http_status' => $log->http_status,
                    'duration_ms' => $log->duration_ms,
                    'arguments_redacted' => $log->arguments_redacted,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $activityLogs = [];
        if (in_array($source, ['activity', 'both'], true) && Schema::hasTable('activity_log')) {
            $actQuery = Activity::query()
                ->where(function ($q) use ($schoolUserIds): void {
                    $q->where('causer_type', User::class)->whereIn('causer_id', $schoolUserIds);
                });

            if (filled($validated['log_name'] ?? null)) {
                $actQuery->where('log_name', (string) $validated['log_name']);
            }
            if (isset($validated['actor_user_id'])) {
                $actQuery->where('causer_id', (int) $validated['actor_user_id']);
            }

            $activityLogs = $actQuery->latest('id')->limit($limit)->get()
                ->map(static fn (Activity $a): array => [
                    'id' => $a->id,
                    'log_name' => $a->log_name,
                    'event' => $a->event,
                    'description' => $a->description,
                    'causer_id' => $a->causer_id,
                    'subject_type' => $a->subject_type,
                    'subject_id' => $a->subject_id,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        return Response::structured([
            'school_id' => $school->id,
            'source' => $source,
            'mcp_audit_logs_count' => count($mcpLogs),
            'mcp_audit_logs' => $mcpLogs,
            'activity_logs_count' => count($activityLogs),
            'activity_logs' => $activityLogs,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->enum(['mcp', 'activity', 'both'])->description('Which audit trail to query. Defaults to both.'),
            'tool_name' => $schema->string()->max(120)->description('Filter MCP audit logs by tool name.'),
            'module' => $schema->string()->max(100)->description('Filter MCP audit logs by owning extension module name.'),
            'outcome' => $schema->string()->enum(['ok', 'success', 'error', 'denied'])->description('Filter MCP audit logs by status (ok/success, error, or denied).'),
            'actor_user_id' => $schema->integer()->min(1)->description('Filter by acting user ID within the active school.'),
            'log_name' => $schema->string()->max(80)->description('Filter Spatie activity logs by log_name.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max rows per source. Defaults to 25.'),
        ];
    }
}
