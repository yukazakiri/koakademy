<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Colors\Color;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use InvalidArgumentException;

enum Gender: string implements HasColor, HasLabel
{
    case Male = 'male';
    case Female = 'female';
    case Other = 'other';
    case PreferNotToSay = 'prefer_not_to_say';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function tryFromInput(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);
        if ($trimmed === '') {
            return null;
        }

        $collapsed = preg_replace('/[\s\-_]+/u', '_', mb_strtolower($trimmed)) ?? mb_strtolower($trimmed);

        return match ($collapsed) {
            'male', 'm' => self::Male,
            'female', 'f' => self::Female,
            'other' => self::Other,
            'prefer_not_to_say' => self::PreferNotToSay,
            default => null,
        };
    }

    public static function normalizeInput(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && mb_trim($value) === '')) {
            return null;
        }

        $gender = self::tryFromInput($value);
        if ($gender instanceof self) {
            return $gender->value;
        }

        $display = is_scalar($value) ? (string) $value : get_debug_type($value);

        throw new InvalidArgumentException(
            "Invalid gender '{$display}'. Accepted values: ".implode(', ', self::values()).'.'
        );
    }

    public static function random(): self
    {
        return fake()->randomElement(self::cases());
    }

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Male => 'Male',
            self::Female => 'Female',
            self::Other => 'Other',
            self::PreferNotToSay => 'Prefer not to say',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Male => Color::Blue,
            self::Female => Color::Pink,
            self::Other, self::PreferNotToSay => Color::Gray,
        };
    }
}
