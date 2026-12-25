<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Settings\SiteSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class VerifyEmailChangeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public string $occurredAt;

    public function __construct(
        public readonly string $confirmUrl,
        public readonly string $newEmail,
        public readonly string $maskedCurrentEmail,
        public readonly int $expiresInMinutes = 60,
        public readonly ?string $requestIp = null,
    ) {
        $this->occurredAt = now()->timezone((string) config('app.timezone'))->format('M j, Y g:i A T');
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

        return (new MailMessage)
            ->subject("{$appName} — Confirm your new email address")
            ->view('emails.verify-email-change', [
                'appName' => $appName,
                'confirmUrl' => $this->confirmUrl,
                'newEmail' => $this->newEmail,
                'maskedCurrentEmail' => $this->maskedCurrentEmail,
                'expiresInMinutes' => $this->expiresInMinutes,
                'requestIp' => $this->requestIp,
                'occurredAt' => $this->occurredAt,
            ]);
    }
}
