<?php

declare(strict_types=1);

namespace App\Enums;

enum CredentialRequestStatus: string
{
    case Pending = 'pending';
    case InReview = 'in_review';
    case Processing = 'processing';
    case ReadyForPickup = 'ready_for_pickup';
    case Released = 'released';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /**
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [
            self::Pending->value,
            self::InReview->value,
            self::Processing->value,
            self::ReadyForPickup->value,
        ];
    }

    /**
     * @return list<string>
     */
    public static function staffTransitionValues(): array
    {
        return [
            self::Pending->value,
            self::InReview->value,
            self::Processing->value,
            self::ReadyForPickup->value,
            self::Released->value,
            self::Rejected->value,
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending Review',
            self::InReview => 'In Review',
            self::Processing => 'Processing',
            self::ReadyForPickup => 'Ready for Pickup',
            self::Released => 'Released',
            self::Rejected => 'Declined',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [
            self::Pending,
            self::InReview,
            self::Processing,
            self::ReadyForPickup,
        ], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Released,
            self::Rejected,
            self::Cancelled,
        ], true);
    }

    public function canStudentCancel(): bool
    {
        return $this === self::Pending;
    }
}
