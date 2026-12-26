<?php

declare(strict_types=1);

namespace App\Enrollment;

/** Monetary subject fields are final assessed amounts, not pre-multiplier base fees. */
final readonly class EnrollmentFeeCalculator
{
    public const array Defaults = [
        'nstp_lecture_multiplier' => 0.5,
        'modular_laboratory_multiplier' => 1.0,
        'modular_fee' => 2400.0,
        'miscellaneous_fee_fallback' => null,
        'lecture_fee_basis' => 'combined_units',
        'laboratory_fee_basis' => 'flat_subject',
        'nstp_code_marker' => 'NSTP',
        'default_downpayment' => 3500.0,
        'miscellaneous_fee_override' => null,
    ];

    /**
     * Resolve an explicit miscellaneous fee without inventing historical defaults.
     * Priority: policy override > pinned course fee > course record > existing assessment > explicit policy fallback.
     * Explicit zero is valid and preserved; returns null when nothing is configured.
     *
     * @param  array<string, mixed>  $configuration
     */
    public static function resolveMiscellaneousFee(
        array $configuration = [],
        ?float $courseFee = null,
        ?float $existingAssessedFee = null,
    ): ?float {
        $value = $configuration['miscellaneous_fee_override']
            ?? $configuration['course_miscellaneous_fee']
            ?? $courseFee
            ?? $existingAssessedFee
            ?? $configuration['miscellaneous_fee_fallback']
            ?? null;

        return $value === null ? null : round((float) $value, 2);
    }

    /**
     * Missing amounts are calculated independently. Explicit zero is a valid override.
     *
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $configuration
     * @param  array<string, mixed>  $assessedFees
     * @return array{lecture_fee: float, laboratory_fee: float, modular_fee: float}
     */
    public function subject(array $subject, array $configuration = [], bool $modular = false, array $assessedFees = []): array
    {
        $configuration = [
            ...self::Defaults,
            ...array_filter($configuration, static fn (mixed $value): bool => $value !== null),
        ];
        $lectureUnits = array_key_exists('enrolled_lecture_units', $assessedFees) && $assessedFees['enrolled_lecture_units'] !== null
            ? max(0.0, (float) $assessedFees['enrolled_lecture_units'])
            : max(0.0, (float) ($subject['lecture'] ?? 0));
        $laboratoryUnits = array_key_exists('enrolled_laboratory_units', $assessedFees) && $assessedFees['enrolled_laboratory_units'] !== null
            ? max(0.0, (float) $assessedFees['enrolled_laboratory_units'])
            : max(0.0, (float) ($subject['laboratory'] ?? 0));
        $lecture = $lectureUnits > 0
            ? ($configuration['lecture_fee_basis'] === 'lecture_units' ? $lectureUnits : $lectureUnits + $laboratoryUnits) * (float) ($configuration['course_lecture_rate_per_unit'] ?? 0)
            : 0.0;
        $marker = mb_strtoupper(mb_trim((string) $configuration['nstp_code_marker']));
        if ($marker !== '' && str_contains(mb_strtoupper((string) ($subject['code'] ?? '')), $marker)) {
            $lecture *= (float) $configuration['nstp_lecture_multiplier'];
        }
        $laboratory = $laboratoryUnits > 0
            ? ($configuration['laboratory_fee_basis'] === 'lab_units' ? $laboratoryUnits : 1) * (float) ($configuration['course_laboratory_rate_per_unit'] ?? 0)
            : 0.0;
        if ($modular) {
            $laboratory *= (float) $configuration['modular_laboratory_multiplier'];
        }

        return [
            'lecture_fee' => round((float) ($assessedFees['lecture_fee'] ?? $lecture), 2),
            'laboratory_fee' => round((float) ($assessedFees['laboratory_fee'] ?? $laboratory), 2),
            'modular_fee' => $modular ? round((float) $configuration['modular_fee'], 2) : 0.0,
        ];
    }
}
