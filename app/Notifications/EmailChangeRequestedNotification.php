<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Settings\SiteSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Jenssegers\Agent\Agent;

final class EmailChangeRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public string $occurredAt;

    public string $deviceSummary;

    public function __construct(
        public readonly string $currentEmail,
        public readonly string $newEmail,
        public readonly string $cancelUrl,
        public readonly int $expiresInMinutes = 60,
        public readonly ?string $ipAddress = null,
        ?string $userAgent = null,
    ) {
        $this->occurredAt = now()->timezone((string) config('app.timezone'))->format('M j, Y g:i A T');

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
            ->subject("{$appName} Security Alert: Email Change Requested")
            ->greeting('Security Notice')
            ->line("A request was made to change your account email address from {$this->currentEmail} to {$this->newEmail}.")
            ->line('Your email address has NOT been changed yet. Sign-in links, password recovery, and verification codes continue to use your current address until the new email is confirmed.')
            ->line("This request expires in {$this->expiresInMinutes} minutes.")
            ->line("Time: {$this->occurredAt}")
            ->line("Device: {$this->deviceSummary}");

        if (filled($this->ipAddress)) {
            $mail->line("IP Address: {$this->ipAddress}");
        }

        return $mail
            ->action('Cancel Email Change Request', $this->cancelUrl)
            ->line('If you did not request this change, cancel it using the button above and reset your password immediately.');
    }
}
