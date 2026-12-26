<?php

declare(strict_types=1);

namespace App\Mail;

use App\Settings\SiteSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class EnrollmentIdentityVerificationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public string $appName;

    public string $orgName;

    public function __construct(
        public string $otp,
        public string $purposeLabel = 'continuing student enrollment',
        public int $expiryMinutes = 10,
        ?string $schoolName = null,
    ) {
        $settings = app(SiteSettings::class);
        $this->appName = $settings->getAppName();
        $this->orgName = $schoolName !== null && $schoolName !== ''
            ? $schoolName
            : $settings->getOrganizationName();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->appName} — Verification Code",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.enrollment.identity-verification',
        );
    }
}
