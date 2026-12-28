<?php

declare(strict_types=1);

namespace App\Enums;

enum ClassGradingScoreMode: string
{
    case RawPoints = 'raw_points';
    case Percentage = 'percentage';
    case SchoolScale = 'school_scale';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::RawPoints => 'Raw Points',
            self::Percentage => 'Percentage (0-100%)',
            self::SchoolScale => 'Direct School Scale',
        };
    }
}
