<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Single source of truth for supported academic term values, validation rules, and display labels.
 *
 * The platform currently models up to three terms per academic year:
 * - 1: 1st Semester
 * - 2: 2nd Semester
 * - 3: Summer / 3rd Term (used for summer/midyear sessions or trimesters)
 */
final class AcademicTerm
{
    public const int FIRST = 1;

    public const int SECOND = 2;

    public const int THIRD = 3;

    /**
     * @var list<int>
     */
    public const array VALUES = [
        self::FIRST,
        self::SECOND,
        self::THIRD,
    ];

    public const string VALIDATION_IN = 'in:1,2,3';

    /**
     * @return list<int>
     */
    public static function values(): array
    {
        return self::VALUES;
    }

    /**
     * @return array<int, string>
     */
    public static function options(): array
    {
        return [
            self::FIRST => '1st Semester',
            self::SECOND => '2nd Semester',
            self::THIRD => 'Summer / 3rd Term',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function shortOptions(): array
    {
        return [
            self::FIRST => '1st Sem',
            self::SECOND => '2nd Sem',
            self::THIRD => 'Summer / 3rd',
        ];
    }

    public static function isSupported(mixed $semester): bool
    {
        if (is_int($semester)) {
            return in_array($semester, self::VALUES, true);
        }

        if (is_string($semester) && ctype_digit(mb_trim($semester))) {
            return in_array((int) mb_trim($semester), self::VALUES, true);
        }

        return false;
    }

    public static function rule(): In
    {
        return Rule::in(self::VALUES);
    }

    /**
     * @return list<string|In>
     */
    public static function validationRules(bool $required = false, bool $sometimes = false): array
    {
        $rules = [];

        if ($sometimes) {
            $rules[] = 'sometimes';
        }

        $rules[] = $required ? 'required' : 'nullable';
        $rules[] = 'integer';
        $rules[] = self::rule();

        return $rules;
    }

    public static function label(int|string|null $semester): string
    {
        $value = is_numeric($semester) ? (int) $semester : 0;

        return self::options()[$value] ?? ($value > 0 ? "Term {$value}" : 'Unknown Term');
    }

    public static function shortLabel(int|string|null $semester): string
    {
        $value = is_numeric($semester) ? (int) $semester : 0;

        return self::shortOptions()[$value] ?? ($value > 0 ? "Term {$value}" : 'Unknown');
    }

    public static function ordinal(int|string|null $semester): string
    {
        $value = is_numeric($semester) ? (int) $semester : 0;

        return match ($value) {
            self::FIRST => '1st',
            self::SECOND => '2nd',
            self::THIRD => '3rd',
            default => $value > 0 ? "{$value}th" : '',
        };
    }

    public static function formatPeriod(string $schoolYear, int|string|null $semester, bool $short = false): string
    {
        $termLabel = $short ? self::shortLabel($semester) : self::label($semester);

        return "{$schoolYear} · {$termLabel}";
    }
}
