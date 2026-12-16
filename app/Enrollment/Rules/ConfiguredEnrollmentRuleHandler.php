<?php

declare(strict_types=1);

namespace App\Enrollment\Rules;

use App\Contracts\Enrollment\EnrollmentOperatorSchemaProvider;
use App\Contracts\Enrollment\EnrollmentRuleHandler;
use App\Data\Enrollment\EnrollmentContext;
use App\Data\Enrollment\RuleResult;
use App\Enrollment\EnrollmentMinimumPayment;
use App\Models\ClassEnrollment;
use App\Models\EnrollmentRequirement;
use App\Models\StudentEnrollment;
use App\Models\SubjectEnrollment;
use App\Services\EnrollmentBillingService;
use App\Services\StudentHoldService;
use Carbon\CarbonImmutable;

final readonly class ConfiguredEnrollmentRuleHandler implements EnrollmentOperatorSchemaProvider, EnrollmentRuleHandler
{
    public function __construct(private string $handlerKey, private string $label, private string $category, private EnrollmentMinimumPayment $minimumPayments = new EnrollmentMinimumPayment) {}

    public function key(): string
    {
        return $this->handlerKey;
    }

    public function metadata(): array
    {
        return ['key' => $this->handlerKey, 'label' => $this->label, 'category' => $this->category];
    }

    public function configurationSchema(): array
    {
        return $this->operatorSchema();
    }

    public function operatorSchema(): array
    {
        $schema = match ($this->handlerKey) {
            'availability.channel' => $this->schema('Choose where enrollment is available.', [
                $this->field('allowed', 'Enrollment channels', 'multi_select', true, optionSource: 'enrollment_channels'),
            ]),
            'availability.date_window' => $this->schema('Set the optional opening and closing dates.', [
                $this->field('starts_at', 'Opens on', 'date'),
                $this->field('ends_at', 'Closes on', 'date'),
            ]),
            'eligibility.student_type' => $this->allowedSchema('Choose eligible student types.', 'Student types', 'student_types'),
            'eligibility.school' => $this->allowedSchema('Choose eligible schools.', 'Schools', 'schools'),
            'eligibility.program' => $this->allowedSchema('Choose eligible programs.', 'Programs', 'programs'),
            'eligibility.period' => $this->allowedSchema('Choose eligible academic periods.', 'Academic periods', 'periods'),
            'eligibility.year_level' => $this->allowedSchema('Choose eligible year levels.', 'Year levels', 'year_levels'),
            'eligibility.duplicate_enrollment' => $this->schema('Prevent a second enrollment in the same academic period.', []),
            'billing.minimum_payment' => $this->schema('Require a minimum payment before completion.', [
                $this->field('type', 'Minimum payment', 'select', true, [
                    ['value' => 'none', 'label' => 'No minimum'],
                    ['value' => 'fixed', 'label' => 'Fixed amount'],
                    ['value' => 'percentage', 'label' => 'Percentage of tuition'],
                ]),
                [
                    ...$this->field('value', 'Amount or percentage', 'number', true),
                    'min' => 0,
                    'visible_when' => ['field' => 'type', 'in' => ['fixed', 'percentage']],
                ],
            ]),
            default => $this->schema('Use a verified student record value for this requirement.', [
                $this->field('fact_key', 'Student record field', 'text', true),
                $this->field('expected', 'Required result', 'boolean'),
                $this->field('message', 'Message when not satisfied', 'text'),
            ]),
        };

        return [
            ...$schema,
            'what_it_does' => $schema['description'],
            'impact' => match ($this->category) {
                'availability' => 'Students who do not meet this setting cannot start enrollment through the affected channel or period.',
                'billing' => 'Students must satisfy this payment rule before the workflow can finish.',
                default => 'Students who do not meet this requirement are shown as blocked during simulation and enrollment.',
            },
            'example' => match ($this->handlerKey) {
                'availability.channel' => 'Allow public registration and administrator-assisted enrollment, but disable API enrollment.',
                'availability.date_window' => 'Open enrollment on May 1 and close it on June 15.',
                'eligibility.duplicate_enrollment' => 'Keep this enabled to prevent a student from enrolling twice in one term.',
                'billing.minimum_payment' => 'Require 20% of tuition before the final approval step.',
                default => 'Use a representative student in Test and publish to confirm this requirement.',
            },
            'docs_anchor' => 'enrollment-policies/availability-eligibility-documents',
            'fields' => collect($schema['fields'])->map(fn (array $field): array => [
                'description' => $this->fieldDescription((string) $field['key']),
                ...$field,
            ])->all(),
        ];
    }

    public function evaluate(EnrollmentContext $context, array $configuration): RuleResult
    {
        return match ($this->handlerKey) {
            'availability.channel' => $this->allowed($context->channel, $configuration['allowed'] ?? [], 'Enrollment channel is not available.'),
            'availability.date_window' => $this->dateWindow($configuration),
            'eligibility.student_type' => $this->allowed($context->studentType, $configuration['allowed'] ?? [], 'Student type is not eligible.'),
            'eligibility.school' => $this->allowed($context->schoolId, $configuration['allowed'] ?? [], 'School is not eligible.'),
            'eligibility.program' => $this->allowed($context->courseId, $configuration['allowed'] ?? [], 'Program is not eligible.'),
            'eligibility.period' => $this->period($context, $configuration),
            'eligibility.year_level' => $this->allowed($context->yearLevel, $configuration['allowed'] ?? [], 'Year level is not eligible.'),
            'eligibility.duplicate_enrollment' => $this->duplicateEnrollment($context),
            'billing.minimum_payment' => $this->minimumPayment($context, $configuration),
            default => $this->fact($context, $configuration),
        };
    }

    /** @param array<int, mixed> $allowed */
    private function allowed(mixed $actual, array $allowed, string $message): RuleResult
    {
        if ($allowed === [] || in_array($actual, $allowed, true) || in_array((string) $actual, array_map(strval(...), $allowed), true)) {
            return RuleResult::pass(['actual' => $actual]);
        }

        return RuleResult::fail($message, ['actual' => $actual, 'allowed' => $allowed]);
    }

    /** @param array<string, mixed> $configuration */
    private function dateWindow(array $configuration): RuleResult
    {
        $now = CarbonImmutable::now();
        $startsAt = isset($configuration['starts_at']) && $configuration['starts_at'] !== ''
            ? CarbonImmutable::parse((string) $configuration['starts_at'])
            : null;
        $rawEndsAt = isset($configuration['ends_at']) ? mb_trim((string) $configuration['ends_at']) : '';
        $endsAt = $rawEndsAt !== ''
            ? (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawEndsAt) === 1
                ? CarbonImmutable::parse($rawEndsAt)->endOfDay()
                : CarbonImmutable::parse($rawEndsAt))
            : null;

        if (($startsAt && $now->isBefore($startsAt)) || ($endsAt && $now->isAfter($endsAt))) {
            return RuleResult::fail('Enrollment is outside the configured date window.');
        }

        return RuleResult::pass();
    }

    /** @param array<string, mixed> $configuration */
    private function period(EnrollmentContext $context, array $configuration): RuleResult
    {
        $periods = $configuration['allowed'] ?? [];
        $current = $context->schoolYear.'|'.$context->semester;

        return $this->allowed($current, is_array($periods) ? $periods : [], 'Academic period is not eligible.');
    }

    private function duplicateEnrollment(EnrollmentContext $context): RuleResult
    {
        if (! $context->enrollment instanceof StudentEnrollment) {
            return RuleResult::pass();
        }

        $schoolYearVariants = $context->schoolYear !== null && mb_trim($context->schoolYear) !== ''
            ? StudentEnrollment::schoolYearVariants($context->schoolYear)
            : [];

        $query = $context->enrollment->newQuery()
            ->where('student_id', $context->enrollment->student_id)
            ->when(
                $schoolYearVariants !== [],
                fn ($q) => $q->whereIn('school_year', $schoolYearVariants),
                fn ($q) => $q->where('school_year', $context->schoolYear),
            )
            ->where('semester', $context->semester)
            ->where(static function ($active): void {
                $active->whereNull('terminal_outcome')
                    ->orWhereNotIn('terminal_outcome', ['cancelled', 'rejected']);
            });
        if ($context->enrollment->exists) {
            $query->whereKeyNot($context->enrollment->getKey());
        }
        $duplicateExists = $query->exists();

        return $duplicateExists
            ? RuleResult::fail('A matching enrollment already exists for this academic period.')
            : RuleResult::pass();
    }

    /** @param array<string, mixed> $configuration */
    private function minimumPayment(EnrollmentContext $context, array $configuration): RuleResult
    {
        if (! $context->enrollment?->exists) {
            return RuleResult::fail('Enrollment payment data is unavailable.');
        }

        return $this->minimumPayments->evaluate($context->enrollment, $configuration);
    }

    /** @param array<string, mixed> $configuration */
    private function fact(EnrollmentContext $context, array $configuration): RuleResult
    {
        $factKey = (string) ($configuration['fact_key'] ?? str_replace('.', '_', $this->handlerKey));
        $expected = $configuration['expected'] ?? true;

        // Authoritative server-record checks must take precedence over caller-supplied facts
        // whenever a persisted enrollment exists, preventing client-side fact spoofing.
        $recordResult = $this->evaluateFromServerRecords($context, $configuration);
        if ($recordResult instanceof RuleResult) {
            return $recordResult;
        }

        if (array_key_exists($factKey, $context->facts)) {
            return $context->facts[$factKey] === $expected
                ? RuleResult::pass(['fact' => $factKey])
                : RuleResult::fail((string) ($configuration['message'] ?? "Eligibility requirement [{$this->label}] was not satisfied."));
        }

        return RuleResult::fail("Required eligibility fact [{$factKey}] is unavailable.");
    }

    /** @param array<string, mixed> $configuration */
    private function evaluateFromServerRecords(EnrollmentContext $context, array $configuration): ?RuleResult
    {
        $enrollment = $context->enrollment;
        if (! $enrollment instanceof StudentEnrollment || ! $enrollment->exists) {
            return null;
        }

        return match ($this->handlerKey) {
            'eligibility.clearance' => $this->evaluateClearance($enrollment),
            'eligibility.documents' => $this->evaluateDocuments($enrollment),
            'eligibility.prerequisites' => app(EnrollmentPrerequisiteRule::class)->evaluate($context, [
                'accept_credited' => (bool) ($configuration['accept_credited'] ?? false),
            ]),
            'eligibility.grades' => $this->evaluateGrades($enrollment),
            'eligibility.outstanding_balance' => (new EnrollmentRecordLimitRule(
                'billing.maximum_other_assessment_balance',
                app(EnrollmentBillingService::class),
            ))->evaluate($context, ['maximum' => (float) ($configuration['maximum'] ?? $configuration['max_balance'] ?? 0)]),
            'eligibility.unit_limit' => (new EnrollmentRecordLimitRule(
                'academics.maximum_assigned_units',
                app(EnrollmentBillingService::class),
            ))->evaluate($context, ['maximum' => (float) ($configuration['maximum'] ?? $configuration['max_units'] ?? 24)]),
            'eligibility.class_capacity' => $this->evaluateClassCapacity($enrollment),
            'eligibility.schedule_conflict' => (new EnrollmentScheduleRule)->evaluate($context, [
                'minimum_gap_minutes' => (int) ($configuration['minimum_gap_minutes'] ?? 0),
                'missing_schedule' => (string) ($configuration['missing_schedule'] ?? 'allow'),
            ]),
            default => null,
        };
    }

    private function evaluateClearance(StudentEnrollment $enrollment): RuleResult
    {
        $blockingHolds = app(StudentHoldService::class)
            ->blockingEnrollmentHoldsForStudent((int) $enrollment->student_id);

        if ($blockingHolds->isNotEmpty()) {
            return RuleResult::fail('Student has active blocking holds preventing clearance.', [
                'blocking_hold_count' => $blockingHolds->count(),
                'source' => 'server_records',
            ]);
        }

        return RuleResult::pass(['source' => 'server_records']);
    }

    private function evaluateDocuments(StudentEnrollment $enrollment): RuleResult
    {
        $missing = $enrollment->requirements()
            ->where('is_required', true)
            ->whereNotIn('status', [EnrollmentRequirement::Verified, EnrollmentRequirement::Waived])
            ->pluck('label');

        if ($missing->isNotEmpty()) {
            return RuleResult::fail('Required enrollment documents are pending verification: '.$missing->join(', ').'.', [
                'missing_requirements' => $missing->all(),
                'source' => 'server_records',
            ]);
        }

        return RuleResult::pass(['source' => 'server_records']);
    }

    private function evaluateGrades(StudentEnrollment $enrollment): RuleResult
    {
        $completedScope = static fn ($query) => $query
            ->where('school_id', $enrollment->school_id)
            ->where('terminal_outcome', 'completed');

        $failedSubjectIds = SubjectEnrollment::query()
            ->where('student_id', $enrollment->student_id)
            ->where('enrollment_id', '!=', $enrollment->id)
            ->whereNotNull('subject_id')
            ->whereIn('grade_outcome', ['fail', 'failed', 'inc', 'incomplete'])
            ->whereHas('enrollment', $completedScope)
            ->pluck('subject_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($failedSubjectIds->isEmpty()) {
            return RuleResult::pass(['source' => 'server_records']);
        }

        // Retake-aware: exclude subjects the student subsequently passed in a completed term.
        $passedSubjectIds = SubjectEnrollment::query()
            ->where('student_id', $enrollment->student_id)
            ->where('enrollment_id', '!=', $enrollment->id)
            ->whereIn('subject_id', $failedSubjectIds->all())
            ->whereIn('grade_outcome', ['pass', 'passed'])
            ->whereHas('enrollment', $completedScope)
            ->pluck('subject_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->all();

        $unresolvedFailed = $failedSubjectIds->reject(
            static fn (int $subjectId): bool => in_array($subjectId, $passedSubjectIds, true),
        );

        return $unresolvedFailed->isEmpty()
            ? RuleResult::pass(['source' => 'server_records'])
            : RuleResult::fail('Student has unresolved failing or incomplete grades from prior terms.', [
                'failed_count' => $unresolvedFailed->count(),
                'source' => 'server_records',
            ]);
    }

    private function evaluateClassCapacity(StudentEnrollment $enrollment): RuleResult
    {
        $assigned = $enrollment->subjectsEnrolled()->with('class')->whereNotNull('class_id')->get();
        foreach ($assigned as $row) {
            $class = $row->class;
            if (! $class || (int) $class->maximum_slots <= 0) {
                continue;
            }

            $enrolledCount = ClassEnrollment::query()
                ->where('class_id', $class->id)
                ->where('status', true)
                ->count();

            $alreadyInClass = ClassEnrollment::query()
                ->where('class_id', $class->id)
                ->where('student_id', $enrollment->student_id)
                ->where('status', true)
                ->exists();

            if (! $alreadyInClass && $enrolledCount >= (int) $class->maximum_slots) {
                return RuleResult::fail("Class section [{$class->section}] has no available seats.", [
                    'class_id' => $class->id,
                    'source' => 'server_records',
                ]);
            }
        }

        return RuleResult::pass(['source' => 'server_records']);
    }

    /** @param array<int, array<string, mixed>> $fields @return array{description:string, fields:array<int, array<string, mixed>>} */
    private function schema(string $description, array $fields): array
    {
        return ['description' => $description, 'fields' => $fields];
    }

    /** @return array{description:string, fields:array<int, array<string, mixed>>} */
    private function allowedSchema(string $description, string $label, string $optionSource): array
    {
        return $this->schema($description, [
            $this->field('allowed', $label, 'multi_select', true, optionSource: $optionSource),
        ]);
    }

    /** @param array<int, array{value:string,label:string}> $options @return array<string, mixed> */
    private function field(
        string $key,
        string $label,
        string $control,
        bool $required = false,
        array $options = [],
        ?string $optionSource = null,
    ): array {
        return array_filter([
            'key' => $key,
            'label' => $label,
            'control' => $control,
            'required' => $required,
            'options' => $options,
            'option_source' => $optionSource,
        ], fn (mixed $value): bool => ! in_array($value, [null, [], false], true));
    }

    private function fieldDescription(string $key): string
    {
        return match ($key) {
            'allowed' => 'Select every option that should be accepted. An empty selection allows every option.',
            'starts_at' => 'Students cannot start before this date. Leave blank to open immediately.',
            'ends_at' => 'Students cannot start after this date. Leave blank for no closing date.',
            'type' => 'Choose whether the payment gate is disabled, a fixed amount, or a percentage.',
            'value' => 'Enter the amount or percentage required by the selected payment gate.',
            'fact_key' => 'Advanced: the verified student-record fact used by this requirement.',
            'expected' => 'Choose the result the student record must contain.',
            'message' => 'Explain what the student or staff member needs to correct.',
            default => 'Configure this value for students matched by the policy scope.',
        };
    }
}
