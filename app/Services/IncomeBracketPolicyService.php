<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\School;

/**
 * Resolves institution-scoped household income bracket policies.
 *
 * Preserves the Philippine regulatory preset with its explicit PHP currency basis
 * (never silently swapping another currency symbol onto PHP thresholds), supports
 * opting out of income collection entirely, and allows schools to define versioned
 * custom brackets stored in School::$metadata['income_bracket_policy'].
 */
final readonly class IncomeBracketPolicyService
{
    public const string METADATA_KEY = 'income_bracket_policy';

    public const string PRESET_PH_STANDARD = 'philippine_standard';

    public const string PRESET_DISABLED = 'disabled';

    public const string PRESET_CUSTOM = 'custom';

    /**
     * @return array{
     *   enabled: bool,
     *   preset: string,
     *   version: string,
     *   currency: string,
     *   default_mode: string,
     *   modes: array<string, array{label: string, brackets: array<string, array{label: string, min?: int|float|null, max?: int|float|null}>}>
     * }
     */
    public function forSchool(?int $schoolId = null): array
    {
        $resolvedSchoolId = $schoolId ?? app(TenantContext::class)->getCurrentSchoolId();
        $school = $resolvedSchoolId !== null
            ? School::query()->find($resolvedSchoolId)
            : null;
        $stored = is_array($school?->metadata[self::METADATA_KEY] ?? null)
            ? $school->metadata[self::METADATA_KEY]
            : null;

        if ($stored !== null) {
            $enabled = (bool) ($stored['enabled'] ?? true);
            $preset = (string) ($stored['preset'] ?? self::PRESET_CUSTOM);

            if (! $enabled || $preset === self::PRESET_DISABLED) {
                return [
                    'enabled' => false,
                    'preset' => self::PRESET_DISABLED,
                    'version' => (string) ($stored['version'] ?? 'disabled_v1'),
                    'currency' => (string) ($stored['currency'] ?? ''),
                    'default_mode' => '',
                    'modes' => [],
                ];
            }

            if ($preset === self::PRESET_PH_STANDARD && empty($stored['modes'])) {
                return $this->philippineStandardPolicy();
            }

            $modes = $this->normalizeModes($stored['modes'] ?? []);
            if ($modes !== []) {
                $defaultMode = (string) ($stored['default_mode'] ?? '');
                if (! array_key_exists($defaultMode, $modes)) {
                    $defaultMode = (string) array_key_first($modes);
                }

                return [
                    'enabled' => true,
                    'preset' => $preset,
                    'version' => (string) ($stored['version'] ?? 'custom_v1'),
                    'currency' => (string) ($stored['currency'] ?? 'PHP'),
                    'default_mode' => $defaultMode,
                    'modes' => $modes,
                ];
            }
        }

        return $this->philippineStandardPolicy();
    }

    public function isEnabled(?int $schoolId = null): bool
    {
        return $this->forSchool($schoolId)['enabled'];
    }

    public function defaultMode(?int $schoolId = null): string
    {
        return $this->forSchool($schoolId)['default_mode'];
    }

    /**
     * @return list<string>
     */
    public function allowedModes(?int $schoolId = null): array
    {
        return array_keys($this->forSchool($schoolId)['modes']);
    }

    /**
     * @return list<string>
     */
    public function allowedKeysForMode(?string $mode, ?int $schoolId = null): array
    {
        $policy = $this->forSchool($schoolId);
        if (! $policy['enabled'] || $policy['modes'] === []) {
            return [];
        }

        $targetMode = ($mode !== null && isset($policy['modes'][$mode]))
            ? $mode
            : $policy['default_mode'];

        return array_keys($policy['modes'][$targetMode]['brackets'] ?? []);
    }

    /**
     * Format income modes and brackets using the policy's own currency basis
     * (never relabeling PHP thresholds with a different school currency symbol).
     *
     * @return list<array{value: string, label: string, version: string, currency: string, brackets: list<array{value: string, label: string}>}>
     */
    public function modesForForm(?int $schoolId = null): array
    {
        $policy = $this->forSchool($schoolId);
        if (! $policy['enabled']) {
            return [];
        }

        $symbol = $this->symbolForCurrency($policy['currency']);
        $formatted = [];

        foreach ($policy['modes'] as $modeKey => $modeConfig) {
            $brackets = [];
            foreach ($modeConfig['brackets'] as $key => $bracket) {
                $brackets[] = [
                    'value' => $key,
                    'label' => str_replace('{symbol}', $symbol, (string) ($bracket['label'] ?? $key)),
                ];
            }

            $formatted[] = [
                'value' => $modeKey,
                'label' => $modeConfig['label'],
                'version' => $policy['version'],
                'currency' => $policy['currency'],
                'brackets' => $brackets,
            ];
        }

        return $formatted;
    }

    /**
     * Return choice map for workbook export/import using the school's active policy.
     * Returns empty array when income collection is disabled for the school.
     *
     * @return array<string, string>
     */
    public function workbookOptions(?int $schoolId = null, ?string $mode = null): array
    {
        $policy = $this->forSchool($schoolId);
        if (! $policy['enabled'] || $policy['modes'] === []) {
            return [];
        }

        $targetMode = ($mode !== null && isset($policy['modes'][$mode]))
            ? $mode
            : $policy['default_mode'];
        $symbol = $this->symbolForCurrency($policy['currency']);
        $options = [];

        foreach ($policy['modes'][$targetMode]['brackets'] ?? [] as $key => $bracket) {
            $options[$key] = str_replace('{symbol}', $symbol, (string) ($bracket['label'] ?? $key));
        }

        return $options;
    }

    /**
     * Resolve a saved bracket label without silently relabeling historical responses
     * under a newly changed currency. If the key is no longer in the active policy,
     * falls back to the stored key or historical snapshot.
     */
    public function labelFor(?string $key, ?string $mode = null, ?int $schoolId = null): ?string
    {
        if ($key === null || mb_trim($key) === '') {
            return null;
        }

        $options = $this->workbookOptions($schoolId, $mode);
        if (isset($options[$key])) {
            return $options[$key];
        }

        // Preserve historical meaning from the standard regulatory preset if retired.
        $phOptions = $this->normalizeModes(config('income_brackets.modes', []));
        $targetMode = ($mode !== null && isset($phOptions[$mode])) ? $mode : (string) config('income_brackets.default_mode', 'annual');
        if (isset($phOptions[$targetMode]['brackets'][$key]['label'])) {
            return str_replace('{symbol}', '₱', (string) $phOptions[$targetMode]['brackets'][$key]['label']).' (PHP, historical)';
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    public function updateForSchool(int $schoolId, array $policy): void
    {
        $school = School::query()->findOrFail($schoolId);
        $metadata = is_array($school->metadata) ? $school->metadata : [];
        $metadata[self::METADATA_KEY] = $policy;
        $school->update(['metadata' => $metadata]);
    }

    /**
     * @return array{
     *   enabled: true,
     *   preset: string,
     *   version: string,
     *   currency: string,
     *   default_mode: string,
     *   modes: array<string, array{label: string, brackets: array<string, array{label: string, min?: int|float|null, max?: int|float|null}>}>
     * }
     */
    private function philippineStandardPolicy(): array
    {
        $modes = $this->normalizeModes(config('income_brackets.modes', []));
        $defaultMode = (string) config('income_brackets.default_mode', 'annual');
        if (! array_key_exists($defaultMode, $modes) && $modes !== []) {
            $defaultMode = (string) array_key_first($modes);
        }

        return [
            'enabled' => true,
            'preset' => self::PRESET_PH_STANDARD,
            'version' => 'ph_standard_v1',
            'currency' => 'PHP',
            'default_mode' => $defaultMode,
            'modes' => $modes,
        ];
    }

    /**
     * @return array<string, array{label: string, brackets: array<string, array{label: string, min?: int|float|null, max?: int|float|null}>}>
     */
    private function normalizeModes(mixed $rawModes): array
    {
        if (! is_array($rawModes)) {
            return [];
        }

        $normalized = [];
        foreach ($rawModes as $modeKey => $modeConfig) {
            if (! is_array($modeConfig) || ! is_array($modeConfig['brackets'] ?? null)) {
                continue;
            }
            $brackets = [];
            foreach ($modeConfig['brackets'] as $key => $bracket) {
                if (! is_array($bracket)) {
                    continue;
                }
                $keyStr = mb_trim((string) $key);
                if ($keyStr === '') {
                    continue;
                }
                $brackets[$keyStr] = [
                    'label' => (string) ($bracket['label'] ?? $keyStr),
                    'min' => isset($bracket['min']) && is_numeric($bracket['min']) ? $bracket['min'] + 0 : null,
                    'max' => isset($bracket['max']) && is_numeric($bracket['max']) ? $bracket['max'] + 0 : null,
                ];
            }

            if ($brackets !== []) {
                $modeStr = mb_trim((string) $modeKey);
                $normalized[$modeStr] = [
                    'label' => (string) ($modeConfig['label'] ?? ucfirst($modeStr)),
                    'brackets' => $brackets,
                ];
            }
        }

        return $normalized;
    }

    private function symbolForCurrency(string $currency): string
    {
        return match (mb_strtoupper(mb_trim($currency))) {
            'PHP' => '₱',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'JPY' => '¥',
            '' => '',
            default => mb_strtoupper(mb_trim($currency)).' ',
        };
    }
}
