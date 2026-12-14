<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\User;
use App\Services\GeneralSettingsService;

final class McpOAuth
{
    public const string READ = 'mcp:use';

    public const string WRITE = 'mcp:write';

    public const string STUDENT_ACTION = 'mcp:student-action';

    public static function userMayWrite(User $user): bool
    {
        return $user->suspended_at === null
            && ! $user->isStudentRole()
            && ($user->isFaculty() || $user->isMcpAdmin());
    }

    public static function writeGrantable(User $user): bool
    {
        return self::userMayWrite($user)
            && app(GeneralSettingsService::class)->isMcpWriteEnabled()
            && config('api.enabled', true);
    }

    public static function studentActionGrantable(User $user): bool
    {
        return $user->suspended_at === null
            && $user->isStudentRole()
            && app(GeneralSettingsService::class)->isMcpStudentSelfServiceEnabled()
            && config('api.enabled', true);
    }
}
