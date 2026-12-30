<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class McpAuditLog extends Model
{
    use BelongsToSchool;

    public $timestamps = false;

    protected $table = 'mcp_audit_logs';

    protected $fillable = [
        'school_id',
        'user_id',
        'user_role',
        'auth_guard',
        'token_or_client_id',
        'rpc_method',
        'tool_name',
        'module_name',
        'arguments_redacted',
        'status',
        'http_status',
        'duration_ms',
        'ip_address',
        'request_id',
        'created_at',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_id');
    }

    protected function casts(): array
    {
        return [
            'arguments_redacted' => 'array',
            'http_status' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
