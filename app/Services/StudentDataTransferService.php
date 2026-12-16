<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClassAttendanceRecord;
use App\Models\ClassEnrollment;
use App\Models\DocumentLocation;
use App\Models\EnrollmentWorkflowEvent;
use App\Models\Resource;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\StudentDocumentRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentHold;
use App\Models\StudentIdChangeLog;
use App\Models\StudentStatusRecord;
use App\Models\StudentTransaction;
use App\Models\StudentTuition;
use App\Models\SubjectEnrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class StudentDataTransferService
{
    public function __construct(
        private ?EnrollmentBillingService $billingService = null,
    ) {
        $this->billingService ??= app(EnrollmentBillingService::class);
    }

    /**
     * Preview what data will be moved from source student to target student.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preview(Student $source, Student $target, array $options = []): array
    {
        $this->validateStudents($source, $target);
        $studentReferences = $this->transferableStudentReferences($source);

        $scopeEnrollmentId = isset($options['enrollment_id']) ? (int) $options['enrollment_id'] : null;

        $enrollmentsQuery = StudentEnrollment::withTrashed()->whereIn('student_id', $studentReferences);

        if ($scopeEnrollmentId !== null) {
            $enrollmentsQuery->where('id', $scopeEnrollmentId);
        }

        $enrollments = $enrollmentsQuery->get();
        $enrollmentIds = $enrollments->pluck('id')->all();

        $subjectsQuery = SubjectEnrollment::query()->where('student_id', $source->id);
        if ($scopeEnrollmentId !== null) {
            $subjectsQuery->where('enrollment_id', $scopeEnrollmentId);
        }
        $subjects = $subjectsQuery->get();

        $classEnrollmentsQuery = ClassEnrollment::withTrashed()->whereIn('student_id', $studentReferences);

        if ($scopeEnrollmentId !== null) {
            $classEnrollmentClassIds = SubjectEnrollment::query()
                ->whereIn('enrollment_id', $enrollmentIds)
                ->whereNotNull('class_id')
                ->pluck('class_id')
                ->all();

            if (! empty($classEnrollmentClassIds)) {
                $classEnrollmentsQuery->whereIn('class_id', $classEnrollmentClassIds);
            } else {
                $classEnrollmentsQuery->whereRaw('1 = 0');
            }
        }

        $classEnrollments = $classEnrollmentsQuery->get();
        $classEnrollmentIds = $classEnrollments->pluck('id')->all();

        $tuitionsQuery = StudentTuition::withTrashed()->whereIn('student_id', $studentReferences);
        if ($scopeEnrollmentId !== null) {
            $tuitionsQuery->where('enrollment_id', $scopeEnrollmentId);
        }
        $tuitions = $tuitionsQuery->get();

        $transactionsQuery = StudentTransaction::query()->where('student_id', $source->id);
        if ($scopeEnrollmentId !== null) {
            $transactionsQuery->where('student_enrollment_id', $scopeEnrollmentId);
        }
        $transactions = $transactionsQuery->get();

        $clearances = $scopeEnrollmentId === null
            ? StudentClearance::query()->where('student_id', $source->id)->get()
            : collect();

        $attendancesQuery = ClassAttendanceRecord::query()->where('student_id', $source->id);
        if ($scopeEnrollmentId !== null) {
            if (! empty($classEnrollmentIds)) {
                $attendancesQuery->whereIn('class_enrollment_id', $classEnrollmentIds);
            } else {
                $attendancesQuery->whereRaw('1 = 0');
            }
        }
        $attendances = $attendancesQuery->get();

        $warnings = [];
        $gradeReleaseRecords = \App\Models\GradeRelease::query()->where('student_id', $source->id)->exists()
            || \App\Models\GradeReleaseClearance::query()->where('student_id', $source->id)->exists();
        if ($gradeReleaseRecords) {
            $warnings[] = 'Transfer is blocked because the source student has grade-release or grade-clearance records that require reconciliation.';
        }
        if ($target->trashed()) {
            $warnings[] = "Target student {$target->full_name} is currently soft-deleted/trashed.";
        }

        // Check for duplicate subject enrollments on target student
        $targetSubjectIds = SubjectEnrollment::query()
            ->where('student_id', $target->id)
            ->pluck('subject_id')
            ->all();

        $duplicateSubjects = $subjects->filter(fn ($s) => in_array($s->subject_id, $targetSubjectIds, true));
        if ($duplicateSubjects->isNotEmpty()) {
            $warnings[] = "Target student already has {$duplicateSubjects->count()} of the subjects being transferred (potential duplicates).";
        }

        $documentsCount = 0;
        $holdsCount = 0;
        $statusRecordsCount = 0;

        if ($scopeEnrollmentId === null) {
            $source->loadMissing('DocumentLocation');
            $target->loadMissing('DocumentLocation');

            $targetOccupiedLegacyKeys = [];
            if ($target->DocumentLocation) {
                foreach (DocumentLocation::DOCUMENT_FIELDS as $field) {
                    $targetVal = $target->DocumentLocation->getAttribute($field);
                    if (is_string($targetVal) && mb_trim($targetVal) !== '') {
                        $targetOccupiedLegacyKeys[] = $field;
                    }
                }
            }

            $targetRecordKeys = Schema::hasTable('student_document_records')
                ? StudentDocumentRecord::query()
                    ->where('student_id', $target->id)
                    ->pluck('document_key')
                    ->all()
                : [];

            $occupiedKeys = array_values(array_unique([...$targetRecordKeys, ...$targetOccupiedLegacyKeys]));

            $transferableFixedKeys = [];
            if ($source->DocumentLocation) {
                foreach (DocumentLocation::DOCUMENT_FIELDS as $field) {
                    $sourceVal = $source->DocumentLocation->getAttribute($field);
                    if (is_string($sourceVal) && mb_trim($sourceVal) !== '' && ! in_array($field, $occupiedKeys, true)) {
                        $transferableFixedKeys[] = $field;
                    }
                }
            }

            if (Schema::hasTable('student_document_records')) {
                $transferableRecordKeys = StudentDocumentRecord::query()
                    ->where('student_id', $source->id)
                    ->whereNotIn('document_key', $occupiedKeys)
                    ->pluck('document_key')
                    ->all();
                $transferableFixedKeys = array_values(array_unique([...$transferableFixedKeys, ...$transferableRecordKeys]));
            }

            $dynamicCount = Resource::query()
                ->where('resourceable_type', Student::class)
                ->where('resourceable_id', $source->id)
                ->count();

            $signatureCount = (filled($source->signature_path) && blank($target->signature_path)) ? 1 : 0;
            $documentsCount = count($transferableFixedKeys) + $dynamicCount + $signatureCount;

            if (Schema::hasTable('student_holds')) {
                $holdsCount = StudentHold::query()
                    ->where('student_id', $source->id)
                    ->count();
            }

            if (Schema::hasTable('student_status_records')) {
                $existingPeriods = StudentStatusRecord::query()
                    ->where('student_id', $target->id)
                    ->get(['academic_year', 'semester'])
                    ->map(fn ($r): string => "{$r->academic_year}|{$r->semester}")
                    ->all();

                $statusRecordsCount = StudentStatusRecord::query()
                    ->where('student_id', $source->id)
                    ->get(['academic_year', 'semester'])
                    ->filter(fn ($r): bool => ! in_array("{$r->academic_year}|{$r->semester}", $existingPeriods, true))
                    ->count();
            }
        }

        return [
            'mode' => $scopeEnrollmentId !== null ? 'selective_enrollment' : 'all_records',
            'scoped_enrollment_id' => $scopeEnrollmentId,
            'source_student' => [
                'id' => $source->id,
                'student_id' => $source->student_id,
                'name' => $source->full_name,
                'email' => $source->email,
                'status' => $source->status,
            ],
            'target_student' => [
                'id' => $target->id,
                'student_id' => $target->student_id,
                'name' => $target->full_name,
                'email' => $target->email,
                'status' => $target->status,
            ],
            'records_to_transfer' => [
                'enrollments_count' => $enrollments->count(),
                'enrollment_ids' => $enrollmentIds,
                'subject_enrollments_count' => $subjects->count(),
                'class_enrollments_count' => $classEnrollments->count(),
                'tuition_ledgers_count' => $tuitions->count(),
                'transactions_count' => $transactions->count(),
                'clearances_count' => $clearances->count(),
                'attendance_records_count' => $attendances->count(),
                'documents_count' => $documentsCount,
                'holds_count' => $holdsCount,
                'status_records_count' => $statusRecordsCount,
            ],
            'warnings' => $warnings,
            'safe_to_proceed' => ! $gradeReleaseRecords,
        ];
    }

    /**
     * Transfer records from source student to target student.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function transfer(Student $source, Student $target, User $actor, array $options = []): array
    {
        $this->validateStudents($source, $target);

        $scopeEnrollmentId = isset($options['enrollment_id']) ? (int) $options['enrollment_id'] : null;
        $reason = (string) ($options['reason'] ?? 'Reassigned via administrative assistant.');

        return DB::transaction(function () use ($source, $target, $actor, $scopeEnrollmentId, $reason): array {
            $lockIds = [(int) $source->id, (int) $target->id];
            sort($lockIds);
            foreach ($lockIds as $lockId) {
                Student::withoutSchoolScope()->withTrashed()->whereKey($lockId)->lockForUpdate()->firstOrFail();
            }
            $source->refresh();
            $target->refresh();
            $this->validateStudents($source, $target);
            $studentReferences = $this->transferableStudentReferences($source);

            if (\App\Models\GradeRelease::query()->where('student_id', $source->id)->exists()
                || \App\Models\GradeReleaseClearance::query()->where('student_id', $source->id)->exists()) {
                throw new InvalidArgumentException('Cannot transfer a student with grade-release or grade-clearance records until those records are reconciled.');
            }
            $enrollmentsQuery = StudentEnrollment::withTrashed()->whereIn('student_id', $studentReferences);

            if ($scopeEnrollmentId !== null) {
                $enrollmentsQuery->where('id', $scopeEnrollmentId);
            }

            $enrollmentRecords = $enrollmentsQuery->get();
            $enrollmentIds = $enrollmentRecords->pluck('id')->all();

            $updatedEnrollments = 0;
            foreach ($enrollmentRecords as $enrollment) {
                $enrollment->update(['student_id' => (string) $target->id]);
                $updatedEnrollments++;

                EnrollmentWorkflowEvent::query()->create([
                    'student_enrollment_id' => $enrollment->id,
                    'actor_id' => $actor->id,
                    'event_type' => 'student_reassigned',
                    'reason' => "Reassigned from student #{$source->student_id} to #{$target->student_id}: {$reason}",
                    'from_step_key' => $enrollment->current_step_key,
                    'to_step_key' => $enrollment->current_step_key,
                    'status' => $enrollment->status,
                ]);
            }

            // Subject Enrollments
            $subjectsQuery = SubjectEnrollment::query()->where('student_id', $source->id);
            if ($scopeEnrollmentId !== null) {
                $subjectsQuery->where('enrollment_id', $scopeEnrollmentId);
            }
            $updatedSubjects = $subjectsQuery->update(['student_id' => $target->id]);

            // Class Enrollments
            $classEnrollmentsQuery = ClassEnrollment::withTrashed()->whereIn('student_id', $studentReferences);
            if ($scopeEnrollmentId !== null) {
                $classEnrollmentClassIds = SubjectEnrollment::query()
                    ->whereIn('enrollment_id', $enrollmentIds)
                    ->whereNotNull('class_id')
                    ->pluck('class_id')
                    ->all();
                if (! empty($classEnrollmentClassIds)) {
                    $classEnrollmentsQuery->whereIn('class_id', $classEnrollmentClassIds);
                } else {
                    $classEnrollmentsQuery->whereRaw('1 = 0');
                }
            }
            $transferredClassEnrollmentIds = (clone $classEnrollmentsQuery)->pluck('id')->all();
            $updatedClassEnrollments = $classEnrollmentsQuery->update(['student_id' => $target->id]);

            // Tuitions
            $tuitionsQuery = StudentTuition::withTrashed()->whereIn('student_id', $studentReferences);
            if ($scopeEnrollmentId !== null) {
                $tuitionsQuery->where('enrollment_id', $scopeEnrollmentId);
            }
            $tuitions = $tuitionsQuery->get();
            $updatedTuitions = 0;
            foreach ($tuitions as $tuition) {
                $tuition->update(['student_id' => $target->id]);
                $this->billingService->syncTuitionBalance($tuition);
                $updatedTuitions++;
            }

            // Transactions
            $transactionsQuery = StudentTransaction::query()->where('student_id', $source->id);
            if ($scopeEnrollmentId !== null) {
                $transactionsQuery->where('student_enrollment_id', $scopeEnrollmentId);
            }
            $updatedTransactions = $transactionsQuery->update(['student_id' => $target->id]);

            // Clearances
            $updatedClearances = 0;
            if ($scopeEnrollmentId === null) {
                $updatedClearances = StudentClearance::query()
                    ->where('student_id', $source->id)
                    ->update(['student_id' => $target->id]);
            }

            // Attendances
            $updatedAttendances = 0;
            if ($scopeEnrollmentId === null) {
                $updatedAttendances = ClassAttendanceRecord::query()
                    ->where('student_id', $source->id)
                    ->update(['student_id' => $target->id]);
            } elseif (! empty($transferredClassEnrollmentIds)) {
                $updatedAttendances = ClassAttendanceRecord::query()
                    ->whereIn('class_enrollment_id', $transferredClassEnrollmentIds)
                    ->update(['student_id' => $target->id]);
            }

            // Documents, Holds, Signature & Status Records (full merges only)
            $transferredDocuments = 0;
            $transferredHolds = 0;
            $transferredStatusRecords = 0;

            if ($scopeEnrollmentId === null) {
                $source->load('DocumentLocation');
                $target->load('DocumentLocation');

                // Snapshot the target's already-occupied slots (both legacy DocumentLocation and StudentDocumentRecord)
                // before moving any files or metadata so we never overwrite or shadow target files.
                $targetOccupiedLegacyKeys = [];
                if ($target->DocumentLocation) {
                    foreach (DocumentLocation::DOCUMENT_FIELDS as $field) {
                        $targetVal = $target->DocumentLocation->getAttribute($field);
                        if (is_string($targetVal) && mb_trim($targetVal) !== '') {
                            $targetOccupiedLegacyKeys[] = $field;
                        }
                    }
                }

                $hasDocRecordsTable = Schema::hasTable('student_document_records');
                $targetExistingRecordKeys = $hasDocRecordsTable
                    ? StudentDocumentRecord::query()
                        ->where('student_id', $target->id)
                        ->lockForUpdate()
                        ->pluck('document_key')
                        ->all()
                    : [];

                $occupiedDocumentKeys = array_values(array_unique([
                    ...$targetExistingRecordKeys,
                    ...$targetOccupiedLegacyKeys,
                ]));

                $movedFixedKeys = [];

                if ($source->DocumentLocation) {
                    $docUpdates = [];
                    $sourceDocClears = [];

                    foreach (DocumentLocation::DOCUMENT_FIELDS as $field) {
                        $sourceVal = $source->DocumentLocation->getAttribute($field);
                        if (is_string($sourceVal) && mb_trim($sourceVal) !== '' && ! in_array($field, $occupiedDocumentKeys, true)) {
                            $docUpdates[$field] = $sourceVal;
                            $sourceDocClears[$field] = null;
                            $movedFixedKeys[] = $field;
                        }
                    }

                    if ($docUpdates !== []) {
                        $targetDocLocation = $target->DocumentLocation ?? DocumentLocation::create([]);
                        if (! $target->document_location_id) {
                            $target->forceFill(['document_location_id' => $targetDocLocation->id])->save();
                        }

                        $targetDocLocation->update($docUpdates);
                        $source->DocumentLocation->update($sourceDocClears);

                        if (isset($docUpdates['picture_1x1']) && $source->profile_url === $docUpdates['picture_1x1']) {
                            if (blank($target->profile_url)) {
                                $target->forceFill(['profile_url' => $docUpdates['picture_1x1']])->save();
                            }
                            $source->forceFill(['profile_url' => null])->save();
                        }
                    }
                }

                if ($hasDocRecordsTable) {
                    $recordsToMove = StudentDocumentRecord::query()
                        ->where('student_id', $source->id)
                        ->when($occupiedDocumentKeys !== [], fn ($q) => $q->whereNotIn('document_key', $occupiedDocumentKeys))
                        ->lockForUpdate()
                        ->get();

                    if ($recordsToMove->isNotEmpty()) {
                        $moveKeys = $recordsToMove->pluck('document_key')->all();
                        StudentDocumentRecord::query()
                            ->where('student_id', $source->id)
                            ->whereIn('document_key', $moveKeys)
                            ->whereNotExists(function ($sub) use ($target): void {
                                $sub->select(DB::raw(1))
                                    ->from('student_document_records as target_records')
                                    ->where('target_records.student_id', $target->id)
                                    ->whereColumn('target_records.document_key', 'student_document_records.document_key');
                            })
                            ->update(['student_id' => $target->id]);

                        $movedFixedKeys = array_values(array_unique([...$movedFixedKeys, ...$moveKeys]));
                    }
                }

                $transferredDocuments += count($movedFixedKeys);

                $transferredDynamic = Resource::query()
                    ->where('resourceable_type', Student::class)
                    ->where('resourceable_id', $source->id)
                    ->update(['resourceable_id' => $target->id]);
                $transferredDocuments += $transferredDynamic;

                if (filled($source->signature_path) && blank($target->signature_path)) {
                    $signaturePath = $source->signature_path;
                    $target->forceFill(['signature_path' => $signaturePath])->save();
                    $source->forceFill(['signature_path' => null])->save();
                    $transferredDocuments++;
                }

                if (Schema::hasTable('student_holds')) {
                    $transferredHolds = StudentHold::query()
                        ->where('student_id', $source->id)
                        ->update(['student_id' => $target->id]);
                }

                if (Schema::hasTable('student_status_records')) {
                    $existingPeriods = StudentStatusRecord::query()
                        ->where('student_id', $target->id)
                        ->get(['academic_year', 'semester'])
                        ->map(fn ($r): string => "{$r->academic_year}|{$r->semester}")
                        ->all();

                    foreach (StudentStatusRecord::query()->where('student_id', $source->id)->get() as $statusRow) {
                        $periodKey = "{$statusRow->academic_year}|{$statusRow->semester}";
                        if (! in_array($periodKey, $existingPeriods, true)) {
                            $statusRow->update(['student_id' => $target->id]);
                            $transferredStatusRecords++;
                        }
                    }
                }
            }

            $affectedTotal = $updatedEnrollments
                + $updatedSubjects
                + $updatedClassEnrollments
                + $updatedTuitions
                + $updatedTransactions
                + $updatedClearances
                + $updatedAttendances
                + $transferredDocuments
                + $transferredHolds
                + $transferredStatusRecords;

            $changeLog = StudentIdChangeLog::query()->create([
                'old_student_id' => (string) $source->student_id,
                'new_student_id' => (string) $target->student_id,
                'student_name' => "{$source->full_name} -> {$target->full_name}",
                'changed_by' => $actor->email ?? 'System',
                'affected_records' => [
                    'enrollments' => $updatedEnrollments,
                    'subject_enrollments' => $updatedSubjects,
                    'class_enrollments' => $updatedClassEnrollments,
                    'tuition_ledgers' => $updatedTuitions,
                    'transactions' => $updatedTransactions,
                    'clearances' => $updatedClearances,
                    'attendances' => $updatedAttendances,
                    'documents' => $transferredDocuments,
                    'holds' => $transferredHolds,
                    'status_records' => $transferredStatusRecords,
                    'total_updated' => $affectedTotal,
                ],
                'backup_data' => [
                    'source_id' => $source->id,
                    'source_student_id' => $source->student_id,
                    'target_id' => $target->id,
                    'target_student_id' => $target->student_id,
                    'scoped_enrollment_id' => $scopeEnrollmentId,
                    'timestamp' => now()->toIso8601String(),
                ],
                'reason' => "Record transfer: {$reason}",
            ]);

            Log::info('Student data reassignment completed', [
                'source_id' => $source->id,
                'target_id' => $target->id,
                'actor' => $actor->email,
                'affected_total' => $affectedTotal,
            ]);

            return [
                'success' => true,
                'message' => "Successfully transferred {$affectedTotal} records from {$source->full_name} (#{$source->student_id}) to {$target->full_name} (#{$target->student_id}).",
                'change_log_id' => $changeLog->id,
                'source_student' => [
                    'id' => $source->id,
                    'student_id' => $source->student_id,
                    'name' => $source->full_name,
                ],
                'target_student' => [
                    'id' => $target->id,
                    'student_id' => $target->student_id,
                    'name' => $target->full_name,
                ],
                'transferred' => [
                    'enrollments' => $updatedEnrollments,
                    'subject_enrollments' => $updatedSubjects,
                    'class_enrollments' => $updatedClassEnrollments,
                    'tuition_ledgers' => $updatedTuitions,
                    'transactions' => $updatedTransactions,
                    'clearances' => $updatedClearances,
                    'attendances' => $updatedAttendances,
                    'documents' => $transferredDocuments,
                    'holds' => $transferredHolds,
                    'status_records' => $transferredStatusRecords,
                    'total' => $affectedTotal,
                ],
            ];
        });
    }

    /** @return list<string> */
    private function transferableStudentReferences(Student $source): array
    {
        $references = [(string) $source->id];
        $studentNumber = (string) $source->student_id;
        $numericNumber = mb_ltrim($studentNumber, '0');

        if (! ctype_digit($studentNumber) || $numericNumber === '' || mb_strlen($numericNumber) > 18
            || $numericNumber === (string) $source->id) {
            return $references;
        }

        // Some older rows stored a student number. A real student primary key takes precedence.
        $ambiguous = Student::withoutSchoolScope()->withTrashed()->whereKey($numericNumber)->exists()
            || Student::query()->withTrashed()->whereKeyNot($source->id)->where('student_id', $studentNumber)->exists();

        return $ambiguous ? $references : [(string) $source->id, $studentNumber];
    }

    private function validateStudents(Student $source, Student $target): void
    {
        if ((int) $source->id === (int) $target->id) {
            throw new InvalidArgumentException('Source student and target student cannot be the same record.');
        }

        $sourceSchoolId = $source->school_id ?: $source->institution_id;
        $targetSchoolId = $target->school_id ?: $target->institution_id;

        if ($sourceSchoolId && $targetSchoolId && (int) $sourceSchoolId !== (int) $targetSchoolId) {
            throw new InvalidArgumentException('Both students must belong to the same institution/school.');
        }
    }
}
