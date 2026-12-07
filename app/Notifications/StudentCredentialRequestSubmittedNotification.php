<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\StudentCredentialRequest;
use Illuminate\Notifications\Notification;

final class StudentCredentialRequestSubmittedNotification extends Notification
{
    public function __construct(
        private readonly StudentCredentialRequest $credentialRequest,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $this->credentialRequest->loadMissing('student:id,student_id,first_name,last_name');
        $studentName = $this->credentialRequest->student?->full_name ?? 'A student';
        $label = $this->credentialRequest->credential_type->shortLabel();
        $ref = $this->credentialRequest->reference_number;
        $copies = $this->credentialRequest->copies;

        return [
            'title' => "New {$label} Request ({$ref})",
            'message' => sprintf(
                '%s requested %d %s of %s (%s).',
                $studentName,
                $copies,
                $copies === 1 ? 'copy' : 'copies',
                $this->credentialRequest->credential_type->label(),
                $this->credentialRequest->purpose,
            ),
            'type' => 'credential_request_submitted',
            'priority' => 'normal',
            'icon' => 'heroicon-o-document-check',
            'action_url' => '/administrators/document-requests',
            'action_text' => 'Review Request',
            'credential_request_id' => $this->credentialRequest->id,
            'reference_number' => $ref,
        ];
    }
}
