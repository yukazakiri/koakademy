<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use NumberFormatter;

/**
 * Single source of truth for supported ISO-4217 currencies, symbols, minor units,
 * validation rules, and locale-aware formatting across backend, emails, and PDFs.
 */
final class Currency
{
    public const string DEFAULT_CODE = 'PHP';

    /**
     * @var array<string, array{symbol: string, label: string, decimals: int, locale: string}>
     */
    private const array DEFINITIONS = [
        'PHP' => ['symbol' => '₱', 'label' => 'Philippine Peso', 'decimals' => 2, 'locale' => 'en_PH'],
        'USD' => ['symbol' => '$', 'label' => 'US Dollar', 'decimals' => 2, 'locale' => 'en_US'],
        'EUR' => ['symbol' => '€', 'label' => 'Euro', 'decimals' => 2, 'locale' => 'en_IE'],
        'GBP' => ['symbol' => '£', 'label' => 'British Pound', 'decimals' => 2, 'locale' => 'en_GB'],
        'JPY' => ['symbol' => '¥', 'label' => 'Japanese Yen', 'decimals' => 0, 'locale' => 'ja_JP'],
        'SGD' => ['symbol' => 'S$', 'label' => 'Singapore Dollar', 'decimals' => 2, 'locale' => 'en_SG'],
        'AUD' => ['symbol' => 'A$', 'label' => 'Australian Dollar', 'decimals' => 2, 'locale' => 'en_AU'],
        'CAD' => ['symbol' => 'CA$', 'label' => 'Canadian Dollar', 'decimals' => 2, 'locale' => 'en_CA'],
    ];

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /**
     * @return list<array{code: string, symbol: string, label: string, decimals: int, option_label: string}>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::DEFINITIONS as $code => $meta) {
            $options[] = [
                'code' => $code,
                'symbol' => $meta['symbol'],
                'label' => $meta['label'],
                'decimals' => $meta['decimals'],
                'option_label' => "{$code} {$meta['symbol']} - {$meta['label']}",
            ];
        }

        return $options;
    }

    public static function isSupported(?string $code): bool
    {
        if (! is_string($code)) {
            return false;
        }

        return array_key_exists(mb_strtoupper(mb_trim($code)), self::DEFINITIONS);
    }

    public static function normalize(?string $code, string $fallback = self::DEFAULT_CODE): string
    {
        $candidate = is_string($code) ? mb_strtoupper(mb_trim($code)) : '';
        if (array_key_exists($candidate, self::DEFINITIONS)) {
            return $candidate;
        }

        $normalizedFallback = mb_strtoupper(mb_trim($fallback));

        return array_key_exists($normalizedFallback, self::DEFINITIONS)
            ? $normalizedFallback
            : self::DEFAULT_CODE;
    }

    public static function rule(): In
    {
        return Rule::in(self::codes());
    }

    public static function symbol(?string $code): string
    {
        return self::DEFINITIONS[self::normalize($code)]['symbol'];
    }

    public static function decimals(?string $code): int
    {
        return self::DEFINITIONS[self::normalize($code)]['decimals'];
    }

    public static function locale(?string $code): string
    {
        return self::DEFINITIONS[self::normalize($code)]['locale'];
    }

    public static function format(float|int|string|null $amount, ?string $code = null, bool $withCode = false): string
    {
        $normalized = self::normalize($code);
        $meta = self::DEFINITIONS[$normalized];
        $numeric = is_numeric($amount) ? (float) $amount : 0.0;
        $decimals = $meta['decimals'];

        if (class_exists(NumberFormatter::class)) {
            $formatter = new NumberFormatter($meta['locale'], NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
            $formattedNumber = $formatter->format(abs($numeric));
        } else {
            $formattedNumber = false;
        }

        if ($formattedNumber === false) {
            $formattedNumber = number_format(abs($numeric), $decimals);
        }

        $sign = $numeric < 0 ? '-' : '';
        $value = $sign.$meta['symbol'].$formattedNumber;

        return $withCode ? "{$value} {$normalized}" : $value;
    }
}
