<?php

declare(strict_types=1);

namespace App\Learning;

use App\Enums\ClassGradingScoreMode;
use App\Enums\ClassPostPublicationStatus;
use App\Enums\ClassPostType;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassGradingCategory;
use App\Models\ClassGradingConfig;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\GradeEvaluationService;
use App\Services\GradingSystemService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class ClassGradingService
{
    private const array TERM_COLUMN_MAP = [
        'prelim' => 'prelim_grade',
        'midterm' => 'midterm_grade',
        'final' => 'finals_grade',
        'finals' => 'finals_grade',
    ];

    public function __construct(
        private readonly GradingSystemService $gradingSystem,
        private readonly GradeEvaluationService $gradeEvaluation,
        private readonly SubmissionService $submissionService,
    ) {}

    /**
     * @return array<string, array{label: string, categories: list<array{key: string, label: string, weight: float}>}>
     */
    public static function presets(): array
    {
        return [
            'deped_shs' => [
                'label' => 'DepEd SHS (WW / PT / QA)',
                'categories' => [
                    ['key' => 'written_work', 'label' => 'Written Work', 'weight' => 25.0],
                    ['key' => 'performance_task', 'label' => 'Performance Task', 'weight' => 50.0],
                    ['key' => 'quarterly_assessment', 'label' => 'Quarterly Assessment', 'weight' => 25.0],
                ],
            ],
            'college_standard' => [
                'label' => 'College Standard (Quizzes / Labs / Exams)',
                'categories' => [
                    ['key' => 'quizzes', 'label' => 'Quizzes', 'weight' => 20.0],
                    ['key' => 'activities_labs', 'label' => 'Activities / Labs', 'weight' => 30.0],
                    ['key' => 'major_exams', 'label' => 'Major Exams', 'weight' => 50.0],
                ],
            ],
            'custom' => [
                'label' => 'Custom Categories',
                'categories' => [
                    ['key' => 'coursework', 'label' => 'Coursework', 'weight' => 50.0],
                    ['key' => 'assessments', 'label' => 'Assessments', 'weight' => 50.0],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSetup(Classes $class, bool $createIfMissing = true): array
    {
        $config = ClassGradingConfig::query()->where('class_id', $class->id)->first();
        $categories = ClassGradingCategory::query()
            ->where('class_id', $class->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($createIfMissing && (! $config instanceof ClassGradingConfig || $categories->isEmpty())) {
            DB::transaction(function () use ($class, &$config, &$categories): void {
                $defaultPreset = $class->isShs() ? 'deped_shs' : 'college_standard';
                if (! $config instanceof ClassGradingConfig) {
                    $config = ClassGradingConfig::query()->firstOrCreate(
                        ['class_id' => $class->id],
                        [
                            'preset_key' => $defaultPreset,
                            'score_entry_mode' => ClassGradingScoreMode::RawPoints->value,
                            'transmutation_enabled' => $class->isShs(),
                            'drop_lowest_enabled' => false,
                            'treat_missing_as_zero' => false,
                            'allow_excused' => true,
                        ],
                    );
                }

                if ($categories->isEmpty()) {
                    $presetCategories = self::presets()[$defaultPreset]['categories'];
                    foreach ($presetCategories as $index => $cat) {
                        ClassGradingCategory::query()->firstOrCreate(
                            [
                                'class_id' => $class->id,
                                'key' => $cat['key'],
                            ],
                            [
                                'label' => $cat['label'],
                                'weight' => $cat['weight'],
                                'drop_lowest_count' => 0,
                                'sort_order' => $index,
                            ],
                        );
                    }

                    $categories = ClassGradingCategory::query()
                        ->where('class_id', $class->id)
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->get();
                }
            });
        }

        $scoreEntryMode = $config?->score_entry_mode instanceof ClassGradingScoreMode
            ? $config->score_entry_mode->value
            : (string) ($config?->score_entry_mode ?? ClassGradingScoreMode::RawPoints->value);

        return [
            'class_id' => (int) $class->id,
            'preset_key' => $config?->preset_key ?? ($class->isShs() ? 'deped_shs' : 'college_standard'),
            'score_entry_mode' => $scoreEntryMode,
            'transmutation_enabled' => (bool) ($config?->transmutation_enabled ?? false),
            'transmutation_table' => $config?->transmutation_table,
            'drop_lowest_enabled' => (bool) ($config?->drop_lowest_enabled ?? false),
            'treat_missing_as_zero' => (bool) ($config?->treat_missing_as_zero ?? false),
            'allow_excused' => (bool) ($config?->allow_excused ?? true),
            'categories' => $categories->map(static fn (ClassGradingCategory $category): array => [
                'id' => (int) $category->id,
                'key' => (string) $category->key,
                'label' => (string) $category->label,
                'weight' => round((float) $category->weight, 2),
                'drop_lowest_count' => (int) $category->drop_lowest_count,
                'sort_order' => (int) $category->sort_order,
            ])->values()->all(),
            'presets' => self::presets(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateSetup(Classes $class, array $data, ?User $actor = null): array
    {
        $rawCategories = $data['categories'] ?? [];
        if (! is_array($rawCategories) || $rawCategories === []) {
            throw ValidationException::withMessages([
                'categories' => 'At least one grading category is required.',
            ]);
        }

        $normalizedCategories = [];
        $seenKeys = [];
        $weightSum = 0.0;

        foreach (array_values($rawCategories) as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $label = mb_trim((string) ($item['label'] ?? ''));
            $rawKey = mb_trim((string) ($item['key'] ?? ''));
            $key = $rawKey !== ''
                ? mb_strtolower(preg_replace('/[^a-zA-Z0-9_]+/', '_', $rawKey) ?: '')
                : mb_strtolower(preg_replace('/[^a-zA-Z0-9_]+/', '_', $label) ?: "category_{$index}");
            $key = mb_trim($key, '_');
            if ($key === '') {
                $key = "category_{$index}";
            }

            if ($label === '') {
                throw ValidationException::withMessages([
                    "categories.{$index}.label" => 'Each grading category requires a label.',
                ]);
            }

            if (in_array($key, $seenKeys, true)) {
                throw ValidationException::withMessages([
                    "categories.{$index}.key" => "Duplicate category key '{$key}'.",
                ]);
            }
            $seenKeys[] = $key;

            $weight = is_numeric($item['weight'] ?? null) ? round((float) $item['weight'], 2) : -1.0;
            if ($weight < 0.0 || $weight > 100.0) {
                throw ValidationException::withMessages([
                    "categories.{$index}.weight" => 'Category weight must be between 0 and 100.',
                ]);
            }

            $weightSum += $weight;
            $normalizedCategories[] = [
                'id' => isset($item['id']) && is_numeric($item['id']) ? (int) $item['id'] : null,
                'key' => mb_substr($key, 0, 50),
                'label' => mb_substr($label, 0, 100),
                'weight' => $weight,
                'drop_lowest_count' => isset($item['drop_lowest_count']) && is_numeric($item['drop_lowest_count'])
                    ? max(0, (int) $item['drop_lowest_count'])
                    : 0,
                'sort_order' => isset($item['sort_order']) && is_numeric($item['sort_order'])
                    ? max(0, (int) $item['sort_order'])
                    : $index,
            ];
        }

        if (abs($weightSum - 100.0) > 0.001) {
            throw ValidationException::withMessages([
                'categories' => 'Category weights must total 100%.',
            ]);
        }

        $scoreEntryMode = in_array($data['score_entry_mode'] ?? null, ClassGradingScoreMode::values(), true)
            ? (string) $data['score_entry_mode']
            : null;

        $presetKey = in_array($data['preset_key'] ?? null, ['deped_shs', 'college_standard', 'custom'], true)
            ? (string) $data['preset_key']
            : 'custom';

        DB::transaction(function () use ($class, $data, $actor, $normalizedCategories, $scoreEntryMode, $presetKey): void {
            Classes::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();
            $currentConfig = ClassGradingConfig::query()->where('class_id', $class->id)->lockForUpdate()->first();
            $previousMode = $currentConfig?->score_entry_mode?->value ?? ClassGradingScoreMode::RawPoints->value;
            $effectiveMode = $scoreEntryMode ?? $previousMode;

            if ($effectiveMode !== $previousMode) {
                $scoredPosts = ClassPost::query()
                    ->where('class_id', $class->id)
                    ->whereHas('submissions', static fn ($query) => $query->whereNotNull('points'))
                    ->limit(5)
                    ->pluck('title');

                if ($scoredPosts->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'score_entry_mode' => 'Score entry mode cannot be changed while scored classwork exists: '.$scoredPosts->implode(', ').'.',
                    ]);
                }
            }

            ClassGradingConfig::query()->updateOrCreate(
                ['class_id' => $class->id],
                [
                    'preset_key' => $presetKey,
                    'score_entry_mode' => $effectiveMode,
                    'transmutation_enabled' => (bool) ($data['transmutation_enabled'] ?? false),
                    'transmutation_table' => is_array($data['transmutation_table'] ?? null)
                        ? $data['transmutation_table']
                        : null,
                    'drop_lowest_enabled' => (bool) ($data['drop_lowest_enabled'] ?? false),
                    'treat_missing_as_zero' => (bool) ($data['treat_missing_as_zero'] ?? false),
                    'allow_excused' => (bool) ($data['allow_excused'] ?? true),
                    'updated_by' => $actor?->id,
                ],
            );

            $existingCategories = ClassGradingCategory::query()
                ->where('class_id', $class->id)
                ->get();

            $byId = $existingCategories->keyBy('id');
            $byKey = $existingCategories->keyBy('key');
            $retainedIds = [];

            foreach ($normalizedCategories as $catData) {
                $target = ($catData['id'] !== null ? $byId->get($catData['id']) : null)
                    ?? $byKey->get($catData['key']);

                if ($target instanceof ClassGradingCategory) {
                    if (in_array((int) $target->id, $retainedIds, true)) {
                        throw ValidationException::withMessages([
                            'categories' => 'Each grading category may only be configured once.',
                        ]);
                    }

                    $target->update([
                        'key' => $catData['key'],
                        'label' => $catData['label'],
                        'weight' => $catData['weight'],
                        'drop_lowest_count' => $catData['drop_lowest_count'],
                        'sort_order' => $catData['sort_order'],
                    ]);
                    $retainedIds[] = (int) $target->id;
                } else {
                    $created = ClassGradingCategory::query()->create([
                        'class_id' => $class->id,
                        'key' => $catData['key'],
                        'label' => $catData['label'],
                        'weight' => $catData['weight'],
                        'drop_lowest_count' => $catData['drop_lowest_count'],
                        'sort_order' => $catData['sort_order'],
                    ]);
                    $retainedIds[] = (int) $created->id;
                }
            }

            ClassGradingCategory::query()
                ->where('class_id', $class->id)
                ->whereNotIn('id', $retainedIds)
                ->get()->each(fn (ClassGradingCategory $category) => $category->delete());
        });

        return $this->getSetup($class);
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    public function normalizeSubmissionToPercentage(
        float $points,
        ClassPost $post,
        string $scoreEntryMode,
        array $policy,
    ): ?float {
        if ($scoreEntryMode === ClassGradingScoreMode::RawPoints->value) {
            if ($post->total_points === null || (float) $post->total_points <= 0.0) {
                return null;
            }

            $pct = ($points / (float) $post->total_points) * 100.0;

            return max(0.0, min(100.0, $pct));
        }

        if ($scoreEntryMode === ClassGradingScoreMode::Percentage->value) {
            if ($post->total_points !== null && (float) $post->total_points <= 0.0) {
                return null;
            }

            return max(0.0, min(100.0, $points));
        }

        if ($scoreEntryMode === ClassGradingScoreMode::SchoolScale->value) {
            if ($post->total_points !== null && (float) $post->total_points <= 0.0) {
                return null;
            }

            if (($policy['input_type'] ?? 'numeric') === 'symbol') {
                return max(0.0, min(100.0, $points));
            }

            [$min, $max, $passing, $direction] = $this->numericScaleBounds($policy);
            if ($direction === 'lower_is_better') {
                $pct = $points <= $passing
                    ? 75.0 + (($passing - $points) / max(0.0001, $passing - $min)) * 25.0
                    : 75.0 - (($points - $passing) / max(0.0001, $max - $passing)) * 75.0;
            } else {
                $pct = $points >= $passing
                    ? 75.0 + (($points - $passing) / max(0.0001, $max - $passing)) * 25.0
                    : 75.0 - (($passing - $points) / max(0.0001, $passing - $min)) * 75.0;
            }

            return max(0.0, min(100.0, $pct));
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $table
     */
    public function transmutePercentage(float $percentage, ?array $table = null): float
    {
        $clamped = max(0.0, min(100.0, $percentage));

        if (is_array($table) && $table !== []) {
            $sorted = collect($table)
                ->filter(static fn (mixed $row): bool => is_array($row) && is_numeric($row['min_raw'] ?? null) && is_numeric($row['transmuted'] ?? null))
                ->sortByDesc(static fn (array $row): float => (float) $row['min_raw'])
                ->values();

            foreach ($sorted as $row) {
                if ($clamped >= (float) $row['min_raw']) {
                    return max(0.0, min(100.0, (float) $row['transmuted']));
                }
            }
        }

        // Default DepEd-style linear floor transmutation: 60% raw -> 75% transmuted
        $transmuted = $clamped >= 60.0
            ? 75.0 + (($clamped - 60.0) / 40.0) * 25.0
            : 60.0 + ($clamped / 60.0) * 15.0;

        return max(0.0, min(100.0, $transmuted));
    }

    /**
     * Shared 0-100% -> School Policy Scale conversion (SPEC §4.2).
     *
     * @param  array<string, mixed>  $policy
     * @return array{numeric_grade: float|null, symbol: string|null, outcome: string, quality_points: float|null, equivalent_percentage: float|null, band: array<string, mixed>|null}
     */
    public function percentageToPolicyScale(float $percentage, array $policy): array
    {
        $clampedPct = max(0.0, min(100.0, $percentage));
        $inputType = (string) ($policy['input_type'] ?? 'numeric');
        $bands = collect($policy['bands'] ?? []);
        $sourcePctPassing = 75.0;

        if ($inputType === 'symbol') {
            $orderedBands = $bands->sortBy(static fn (array $b): int => (int) ($b['sort_order'] ?? 0))->values();
            $passBands = $orderedBands->filter(static fn (array $b): bool => ($b['outcome'] ?? null) === 'pass')->values();
            $failBands = $orderedBands->filter(static fn (array $b): bool => ($b['outcome'] ?? null) === 'fail')->values();

            if ($clampedPct < $sourcePctPassing) {
                $targetBand = $failBands->first() ?? $orderedBands->last();
            } else {
                $n = $passBands->count();
                if ($n > 0) {
                    $idx = min($n - 1, max(0, (int) floor(((100.0 - $clampedPct) / 25.0) * $n)));
                    $targetBand = $passBands->get($idx);
                } else {
                    $targetBand = $orderedBands->first();
                }
            }

            $symbol = is_array($targetBand) ? ($targetBand['symbol'] ?? null) : null;

            return $this->gradeEvaluation->evaluate($symbol, $policy);
        }

        [$numericMin, $numericMax, $targetPassing, $direction] = $this->numericScaleBounds($policy);

        $isPass = $clampedPct >= $sourcePctPassing;
        if ($direction === 'higher_is_better') {
            $val = $isPass
                ? $targetPassing + (($clampedPct - $sourcePctPassing) / 25.0) * ($numericMax - $targetPassing)
                : $targetPassing - (($sourcePctPassing - $clampedPct) / 75.0) * ($targetPassing - $numericMin);
        } else {
            $val = $isPass
                ? $targetPassing - (($clampedPct - $sourcePctPassing) / 25.0) * ($targetPassing - $numericMin)
                : $targetPassing + (($sourcePctPassing - $clampedPct) / 75.0) * ($numericMax - $targetPassing);
        }

        $clampedVal = max(min($numericMin, $numericMax), min(max($numericMin, $numericMax), $val));

        return $this->gradeEvaluation->evaluate($clampedVal, $policy);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildGradebook(Classes $class, ?string $termPeriodKey = null): array
    {
        $setup = $this->getSetup($class);
        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $this->gradingSystem->getConfig($school);

        $normalizedTerm = $termPeriodKey !== null && mb_trim($termPeriodKey) !== ''
            ? mb_trim($termPeriodKey)
            : null;

        $posts = $this->resolveEligiblePosts($class, $normalizedTerm);
        $postIds = $posts->pluck('id')->all();

        $enrollmentsQuery = ClassEnrollment::query()
            ->where('class_id', $class->id)
            ->with('student')
            ->tap(static fn ($q) => ClassEnrollment::applyActiveSeatFilter($q));
        $enrollments = $enrollmentsQuery->get()
            ->sortBy(static fn (ClassEnrollment $e): string => mb_strtolower((string) ($e->student?->last_name ?? '').' '.($e->student?->first_name ?? '')))
            ->values();

        $submissions = $postIds !== []
            ? ClassPostSubmission::query()
                ->whereIn('class_post_id', $postIds)
                ->get()
            : collect();

        $submissionsByPostAndStudent = [];
        $gradedPostIds = [];
        foreach ($submissions as $submission) {
            $submissionsByPostAndStudent[(int) $submission->class_post_id][(int) $submission->student_id] = $submission;
            if ($submission->status === 'graded' || $submission->points !== null) {
                $gradedPostIds[(int) $submission->class_post_id] = true;
            }
        }

        $postsByCategory = $posts->groupBy('grading_category_id');
        $categories = collect($setup['categories']);
        $scoreEntryMode = (string) $setup['score_entry_mode'];
        $dropLowestEnabled = (bool) $setup['drop_lowest_enabled'];
        $treatMissingAsZero = (bool) $setup['treat_missing_as_zero'];
        $allowExcused = (bool) $setup['allow_excused'];
        $transmutationEnabled = (bool) $setup['transmutation_enabled'];
        $transmutationTable = is_array($setup['transmutation_table'] ?? null) ? $setup['transmutation_table'] : null;

        $postDueStatus = [];
        foreach ($posts as $post) {
            $effectiveDueAt = $this->submissionService->resolveEffectiveDueAt($post);
            $postDueStatus[(int) $post->id] = $effectiveDueAt !== null && now()->greaterThan($effectiveDueAt);
        }

        $isSymbolic = ($policy['input_type'] ?? 'numeric') === 'symbol';
        $studentsPayload = [];
        foreach ($enrollments as $enrollment) {
            $student = $enrollment->student;
            $studentId = (int) $enrollment->student_id;

            $cells = [];
            $categoryAverages = [];
            $enteredCatWeights = 0.0;
            $weightedCatSum = 0.0;

            foreach ($posts as $post) {
                if (! $this->isEnrollmentInPostAudience($post, $enrollment)) {
                    continue;
                }

                $sub = $submissionsByPostAndStudent[(int) $post->id][$studentId] ?? null;
                $isPastOrGraded = ($postDueStatus[(int) $post->id] ?? false) || isset($gradedPostIds[(int) $post->id]);

                $status = 'assigned';
                if ($sub instanceof ClassPostSubmission) {
                    if ($sub->is_excused) {
                        $status = 'excused';
                    } elseif ($sub->status === 'graded' || $sub->points !== null) {
                        $status = 'graded';
                    } elseif ($sub->status === 'submitted') {
                        $status = $sub->is_late ? 'late' : 'submitted';
                    } elseif ($sub->status === 'unsubmitted') {
                        $status = $isPastOrGraded ? 'missing' : 'assigned';
                    }
                } elseif ($isPastOrGraded) {
                    $status = 'missing';
                }

                $percentage = null;
                if ($sub instanceof ClassPostSubmission && $sub->points !== null && ! $sub->is_excused) {
                    $percentage = $this->normalizeSubmissionToPercentage((float) $sub->points, $post, $scoreEntryMode, $policy);
                }

                $cells[(string) $post->id] = [
                    'submission_id' => $sub?->id,
                    'status' => $status,
                    'points' => $sub?->points,
                    'percentage' => $percentage !== null ? round($percentage, 2) : null,
                    'is_late' => (bool) ($sub?->is_late ?? false),
                    'is_excused' => (bool) ($sub?->is_excused ?? false),
                ];
            }

            foreach ($categories as $category) {
                $catId = (int) $category['id'];
                $catWeight = (float) $category['weight'];
                $catDropCount = (int) ($category['drop_lowest_count'] ?? 0);
                /** @var Collection<int, ClassPost> $catPosts */
                $catPosts = $postsByCategory->get($catId, collect());

                $scores = [];
                foreach ($catPosts as $post) {
                    if (! $this->isPostEligibleForWeightedScore($post, $scoreEntryMode)) {
                        continue;
                    }

                    if (! $this->isEnrollmentInPostAudience($post, $enrollment)) {
                        continue;
                    }

                    /** @var ClassPostSubmission|null $sub */
                    $sub = $submissionsByPostAndStudent[(int) $post->id][$studentId] ?? null;

                    if ($allowExcused && $sub instanceof ClassPostSubmission && $sub->is_excused) {
                        continue;
                    }

                    if ($sub instanceof ClassPostSubmission
                        && in_array($sub->status, ['submitted', 'graded', 'returned'], true)
                        && $sub->points !== null
                    ) {
                        $pct = $this->normalizeSubmissionToPercentage((float) $sub->points, $post, $scoreEntryMode, $policy);
                        if ($pct !== null) {
                            $scores[] = $pct;
                        }
                    } elseif ($treatMissingAsZero && ($postDueStatus[(int) $post->id] ?? false)) {
                        $isUnfulfilled = ! $sub instanceof ClassPostSubmission || $sub->status === 'unsubmitted';
                        if ($isUnfulfilled) {
                            $scores[] = 0.0;
                        }
                    }
                }

                if ($dropLowestEnabled && $catDropCount > 0 && count($scores) > $catDropCount) {
                    sort($scores, SORT_NUMERIC);
                    $scores = array_slice($scores, $catDropCount);
                }

                if ($scores !== []) {
                    $catAvg = array_sum($scores) / count($scores);
                    $categoryAverages[(string) $catId] = round($catAvg, 2);
                    $enteredCatWeights += $catWeight;
                    $weightedCatSum += $catAvg * $catWeight;
                } else {
                    $categoryAverages[(string) $catId] = null;
                }
            }

            $overallPct = $enteredCatWeights > 0.0
                ? round($weightedCatSum / $enteredCatWeights, 4)
                : null;

            $transmutedPct = $overallPct !== null
                ? ($transmutationEnabled
                    ? round($this->transmutePercentage($overallPct, $transmutationTable), 4)
                    : $overallPct)
                : null;

            $scaled = $transmutedPct !== null
                ? $this->percentageToPolicyScale($transmutedPct, $policy)
                : [
                    'numeric_grade' => null,
                    'symbol' => null,
                    'outcome' => 'incomplete',
                    'quality_points' => null,
                ];

            $studentsPayload[] = [
                'enrollment_id' => (int) $enrollment->id,
                'student_id' => $studentId,
                'student_number' => $student?->student_id !== null ? (string) $student->student_id : null,
                'student_name' => $student?->full_name ?? "Student #{$studentId}",
                'is_finalized' => (bool) $enrollment->is_grades_finalized,
                'is_verified' => (bool) $enrollment->is_grades_verified,
                'is_locked' => $enrollment->isGradeLocked(),
                'cells' => $cells,
                'category_averages' => $categoryAverages,
                'overall_percentage' => $overallPct !== null ? round($overallPct, 2) : null,
                'transmuted_percentage' => $transmutedPct !== null ? round($transmutedPct, 2) : null,
                'proposed_grade' => $isSymbolic ? null : $scaled['numeric_grade'],
                'proposed_symbol' => $isSymbolic ? $scaled['symbol'] : null,
                'proposed_outcome' => $scaled['outcome'],
                'proposed_quality_points' => $scaled['quality_points'],
            ];
        }

        return [
            'setup' => $setup,
            'grading_policy' => $policy,
            'is_shs' => $class->isShs(),
            'term_period_key' => $normalizedTerm,
            'posts' => $posts->map(static fn (ClassPost $post): array => [
                'id' => (int) $post->id,
                'title' => (string) $post->title,
                'type' => $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type,
                'total_points' => $post->total_points,
                'grading_category_id' => $post->grading_category_id !== null ? (int) $post->grading_category_id : null,
                'term_period_key' => $post->term_period_key,
                'due_at' => $post->due_at?->toIso8601String(),
            ])->values()->all(),
            'students' => $studentsPayload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function studentClassworkGrades(Classes $class, Student $student): array
    {
        $gradebook = $this->buildGradebook($class);
        $studentRow = collect($gradebook['students'])->firstWhere('student_id', (int) $student->id);
        $categoriesById = collect($gradebook['setup']['categories'])->keyBy('id');

        $items = collect($gradebook['posts'])->filter(static fn (array $post): bool => isset($studentRow['cells'][(string) $post['id']]))
            ->map(static function (array $post) use ($studentRow, $categoriesById): array {
                $cell = $studentRow['cells'][(string) $post['id']] ?? null;
                $category = $post['grading_category_id'] !== null ? $categoriesById->get((int) $post['grading_category_id']) : null;

                return [
                    'post_id' => $post['id'],
                    'title' => $post['title'],
                    'type' => $post['type'],
                    'total_points' => $post['total_points'],
                    'grading_category_id' => $post['grading_category_id'],
                    'grading_category_label' => $category['label'] ?? null,
                    'term_period_key' => $post['term_period_key'],
                    'status' => $cell['status'] ?? 'assigned',
                    'points' => $cell['points'] ?? null,
                    'percentage' => $cell['percentage'] ?? null,
                    'is_late' => (bool) ($cell['is_late'] ?? false),
                    'is_excused' => (bool) ($cell['is_excused'] ?? false),
                ];
            })->values()->all();

        $categorySummary = collect($gradebook['setup']['categories'])->map(static function (array $cat) use ($studentRow): array {
            return [
                'id' => $cat['id'],
                'key' => $cat['key'],
                'label' => $cat['label'],
                'weight' => $cat['weight'],
                'average_percentage' => $studentRow['category_averages'][(string) $cat['id']] ?? null,
            ];
        })->values()->all();

        $isSymbolic = ($gradebook['grading_policy']['input_type'] ?? 'numeric') === 'symbol';

        return [
            'score_entry_mode' => $gradebook['setup']['score_entry_mode'],
            'transmutation_enabled' => (bool) ($gradebook['setup']['transmutation_enabled'] ?? false),
            'overall_percentage' => $studentRow['overall_percentage'] ?? null,
            'transmuted_percentage' => $studentRow['transmuted_percentage'] ?? null,
            'proposed_grade' => $isSymbolic ? null : ($studentRow['proposed_grade'] ?? null),
            'proposed_symbol' => $isSymbolic ? ($studentRow['proposed_symbol'] ?? null) : null,
            'proposed_outcome' => $studentRow['proposed_outcome'] ?? null,
            'categories' => $categorySummary,
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function previewSync(Classes $class, string $termPeriodKey): array
    {
        $termKey = mb_trim($termPeriodKey);
        if ($termKey === '') {
            throw ValidationException::withMessages([
                'term_period_key' => 'A term period key is required.',
            ]);
        }

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $this->gradingSystem->getConfig($school);
        $isSymbolic = ($policy['input_type'] ?? 'numeric') === 'symbol';
        $isShs = $class->isShs();

        $gradebook = $this->buildGradebook($class, $termKey === 'overall' ? null : $termKey);

        $componentLabel = collect($policy['components'] ?? [])->firstWhere('key', $termKey)['label']
            ?? ($termKey === 'overall' ? 'Overall Grade' : ucfirst($termKey));

        $enrollmentIds = collect($gradebook['students'])->pluck('enrollment_id')->all();
        $enrollments = $enrollmentIds !== []
            ? ClassEnrollment::query()->whereIn('id', $enrollmentIds)->get()->keyBy('id')
            : collect();

        $rows = [];
        $willUpdateCount = 0;
        $skippedLockedCount = 0;
        $unchangedCount = 0;

        foreach ($gradebook['students'] as $row) {
            /** @var ClassEnrollment|null $enrollment */
            $enrollment = $enrollments->get($row['enrollment_id']);
            if (! $enrollment instanceof ClassEnrollment) {
                continue;
            }

            $currentScore = $this->resolveCurrentTermValue($enrollment, $termKey, $isSymbolic);
            $proposedScore = $isSymbolic ? null : $row['proposed_grade'];
            $proposedSymbol = $isSymbolic ? $row['proposed_symbol'] : null;
            $proposedOutcome = $row['proposed_outcome'];

            $skipReason = null;
            $willUpdate = false;

            if ($isShs) {
                $skipReason = 'shs_lis_managed';
            } elseif ($enrollment->is_grades_finalized) {
                $skipReason = 'finalized';
                $skippedLockedCount++;
            } elseif ($enrollment->is_grades_verified) {
                $skipReason = 'verified';
                $skippedLockedCount++;
            } elseif ($isSymbolic ? ($proposedSymbol === null) : ($proposedScore === null)) {
                $skipReason = 'no_classwork_scores';
            } elseif ($isSymbolic
                ? ($currentScore !== null && mb_strtoupper((string) $currentScore) === mb_strtoupper((string) $proposedSymbol))
                : ($currentScore !== null && abs((float) $currentScore - (float) $proposedScore) < 0.0001)
            ) {
                $skipReason = 'unchanged';
                $unchangedCount++;
            } else {
                $willUpdate = true;
                $willUpdateCount++;
            }

            $delta = (! $isSymbolic && $currentScore !== null && $proposedScore !== null)
                ? round((float) $proposedScore - (float) $currentScore, 4)
                : null;

            $rows[] = [
                'enrollment_id' => $row['enrollment_id'],
                'student_id' => $row['student_number'] ?? (string) $row['student_id'],
                'student_name' => $row['student_name'],
                'current_term_score' => $currentScore,
                'proposed_term_score' => $proposedScore,
                'proposed_symbol' => $proposedSymbol,
                'proposed_outcome' => $proposedOutcome,
                'delta' => $delta,
                'is_finalized' => (bool) $enrollment->is_grades_finalized,
                'is_verified' => (bool) $enrollment->is_grades_verified,
                'will_update' => $willUpdate,
                'skip_reason' => $skipReason,
            ];
        }

        return [
            'term_period_key' => $termKey,
            'term_label' => $componentLabel,
            'is_shs' => $isShs,
            'can_sync' => ! $isShs && $willUpdateCount > 0,
            'rows' => $rows,
            'summary' => [
                'total' => count($rows),
                'will_update' => $willUpdateCount,
                'skipped_locked' => $skippedLockedCount,
                'unchanged' => $unchangedCount,
            ],
        ];
    }

    /**
     * @param  array<int, int|string>|null  $enrollmentIds
     * @return array<string, mixed>
     */
    public function syncToOfficial(
        Classes $class,
        string $termPeriodKey,
        ?array $enrollmentIds = null,
        ?User $actor = null,
    ): array {
        if ($class->isShs()) {
            throw new AccessDeniedHttpException(
                'Official SHS term grades are managed through LIS; use the Classwork Gradebook for formative tracking and export.'
            );
        }

        $termKey = mb_trim($termPeriodKey);
        if ($termKey === '') {
            throw ValidationException::withMessages([
                'term_period_key' => 'A term period key is required.',
            ]);
        }

        $school = $class->school_id ? School::query()->find($class->school_id) : null;
        $policy = $this->gradingSystem->ensureConfig($school);
        $isSymbolic = ($policy['input_type'] ?? 'numeric') === 'symbol';
        $componentKeys = collect($policy['components'] ?? [])->pluck('key')->all();

        if (! $isSymbolic && $termKey !== 'overall' && ! array_key_exists($termKey, self::TERM_COLUMN_MAP) && ! in_array($termKey, $componentKeys, true)) {
            throw ValidationException::withMessages([
                'term_period_key' => 'The selected term period key is not configured in the active grading policy.',
            ]);
        }

        $preview = $this->previewSync($class, $termKey);
        $targetIdsFilter = $enrollmentIds !== null
            ? collect($enrollmentIds)->map(static fn (mixed $id): int => (int) $id)->filter(static fn (int $id): bool => $id > 0)->all()
            : null;

        $rowsByEnrollmentId = collect($preview['rows'])
            ->when(
                $targetIdsFilter !== null,
                static fn (Collection $rows): Collection => $rows->whereIn('enrollment_id', $targetIdsFilter)
            )
            ->keyBy('enrollment_id');

        if ($rowsByEnrollmentId->isEmpty()) {
            return [
                'term_period_key' => $termKey,
                'updated_count' => 0,
                'skipped_locked_count' => 0,
                'unchanged_count' => 0,
            ];
        }

        $updatedCount = 0;
        $skippedLockedCount = 0;
        $unchangedCount = 0;

        DB::transaction(function () use (
            $class,
            $termKey,
            $policy,
            $isSymbolic,
            $componentKeys,
            $rowsByEnrollmentId,
            &$updatedCount,
            &$skippedLockedCount,
            &$unchangedCount,
        ): void {
            ClassEnrollment::acquireGradeWriteLock();

            $lockedEnrollments = ClassEnrollment::query()
                ->where('class_id', $class->id)
                ->whereIn('id', $rowsByEnrollmentId->keys()->all())
                ->lockForUpdate()
                ->get();

            foreach ($lockedEnrollments as $enrollment) {
                $row = $rowsByEnrollmentId->get((int) $enrollment->id);
                if (! is_array($row)) {
                    continue;
                }

                if ($enrollment->isGradeLocked()) {
                    $skippedLockedCount++;

                    continue;
                }

                if (empty($row['will_update'])) {
                    if (($row['skip_reason'] ?? null) === 'unchanged') {
                        $unchangedCount++;
                    }

                    continue;
                }

                if ($isSymbolic) {
                    $symbol = $row['proposed_symbol'] ?? null;
                    if (! is_string($symbol) || mb_trim($symbol) === '') {
                        continue;
                    }

                    $evaluation = $this->gradeEvaluation->evaluate($symbol, $policy);

                    $enrollment->update([
                        'prelim_grade' => null,
                        'midterm_grade' => null,
                        'finals_grade' => null,
                        'total_average' => null,
                        'grading_components' => null,
                        'grade_symbol' => $evaluation['symbol'] ?? mb_strtoupper(mb_trim($symbol)),
                        'grade_outcome' => $evaluation['outcome'],
                        'grade_quality_points' => $evaluation['quality_points'],
                        'grading_policy_version_id' => $policy['policy_version_id'] ?? null,
                    ]);
                    $updatedCount++;

                    continue;
                }

                $proposedScore = $row['proposed_term_score'] ?? null;
                if (! is_numeric($proposedScore)) {
                    continue;
                }

                $numericScore = (float) $proposedScore;
                $existingComponents = is_array($enrollment->grading_components) ? $enrollment->grading_components : [];

                // A policy may rename the same finals component without migrating saved JSON.
                if (in_array('final', $componentKeys, true) && array_key_exists('final', $existingComponents) === false) {
                    $existingComponents['final'] = array_key_exists('finals', $existingComponents)
                        ? $existingComponents['finals']
                        : $enrollment->finals_grade;
                }
                if (in_array('finals', $componentKeys, true) && array_key_exists('finals', $existingComponents) === false) {
                    $existingComponents['finals'] = array_key_exists('final', $existingComponents)
                        ? $existingComponents['final']
                        : $enrollment->finals_grade;
                }

                if ($componentKeys !== []) {
                    if (array_key_exists('prelim', $existingComponents) === false && $enrollment->prelim_grade !== null && in_array('prelim', $componentKeys, true)) {
                        $existingComponents['prelim'] = (float) $enrollment->prelim_grade;
                    }
                    if (array_key_exists('midterm', $existingComponents) === false && $enrollment->midterm_grade !== null && in_array('midterm', $componentKeys, true)) {
                        $existingComponents['midterm'] = (float) $enrollment->midterm_grade;
                    }
                }

                $updates = [
                    'grading_policy_version_id' => $policy['policy_version_id'] ?? null,
                ];

                if ($termKey === 'overall') {
                    $evaluation = $this->gradeEvaluation->evaluate($numericScore, $policy);
                    $updates['total_average'] = $evaluation['numeric_grade'];
                    $updates['grade_symbol'] = $evaluation['symbol'];
                    $updates['grade_outcome'] = $evaluation['outcome'];
                    $updates['grade_quality_points'] = $evaluation['quality_points'];
                } else {
                    $canonicalComponentKey = $termKey;
                    if (in_array($termKey, $componentKeys, true) === false) {
                        if ($termKey === 'finals' && in_array('final', $componentKeys, true)) {
                            $canonicalComponentKey = 'final';
                        } elseif ($termKey === 'final' && in_array('finals', $componentKeys, true)) {
                            $canonicalComponentKey = 'finals';
                        }
                    }
                    $existingComponents[$canonicalComponentKey] = $numericScore;

                    $columnName = self::TERM_COLUMN_MAP[$termKey] ?? null;
                    if ($columnName !== null) {
                        $updates[$columnName] = $numericScore;
                    }

                    $evaluation = $this->gradeEvaluation->calculate($existingComponents, $policy);
                    $updates['grading_components'] = $evaluation['components'];
                    $updates['total_average'] = $evaluation['numeric_grade'];
                    $updates['grade_symbol'] = $evaluation['symbol'];
                    $updates['grade_outcome'] = $evaluation['outcome'];
                    $updates['grade_quality_points'] = $evaluation['quality_points'];
                }

                $enrollment->update($updates);
                $updatedCount++;
            }
        });

        return [
            'term_period_key' => $termKey,
            'updated_count' => $updatedCount,
            'skipped_locked_count' => $skippedLockedCount,
            'unchanged_count' => $unchangedCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $policy
     * @return array{float, float, float, string}
     */
    private function numericScaleBounds(array $policy): array
    {
        $numericMin = (float) ($policy['numeric_min'] ?? 0.0);
        $numericMax = (float) ($policy['numeric_max'] ?? 100.0);
        $direction = (string) ($policy['direction'] ?? 'higher_is_better');

        $passBands = collect($policy['bands'] ?? [])->filter(
            static fn (array $b): bool => ($b['outcome'] ?? null) === 'pass'
                && is_numeric($b['min'] ?? null)
                && is_numeric($b['max'] ?? null)
        );

        if ($passBands->isNotEmpty()) {
            $targetPassing = $direction === 'lower_is_better'
                ? (float) $passBands->max('max')
                : (float) $passBands->min('min');
        } else {
            $targetPassing = $direction === 'lower_is_better'
                ? $numericMax - 0.50 * ($numericMax - $numericMin)
                : $numericMin + 0.75 * ($numericMax - $numericMin);
        }

        return [$numericMin, $numericMax, $targetPassing, $direction];
    }

    /**
     * @return Collection<int, ClassPost>
     */
    private function resolveEligiblePosts(Classes $class, ?string $termPeriodKey): Collection
    {
        return ClassPost::query()
            ->where('class_id', $class->id)
            ->whereIn('type', [
                ClassPostType::Assignment->value,
                ClassPostType::Activity->value,
                ClassPostType::Quiz->value,
            ])
            ->where(static function ($pub): void {
                $pub->where('publication_status', ClassPostPublicationStatus::Published->value)
                    ->orWhere(static function ($scheduled): void {
                        $scheduled->where('publication_status', ClassPostPublicationStatus::Scheduled->value)
                            ->whereNotNull('published_at')
                            ->where('published_at', '<=', now());
                    })
                    ->orWhereNull('publication_status');
            })
            ->when(
                $termPeriodKey !== null,
                static fn ($q) => in_array($termPeriodKey, ['final', 'finals'], true)
                    ? $q->whereIn('term_period_key', ['final', 'finals'])
                    : $q->where('term_period_key', $termPeriodKey)
            )
            ->orderBy('id')
            ->get();
    }

    private function isPostEligibleForWeightedScore(ClassPost $post, string $scoreEntryMode): bool
    {
        if ($post->grading_category_id === null) {
            return false;
        }

        if ($scoreEntryMode === ClassGradingScoreMode::RawPoints->value) {
            return $post->total_points !== null && (float) $post->total_points > 0.0;
        }

        return $post->total_points === null || (float) $post->total_points > 0.0;
    }

    private function isEnrollmentInPostAudience(ClassPost $post, ClassEnrollment $enrollment): bool
    {
        $type = $post->type instanceof ClassPostType ? $post->type->value : (string) $post->type;
        if ($type !== ClassPostType::Assignment->value || $post->audience_mode !== 'specific_students') {
            return true;
        }

        $assignedIds = collect($post->assigned_student_ids ?? [])
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return in_array((int) $enrollment->id, $assignedIds, true);
    }

    private function resolveCurrentTermValue(ClassEnrollment $enrollment, string $termKey, bool $isSymbolic): float|string|null
    {
        if ($isSymbolic) {
            return $enrollment->grade_symbol;
        }

        if ($termKey === 'overall') {
            return $enrollment->total_average !== null ? (float) $enrollment->total_average : null;
        }

        $components = is_array($enrollment->grading_components) ? $enrollment->grading_components : [];
        if (array_key_exists($termKey, $components)) {
            return is_numeric($components[$termKey]) ? (float) $components[$termKey] : null;
        }

        $alias = match ($termKey) {
            'final' => 'finals',
            'finals' => 'final',
            default => null,
        };

        if ($alias !== null && array_key_exists($alias, $components)) {
            return is_numeric($components[$alias]) ? (float) $components[$alias] : null;
        }

        $column = self::TERM_COLUMN_MAP[$termKey] ?? null;
        if ($column !== null && $enrollment->{$column} !== null) {
            return (float) $enrollment->{$column};
        }

        return null;
    }
}
