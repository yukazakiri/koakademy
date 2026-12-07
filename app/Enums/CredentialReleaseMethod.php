<?php

declare(strict_types=1);

namespace App\Enums;

enum CredentialReleaseMethod: string
{
    case CampusPickup = 'campus_pickup';
    case AuthorizedRepresentative = 'authorized_representative';
    case Courier = 'courier';

    /**
     * @return list<array<string, string>>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $method): array => [
                'value' => $method->value,
                'label' => $method->label(),
                'description' => $method->description(),
            ],
            self::cases(),
        );
    }

    public function label(): string
    {
        return match ($this) {
            self::CampusPickup => 'Registrar Counter Pickup',
            self::AuthorizedRepresentative => 'Authorized Representative',
            self::Courier => 'Courier Delivery',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CampusPickup => 'Claim in person at the Office of the Registrar with valid photo ID.',
            self::AuthorizedRepresentative => 'Claimed by a representative carrying an authorization letter and valid IDs.',
            self::Courier => 'Dispatched via courier once clearance and delivery details are confirmed.',
        };
    }
}
