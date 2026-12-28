<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Preserves up to 4 decimal places for high-precision GWA / point scales
 * while trimming trailing zeros past 2 decimal places so legacy 2-decimal
 * assertions (e.g. "93.00", "90.67") remain unchanged.
 *
 * @implements CastsAttributes<string|null, float|int|string|null>
 */
final class GradeDecimalCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $float = (float) $value;
        if ($float === 0.0) {
            $float = 0.0;
        }

        $formatted = number_format($float, 4, '.', '');
        [$whole, $fraction] = explode('.', $formatted);
        $trimmedFraction = mb_rtrim($fraction, '0');

        if (mb_strlen($trimmedFraction) < 2) {
            $trimmedFraction = mb_str_pad($trimmedFraction, 2, '0');
        }

        return "{$whole}.{$trimmedFraction}";
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 4, '.', '');
    }
}
