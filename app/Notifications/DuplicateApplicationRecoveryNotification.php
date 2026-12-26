<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Settings\SiteSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class DuplicateApplicationRecoveryNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const string MODE_PORTAL_ACCOUNT = 'portal_account';

    public const string MODE_APPLICANT_STATUS = 'applicant_status';

    public const string MODE_PORTAL_ACTIVATION = 'portal_activation';

    public const string MODE_CONTACT_REGISTRAR = 'contact_registrar';

    public function __construct(
        public readonly string $recipientEmail,
        public readonly string $recipientName,
        public readonly string $mode,
        public readonly ?string $referenceId = null,
        public readonly ?string $programName = null,
    ) {
        $this->afterCommit();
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
        $settings = app(SiteSettings::class);
        $appName = $this->sanitizeSubjectPart($settings->getAppName());
        $organizationName = $settings->getOrganizationName();
        $greetingName = mb_trim($this->recipientName);

        $message = (new MailMessage)
            ->subject("{$appName} — Existing Student Record Notice")
            ->greeting($greetingName !== '' ? "Hello {$greetingName}," : 'Hello,')
            ->line("We received an online enrollment submission matching an existing student record associated with this email address at {$organizationName}. No new application was created.");

        if ($this->mode === self::MODE_PORTAL_ACCOUNT) {
            return $message
                ->line('Because you already have a student portal account, please sign in to manage your enrollment or check your status. If you forgot your password, use the password reset option on the sign-in page.')
                ->action('Sign In to Student Portal', url('/login'))
                ->line('If you did not submit this application, you can safely ignore this email. No changes were made to your existing record.');
        }

        if ($this->mode === self::MODE_APPLICANT_STATUS) {
            if (filled($this->referenceId)) {
                $statusUrl = url('/enrollment/status').'?'.http_build_query([
                    'email' => $this->recipientEmail,
                    'reference_id' => $this->referenceId,
                ]);

                $message
                    ->line('Your existing application is already on file. Use the reference number below to track your application progress.')
                    ->line("**Reference / Applicant ID:** {$this->referenceId}");

                if (filled($this->programName)) {
                    $message->line("**Program:** {$this->programName}");
                }

                $message->action('Track Application Status', $statusUrl);
            } else {
                $message
                    ->line("Your existing application is already on file. Please contact the registrar's office if you need your reference details or assistance with your application.")
                    ->action('Check Application Status', url('/enrollment/status'));
            }

            return $message->line('If you did not submit this application, you can safely ignore this email. No changes were made to your existing record.');
        }

        if ($this->mode === self::MODE_PORTAL_ACTIVATION) {
            if (filled($this->referenceId)) {
                $signupUrl = url('/signup').'?'.http_build_query([
                    'email' => $this->recipientEmail,
                ]);

                $message
                    ->line('You already have an eligible student record on file. Use the identifier below to activate your student portal account or continue your enrollment.')
                    ->line("**Student ID:** {$this->referenceId}");

                if (filled($this->programName)) {
                    $message->line("**Program:** {$this->programName}");
                }

                $message->action('Activate Student Portal', $signupUrl);
            } else {
                $message
                    ->line("You already have a student record on file. Please contact the registrar's office if you need your Student ID or help accessing your account.")
                    ->action('Sign In to Student Portal', url('/login'));
            }

            return $message->line('If you did not submit this application, you can safely ignore this email. No changes were made to your existing record.');
        }

        return $message
            ->line("An existing student record is already on file. Please contact the registrar's office for assistance with re-admission or updating your record.")
            ->action('Visit Enrollment Portal', url('/enrollment'))
            ->line('If you did not submit this application, you can safely ignore this email. No changes were made to your existing record.');
    }

    private function sanitizeSubjectPart(string $value): string
    {
        return mb_trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }
}
