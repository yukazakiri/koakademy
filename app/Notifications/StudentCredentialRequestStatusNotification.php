<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\CredentialRequestStatus;
use App\Models\StudentCredentialRequest;
use App\Notifications\Concerns\DeliversRealtimeAndPush;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

final class StudentCredentialRequestStatusNotification extends Notification
{
    use DeliversRealtimeAndPush;

    public function __construct(
        private readonly StudentCredentialRequest $credentialRequest,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return array_values(array_unique(array_merge(['database'], $this->realtimeAndPushChannels($notifiable))));
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $status = $this->credentialRequest->status;
        $label = $this->credentialRequest->credential_type->shortLabel();
        $ref = $this->credentialRequest->reference_number;

        $title = match ($status) {
            CredentialRequestStatus::ReadyForPickup => "{$label} Ready for Pickup",
            CredentialRequestStatus::Released => "{$label} Released",
            CredentialRequestStatus::Processing => "{$label} In Processing",
            CredentialRequestStatus::InReview => "{$label} Under Registrar Review",
            CredentialRequestStatus::Rejected => "{$label} Request Declined",
            default => "Update on {$label} ({$ref})",
        };

        $parts = ["Reference {$ref} is now {$status->label()}."];
        if (filled($this->credentialRequest->pickup_instructions)) {
            $parts[] = (string) $this->credentialRequest->pickup_instructions;
        } elseif (filled($this->credentialRequest->registrar_notes)) {
            $parts[] = (string) $this->credentialRequest->registrar_notes;
        }

        return [
            'title' => $title,
            'message' => implode(' ', $parts),
            'type' => 'credential_request_updated',
            'priority' => in_array($status, [CredentialRequestStatus::ReadyForPickup, CredentialRequestStatus::Rejected], true) ? 'high' : 'normal',
            'icon' => match ($status) {
                CredentialRequestStatus::ReadyForPickup, CredentialRequestStatus::Released => 'heroicon-o-check-circle',
                CredentialRequestStatus::Rejected => 'heroicon-o-exclamation-circle',
                default => 'heroicon-o-document-text',
            },
            'action_url' => '/student/services',
            'action_text' => 'View Request',
            'credential_request_id' => $this->credentialRequest->id,
            'reference_number' => $ref,
            'status' => $status->value,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return $this->buildBroadcastPayload($this->toDatabase($notifiable));
    }

    /** @return array<string, mixed> */
    public function toFcm(object $notifiable): array
    {
        return array_merge($this->toDatabase($notifiable), [
            'channel_id' => 'ko_academic',
            'category' => 'announcements',
            'data' => [
                'credential_request_id' => (string) $this->credentialRequest->id,
                'reference_number' => (string) $this->credentialRequest->reference_number,
                'type' => 'credential_request_updated',
            ],
        ]);
    }
}
