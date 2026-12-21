<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Settings\SiteSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Jenssegers\Agent\Agent;

final class PasskeyReauthenticationCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public string $deviceSummary;

    public function __construct(
        public readonly string $code,
        public readonly int $codeExpiryMinutes = 5,
        public readonly ?string $ipAddress = null,
        ?string $userAgent = null,
    ) {
        $agent = new Agent;
        $agent->setUserAgent((string) $userAgent);
        $browser = $agent->browser() ?: 'Unknown browser';
        $platform = $agent->platform() ?: 'Unknown OS';
        $this->deviceSummary = "{$browser} on {$platform}";
    }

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

        $mail = (new MailMessage)
            ->subject("{$appName} — Passkey verification code")
            ->greeting('Confirm Passkey Setup')
            ->line('Use this one-time verification code to confirm adding a new passkey to your account:')
            ->line("**{$this->code}**")
            ->line("This code expires in {$this->codeExpiryMinutes} minutes and can only be used once.")
            ->line("Device: {$this->deviceSummary}");

        if (filled($this->ipAddress)) {
            $mail->line("IP Address: {$this->ipAddress}");
        }

        return $mail
            ->line('If you did not request to add a passkey, do not share this code. Sign out of other devices immediately and contact your institution administrator.');
    }
}
