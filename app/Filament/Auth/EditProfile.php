<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use Override;
use SensitiveParameter;

/**
 * Prevent direct unverified email overwrites through Filament's default
 * profile page. Account email changes must go through Account Settings
 * where strong reauthentication and new-address verification are enforced.
 */
final class EditProfile extends BaseEditProfile
{
    #[Override]
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label(__('filament-panels::auth/pages/edit-profile.form.email.label'))
            ->email()
            ->disabled()
            ->dehydrated(false)
            ->helperText('To change your email address, use Account Settings so reauthentication and email verification can be completed.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[Override]
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        unset($data['email'], $data['email_verified_at']);

        return parent::handleRecordUpdate($record, $data);
    }
}
