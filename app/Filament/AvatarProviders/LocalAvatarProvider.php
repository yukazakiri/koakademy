<?php

declare(strict_types=1);

namespace App\Filament\AvatarProviders;

use App\Support\LocalAvatar;
use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Filament\Models\Contracts\HasName;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

use function data_get;
use function is_string;

final class LocalAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $email = data_get($record, 'email');
        $gravatarUrl = LocalAvatar::gravatarUrl(is_string($email) ? $email : null);

        if ($gravatarUrl !== null) {
            return $gravatarUrl;
        }

        $name = ($record instanceof HasName || Filament::getTenantModel() === $record::class)
            ? Filament::getNameForDefaultAvatar($record)
            : data_get($record, 'name');

        return LocalAvatar::dataUri(is_string($name) ? $name : null);
    }
}
