<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StudentType;
use App\Models\GeneralSetting;
use Illuminate\Support\Str;

final readonly class TuitionPaymentScheduleSettingsService
{
    private const string CONFIG_KEY = 'tuition_payment_schedule';

    /** @return array{profiles: array<string, array<string, mixed>>} */
    public function get(): array
    {
        $configured = GeneralSetting::query()->first()?->more_configs[self::CONFIG_KEY] ?? [];
        $profiles = [];

        foreach (StudentType::cases() as $studentType) {
            $raw = is_array($configured['profiles'][$studentType->value] ?? null)
                ? $configured['profiles'][$studentType->value]
                : [];
            $profiles[$studentType->value] = $this->normalizeProfile($raw, $this->defaultProfile($studentType));
        }

        return ['profiles' => $profiles];
    }

    /** @param array{profiles: array<string, array<string, mixed>>} $configuration */
    public function update(array $configuration): void
    {
        $settings = GeneralSetting::firstOrCreateGlobal();
        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $existingConfigured = is_array($moreConfigs[self::CONFIG_KEY] ?? null)
            ? $moreConfigs[self::CONFIG_KEY]
            : [];
        $normalizedProfiles = [];

        foreach (StudentType::cases() as $studentType) {
            $raw = is_array($configuration['profiles'][$studentType->value] ?? null)
                ? $configuration['profiles'][$studentType->value]
                : [];
            $fallback = $this->defaultProfile($studentType);
            $existingRaw = is_array($existingConfigured['profiles'][$studentType->value] ?? null)
                ? $existingConfigured['profiles'][$studentType->value]
                : [];
            $existingProfile = $this->normalizeProfile($existingRaw, $fallback);

            if (isset($raw['installments']) && is_array($raw['installments']) && $raw['installments'] !== []) {
                $candidateNormalized = $this->normalizeProfile($raw, $fallback);
                $installmentsUnchanged = $candidateNormalized['installments'] === $existingProfile['installments'];
                $normalizePercentages = static fn (array $map): array => array_map(
                    static fn (mixed $value): float => round((float) $value, 2),
                    $map,
                );
                $legacyChanged = (isset($raw['percentages']) && is_array($raw['percentages']) && $normalizePercentages($raw['percentages']) !== $normalizePercentages($existingProfile['percentages']))
                    || (isset($raw['rounded_terms']) && is_array($raw['rounded_terms']) && array_values($raw['rounded_terms']) !== $existingProfile['rounded_terms'])
                    || (isset($raw['remainder_term']) && (string) $raw['remainder_term'] !== $existingProfile['remainder_term']);

                if ($installmentsUnchanged && $legacyChanged) {
                    unset($raw['installments']);
                }
            }

            $normalizedProfiles[$studentType->value] = $this->normalizeProfile($raw, $fallback);
        }

        $moreConfigs[self::CONFIG_KEY] = ['profiles' => $normalizedProfiles];
        $settings->update(['more_configs' => $moreConfigs]);
    }

    /** @return array<string, mixed> */
    public function profile(string $studentType): array
    {
        return $this->get()['profiles'][$studentType] ?? $this->defaultProfile(StudentType::College);
    }

    /**
     * Ordered institution-defined installment definitions for a student type.
     *
     * @return list<array{key: string, label: string, percentage: float, rounded: bool, is_remainder: bool}>
     */
    public function installmentDefinitions(string $studentType): array
    {
        $profile = $this->profile($studentType);

        /** @var list<array{key: string, label: string, percentage: float, rounded: bool, is_remainder: bool}> */
        return $profile['installments'];
    }

    /**
     * @param  array<string, float|int>|null  $overrides
     * @return list<array{term: string, label: string, sequence: int, percentage: float, amount: float, source: string}>
     */
    public function installments(float $balance, string $studentType, ?array $overrides = null): array
    {
        $profile = $this->profile($studentType);
        $definitions = $profile['installments'];
        $balance = round(max(0, $balance), 2);
        $remainderTerm = (string) $profile['remainder_term'];

        $amounts = [];
        if ($overrides !== null) {
            foreach ($definitions as $def) {
                $key = $def['key'];
                $amounts[$key] = round((float) ($overrides[$key] ?? 0), 2);
            }
            $source = 'manual';
        } elseif (! (bool) $profile['enabled'] || $balance <= 0) {
            foreach ($definitions as $def) {
                $amounts[$def['key']] = 0.0;
            }
            $amounts[$remainderTerm] = $balance;
            $source = 'generated';
        } else {
            $increment = max(0.01, (float) $profile['rounding_increment']);
            $mode = (string) $profile['rounding_mode'];
            $allocated = 0.0;

            foreach ($definitions as $def) {
                $key = $def['key'];
                $amounts[$key] = 0.0;
                if ($key === $remainderTerm) {
                    continue;
                }

                $raw = $balance * ((float) $def['percentage']) / 100;
                $amount = $def['rounded']
                    ? $this->roundedAmount($raw, $increment, $mode)
                    : round($raw, 2);
                $amounts[$key] = round(min(max(0, $amount), max(0, $balance - $allocated)), 2);
                $allocated = round($allocated + $amounts[$key], 2);
            }

            $amounts[$remainderTerm] = round($balance - $allocated, 2);
            $source = 'generated';
        }

        return array_values(array_map(
            static fn (array $def, int $index): array => [
                'term' => $def['key'],
                'label' => $def['label'],
                'sequence' => $index + 1,
                'percentage' => (float) $def['percentage'],
                'amount' => $amounts[$def['key']] ?? 0.0,
                'source' => $source,
            ],
            $definitions,
            array_keys($definitions),
        ));
    }

    /**
     * Normalize dynamic or legacy three-term profiles into a consistent shape
     * preserving backward-compatible percentage/rounded/remainder mirrors.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    private function normalizeProfile(array $raw, array $fallback): array
    {
        $merged = array_replace($fallback, $raw);
        $definitions = [];

        if (isset($raw['installments']) && is_array($raw['installments']) && $raw['installments'] !== []) {
            $seenKeys = [];
            foreach (array_values($raw['installments']) as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $label = mb_trim((string) ($item['label'] ?? ''));
                $rawKey = (string) ($item['key'] ?? '');
                $key = Str::slug($rawKey !== '' ? $rawKey : $label, '_');
                if ($key === '') {
                    $key = 'installment_'.($index + 1);
                }
                $key = mb_substr($key, 0, 32);
                if (isset($seenKeys[$key])) {
                    $suffix = 2;
                    while (isset($seenKeys[mb_substr($key, 0, 29).'_'.$suffix])) {
                        $suffix++;
                    }
                    $key = mb_substr($key, 0, 29).'_'.$suffix;
                }
                $seenKeys[$key] = true;

                if ($label === '') {
                    $label = ucwords(str_replace('_', ' ', $key));
                }

                $definitions[] = [
                    'key' => $key,
                    'label' => mb_substr($label, 0, 64),
                    'percentage' => round((float) ($item['percentage'] ?? 0), 2),
                    'rounded' => (bool) ($item['rounded'] ?? false),
                    'is_remainder' => (bool) ($item['is_remainder'] ?? false),
                ];
            }
        }

        if ($definitions === []) {
            $legacyPercentages = is_array($merged['percentages'] ?? null) ? $merged['percentages'] : ['prelim' => 30, 'midterm' => 30, 'finals' => 40];
            $legacyRounded = is_array($merged['rounded_terms'] ?? null) ? $merged['rounded_terms'] : ['prelim', 'midterm'];
            $legacyRemainder = (string) ($merged['remainder_term'] ?? 'finals');
            $keys = array_keys($legacyPercentages);
            if ($keys === []) {
                $keys = ['prelim', 'midterm', 'finals'];
            }
            foreach ($keys as $key) {
                $keyStr = (string) $key;
                $definitions[] = [
                    'key' => $keyStr,
                    'label' => ucwords(str_replace('_', ' ', $keyStr)),
                    'percentage' => round((float) ($legacyPercentages[$key] ?? 0), 2),
                    'rounded' => in_array($keyStr, $legacyRounded, true),
                    'is_remainder' => $keyStr === $legacyRemainder,
                ];
            }
        }

        // Guarantee exactly one remainder installment, and ensure it is never rounded.
        $remainderIndex = null;
        foreach ($definitions as $idx => $def) {
            if ($def['is_remainder']) {
                $remainderIndex = $idx;
                break;
            }
        }
        if ($remainderIndex === null) {
            $remainderIndex = count($definitions) - 1;
        }
        foreach ($definitions as $idx => &$def) {
            $def['is_remainder'] = $idx === $remainderIndex;
            if ($def['is_remainder']) {
                $def['rounded'] = false;
            }
        }
        unset($def);

        $percentages = [];
        $roundedTerms = [];
        $remainderTerm = $definitions[$remainderIndex]['key'];
        foreach ($definitions as $def) {
            $percentages[$def['key']] = $def['percentage'];
            if ($def['rounded']) {
                $roundedTerms[] = $def['key'];
            }
        }

        return [
            'enabled' => (bool) ($merged['enabled'] ?? false),
            'installments' => array_values($definitions),
            'percentages' => $percentages,
            'rounding_increment' => max(0.01, (float) ($merged['rounding_increment'] ?? 100)),
            'rounding_mode' => in_array($merged['rounding_mode'] ?? null, ['nearest', 'down', 'up'], true)
                ? (string) $merged['rounding_mode']
                : 'nearest',
            'rounded_terms' => $roundedTerms,
            'remainder_term' => $remainderTerm,
        ];
    }

    private function roundedAmount(float $amount, float $increment, string $mode): float
    {
        $value = $amount / $increment;
        $rounded = match ($mode) {
            'down' => floor($value),
            'up' => ceil($value),
            default => round($value, 0, PHP_ROUND_HALF_UP),
        };

        return $rounded * $increment;
    }

    /** @return array<string, mixed> */
    private function defaultProfile(StudentType $studentType): array
    {
        return [
            'enabled' => $studentType === StudentType::College,
            'installments' => [
                ['key' => 'prelim', 'label' => 'Prelim', 'percentage' => 30.0, 'rounded' => true, 'is_remainder' => false],
                ['key' => 'midterm', 'label' => 'Midterm', 'percentage' => 30.0, 'rounded' => true, 'is_remainder' => false],
                ['key' => 'finals', 'label' => 'Finals', 'percentage' => 40.0, 'rounded' => false, 'is_remainder' => true],
            ],
            'percentages' => ['prelim' => 30, 'midterm' => 30, 'finals' => 40],
            'rounding_increment' => 100,
            'rounding_mode' => 'nearest',
            'rounded_terms' => ['prelim', 'midterm'],
            'remainder_term' => 'finals',
        ];
    }
}
