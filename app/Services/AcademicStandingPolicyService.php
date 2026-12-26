<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\School;

/**
 * Resolves institution-defined academic standing, honors eligibility, and early-warning
 * at-risk alert criteria from School metadata.
 *
 * When a school has not configured an academic standing policy, authoritative standing
 * and honors labels (e.g., "Academic Probation", "Dean's Honor List Candidate") are
 * suppressed so the system never implies an official institutional decision from
 * hardcoded defaults.
 */
final class AcademicStandingPolicyService
{
    /**
     * @return array{
     *     configured: bool,
     *     version: string|null,
     *     probation_failed_subjects: int|null,
     *     warning_failed_subjects: int|null,
     *     graduating_progress_percentage: float|null,
     *     graduating_max_deficiencies: int|null,
     *     honors_gwa_threshold: float|null,
     *     honors_max_failed_subjects: int|null,
     *     honors_scale_direction: string|null,
     *     labels: array<string, string>
     * }
     */
    public function resolveStandingPolicy(?School $school): array
    {
        $raw = is_array($school?->metadata)
            ? ($school->metadata['academic_standing_policy'] ?? null)
            : null;

        if (! is_array($raw)) {
            return [
                'configured' => false,
                'version' => null,
                'probation_failed_subjects' => null,
                'warning_failed_subjects' => null,
                'graduating_progress_percentage' => null,
                'graduating_max_deficiencies' => null,
                'honors_gwa_threshold' => null,
                'honors_max_failed_subjects' => null,
                'honors_scale_direction' => null,
                'labels' => [],
            ];
        }

        $configuredLabels = is_array($raw['labels'] ?? null) ? $raw['labels'] : [];

        return [
            'configured' => true,
            'version' => isset($raw['version']) && is_string($raw['version']) && mb_trim($raw['version']) !== ''
                ? mb_trim($raw['version'])
                : '1.0',
            'probation_failed_subjects' => $this->nullableInt($raw['probation_failed_subjects'] ?? null),
            'warning_failed_subjects' => $this->nullableInt($raw['warning_failed_subjects'] ?? null),
            'graduating_progress_percentage' => $this->nullableFloat($raw['graduating_progress_percentage'] ?? null),
            'graduating_max_deficiencies' => $this->nullableInt($raw['graduating_max_deficiencies'] ?? null),
            'honors_gwa_threshold' => $this->nullableFloat($raw['honors_gwa_threshold'] ?? null),
            'honors_max_failed_subjects' => $this->nullableInt($raw['honors_max_failed_subjects'] ?? null) ?? 0,
            'honors_scale_direction' => in_array($raw['honors_scale_direction'] ?? null, ['higher_is_better', 'lower_is_better'], true)
                ? (string) $raw['honors_scale_direction']
                : null,
            'labels' => [
                'good_standing' => (string) ($configuredLabels['good_standing'] ?? 'Good Standing (Indicator)'),
                'warning' => (string) ($configuredLabels['warning'] ?? 'Academic Warning (Indicator)'),
                'probation' => (string) ($configuredLabels['probation'] ?? 'Academic Probation (Indicator)'),
                'graduating_candidate' => (string) ($configuredLabels['graduating_candidate'] ?? 'Graduating Candidate (Indicator)'),
                'honors_candidate' => (string) ($configuredLabels['honors_candidate'] ?? "Dean's Honor List Candidate (Indicator)"),
            ],
        ];
    }

    /**
     * Evaluate academic standing strictly against the school's configured policy and
     * active grading scale direction.
     *
     * @param  array<string, mixed>  $gradingConfig
     * @return array{
     *     academic_standing: string,
     *     standing_policy_configured: bool,
     *     standing_policy_version: string|null,
     *     standing_is_official: bool,
     *     standing_indicator: string|null,
     *     standing_explanation: string
     * }
     */
    public function evaluateStanding(
        ?School $school,
        array $gradingConfig,
        ?float $cumulativeGwa,
        float $progressPercentage,
        int $failedSubjectsCount,
        int $deficienciesCount,
    ): array {
        $policy = $this->resolveStandingPolicy($school);

        if (! $policy['configured']) {
            return [
                'academic_standing' => 'Not Configured',
                'standing_policy_configured' => false,
                'standing_policy_version' => null,
                'standing_is_official' => false,
                'standing_indicator' => null,
                'standing_explanation' => 'No institutional academic standing policy is configured for this school; automated standing and honors labels are suppressed.',
            ];
        }

        $direction = (string) ($gradingConfig['direction'] ?? 'higher_is_better');
        $version = $policy['version'];

        if (
            $policy['probation_failed_subjects'] !== null
            && $failedSubjectsCount >= $policy['probation_failed_subjects']
        ) {
            return [
                'academic_standing' => $policy['labels']['probation'],
                'standing_policy_configured' => true,
                'standing_policy_version' => $version,
                'standing_is_official' => false,
                'standing_indicator' => 'probation',
                'standing_explanation' => sprintf(
                    'Indicator based on policy v%s: %d failed subject(s) meets or exceeds the probation threshold (%d). Final determination requires institutional review.',
                    $version,
                    $failedSubjectsCount,
                    $policy['probation_failed_subjects'],
                ),
            ];
        }

        if (
            $policy['warning_failed_subjects'] !== null
            && $failedSubjectsCount >= $policy['warning_failed_subjects']
        ) {
            return [
                'academic_standing' => $policy['labels']['warning'],
                'standing_policy_configured' => true,
                'standing_policy_version' => $version,
                'standing_is_official' => false,
                'standing_indicator' => 'warning',
                'standing_explanation' => sprintf(
                    'Indicator based on policy v%s: %d failed subject(s) meets or exceeds the warning threshold (%d). Final determination requires institutional review.',
                    $version,
                    $failedSubjectsCount,
                    $policy['warning_failed_subjects'],
                ),
            ];
        }

        if (
            $policy['graduating_progress_percentage'] !== null
            && $progressPercentage >= $policy['graduating_progress_percentage']
            && ($policy['graduating_max_deficiencies'] === null || $deficienciesCount <= $policy['graduating_max_deficiencies'])
        ) {
            return [
                'academic_standing' => $policy['labels']['graduating_candidate'],
                'standing_policy_configured' => true,
                'standing_policy_version' => $version,
                'standing_is_official' => false,
                'standing_indicator' => 'graduating_candidate',
                'standing_explanation' => sprintf(
                    'Indicator based on policy v%s: %.1f%% curriculum progress meets or exceeds %.1f%% with %d deficiency/deficiencies. Final clearance requires registrar review.',
                    $version,
                    $progressPercentage,
                    $policy['graduating_progress_percentage'],
                    $deficienciesCount,
                ),
            ];
        }

        if (
            $cumulativeGwa !== null
            && $policy['honors_gwa_threshold'] !== null
            && $failedSubjectsCount <= (int) $policy['honors_max_failed_subjects']
        ) {
            $policyDirectionCompatible = $policy['honors_scale_direction'] === null
                || $policy['honors_scale_direction'] === $direction;

            if ($policyDirectionCompatible) {
                $meetsHonors = $direction === 'lower_is_better'
                    ? $cumulativeGwa <= $policy['honors_gwa_threshold']
                    : $cumulativeGwa >= $policy['honors_gwa_threshold'];

                if ($meetsHonors) {
                    return [
                        'academic_standing' => $policy['labels']['honors_candidate'],
                        'standing_policy_configured' => true,
                        'standing_policy_version' => $version,
                        'standing_is_official' => false,
                        'standing_indicator' => 'honors_candidate',
                        'standing_explanation' => sprintf(
                            'Indicator based on policy v%s (%s scale): GWA %.2f meets the configured honors threshold (%.2f). Official honors require institutional verification.',
                            $version,
                            $direction,
                            $cumulativeGwa,
                            $policy['honors_gwa_threshold'],
                        ),
                    ];
                }
            }
        }

        return [
            'academic_standing' => $policy['labels']['good_standing'],
            'standing_policy_configured' => true,
            'standing_policy_version' => $version,
            'standing_is_official' => false,
            'standing_indicator' => 'good_standing',
            'standing_explanation' => sprintf(
                'Indicator based on policy v%s: no risk, warning, or honors thresholds were triggered. Final academic standing requires institutional review.',
                $version,
            ),
        ];
    }

    /**
     * Resolve per-school faculty at-risk alert thresholds. Falls back to documented
     * early-warning heuristic defaults when no school-specific policy is configured,
     * while exposing source metadata so callers distinguish heuristics from policy.
     *
     * @return array{
     *     configured: bool,
     *     source: 'school_policy'|'default_heuristic',
     *     version: string|null,
     *     attendance_enabled: bool,
     *     absence_medium_threshold: int|null,
     *     absence_high_threshold: int|null,
     *     late_medium_threshold: int|null,
     *     failing_components_high_threshold: int
     * }
     */
    public function resolveAtRiskPolicy(?School $school): array
    {
        $raw = is_array($school?->metadata)
            ? ($school->metadata['at_risk_alert_policy'] ?? null)
            : null;

        if (! is_array($raw)) {
            return [
                'configured' => false,
                'source' => 'default_heuristic',
                'version' => null,
                'attendance_enabled' => true,
                'absence_medium_threshold' => 3,
                'absence_high_threshold' => 5,
                'late_medium_threshold' => 4,
                'failing_components_high_threshold' => 2,
            ];
        }

        $attendanceEnabled = array_key_exists('attendance_enabled', $raw)
            ? (bool) $raw['attendance_enabled']
            : true;

        return [
            'configured' => true,
            'source' => 'school_policy',
            'version' => isset($raw['version']) && is_string($raw['version']) && mb_trim($raw['version']) !== ''
                ? mb_trim($raw['version'])
                : '1.0',
            'attendance_enabled' => $attendanceEnabled,
            'absence_medium_threshold' => $attendanceEnabled ? $this->nullableInt($raw['absence_medium_threshold'] ?? null) : null,
            'absence_high_threshold' => $attendanceEnabled ? $this->nullableInt($raw['absence_high_threshold'] ?? null) : null,
            'late_medium_threshold' => $attendanceEnabled ? $this->nullableInt($raw['late_medium_threshold'] ?? null) : null,
            'failing_components_high_threshold' => max(1, $this->nullableInt($raw['failing_components_high_threshold'] ?? null) ?? 2),
        ];
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int >= 0 ? $int : null;
    }

    private function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }
}
