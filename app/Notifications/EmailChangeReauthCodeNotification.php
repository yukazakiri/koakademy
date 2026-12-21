<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Settings\SiteSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class EmailChangeReauthCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $expiresInMinutes = 10,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appName = app(SiteSettings::class)->getAppName();

        return (new MailMessage)
            ->subject("{$appName} — Email change verification code")
            ->greeting('Confirm your identity')
            ->line('Use the one-time verification code below to authorize an email address change request on your account.')
            ->line("Verification code: {$this->code}")
            ->line("This code expires in {$this->expiresInMinutes} minutes and can only be used once.")
            ->line('If you did not request to change your email address, you can ignore this email and review your account security.');
    }
}
