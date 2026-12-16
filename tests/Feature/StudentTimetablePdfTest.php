<?php

declare(strict_types=1);

use App\Jobs\GenerateStudentTimetablePdfJob;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Subject;
use App\Services\StudentTimetableBuilder;
use App\Support\PrivateExportStorage;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

beforeEach(function (): void {
    GeneralSetting::factory()->create([
        'school_starting_date' => '2026-06-01',
        'school_ending_date' => '2027-03-31',
        'semester' => 1,
    ]);
});

/**
 * @return array{student: Student, class: Classes, subject: Subject}
 */
function createTimetableStudent(string $subjectCode = 'CS101', string $subjectTitle = 'Data Structures', string $schoolYear = '2026 - 2027', int $semester = 1): array
{
    $course = Course::factory()->create(['code' => 'BSCS']);
    $student = Student::factory()->create([
        'course_id' => $course->id,
        'student_id' => fake()->unique()->numerify('2026#####'),
    ]);
    $subject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => $subjectCode,
        'title' => $subjectTitle,
        'units' => 3,
        'lecture' => 3,
        'laboratory' => 0,
    ]);
    $room = Room::factory()->create();
    $class = Classes::factory()->create([
        'subject_id' => $subject->id,
        'subject_code' => $subject->code,
        'faculty_id' => App\Models\Faculty::factory()->create()->id,
        'room_id' => $room->id,
        'school_year' => $schoolYear,
        'semester' => $semester,
        'section' => 'A',
        'classification' => 'college',
    ]);

    ClassEnrollment::factory()->create([
        'student_id' => $student->id,
        'class_id' => $class->id,
        'status' => true,
    ]);

    return [
        'student' => $student,
        'class' => $class,
        'subject' => $subject,
    ];
}

it('builds timetable view data and pdf html with sunday, non-hour, early, late, and multiple meetings', function (): void {
    ['student' => $student, 'class' => $class, 'subject' => $subject] = createTimetableStudent();
    $room = $class->room;

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room?->id,
        'day_of_week' => 'Sunday',
        'start_time' => '09:30:00',
        'end_time' => '10:45:00',
    ]);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room?->id,
        'day_of_week' => 'Monday',
        'start_time' => '06:15:00',
        'end_time' => '07:00:00',
    ]);
    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $room?->id,
        'day_of_week' => 'Monday',
        'start_time' => '20:30:00',
        'end_time' => '22:00:00',
    ]);

    $viewData = app(StudentTimetableBuilder::class)->build($student);
    $timetable = $viewData['timetable'];

    $placed = [];
    foreach ($timetable['grid'] as $row) {
        foreach ($timetable['days'] as $day) {
            if (($row[$day] ?? null) !== null) {
                $placed[] = [
                    'day' => $day,
                    'subject_code' => $row[$day]['subject_code'],
                    'time_range' => $row[$day]['time_range'],
                ];
            }
        }
    }

    expect($viewData['classes'])->toHaveCount(1)
        ->and($viewData['classes'][0]['subject_code'])->toBe($subject->code)
        ->and($timetable['school_year'])->toBe('2026 - 2027')
        ->and($timetable['semester'])->toBe(1)
        ->and($timetable['days'])->toContain('Monday', 'Sunday')
        ->and($timetable['unplaced'])->toBeEmpty()
        ->and($placed)->toContain(
            ['day' => 'Sunday', 'subject_code' => 'CS101', 'time_range' => '09:30 - 10:45'],
            ['day' => 'Monday', 'subject_code' => 'CS101', 'time_range' => '06:15 - 07:00'],
            ['day' => 'Monday', 'subject_code' => 'CS101', 'time_range' => '20:30 - 22:00'],
        );

    $html = view('pdf.student-timetable', $viewData)->render();

    expect($html)
        ->toContain('Sun')
        ->toContain('09:30 - 10:45')
        ->toContain('06:15 - 07:00')
        ->toContain('20:30 - 22:00')
        ->toContain('9:30 AM - 10:45 AM')
        ->toContain('6:15 AM - 7:00 AM')
        ->toContain('8:30 PM - 10:00 PM')
        ->toContain('CS101')
        ->toContain('Data Structures')
        ->not->toContain('Additional Meetings Not Fitted in Weekly Grid');
});

it('passes the sunday timetable view data through the student timetable pdf job', function (): void {
    Pdf::fake();
    Storage::fake(PrivateExportStorage::disk());

    ['student' => $student, 'class' => $class] = createTimetableStudent();

    Schedule::factory()->create([
        'class_id' => $class->id,
        'room_id' => $class->room_id,
        'day_of_week' => 'Sunday',
        'start_time' => '09:30:00',
        'end_time' => '11:00:00',
    ]);

    $job = new GenerateStudentTimetablePdfJob($student);

    try {
        $job->handle();
    } catch (Throwable) {
        // Pdf::fake() intentionally skips writing bytes to the temporary file path.
    }

    $capturedViewData = null;

    Pdf::assertSaved(function (PdfBuilder $pdf) use (&$capturedViewData): bool {
        if ($pdf->viewName !== 'pdf.student-timetable') {
            return false;
        }

        $capturedViewData = $pdf->viewData;

        return true;
    });

    expect($capturedViewData)->toBeArray()
        ->and($capturedViewData['timetable']['days'] ?? [])->toContain('Sunday')
        ->and($capturedViewData['timetable']['grid'] ?? [])->not->toBeEmpty()
        ->and($capturedViewData['classes'] ?? collect())->toHaveCount(1);
});

it('keeps the class list and timetable scoped to the selected schedule period', function (): void {
    ['student' => $student, 'class' => $currentClass, 'subject' => $currentSubject] = createTimetableStudent(
        subjectCode: 'NEW101',
        subjectTitle: 'Current Term Subject',
        schoolYear: '2026-2027',
        semester: 1,
    );

    Schedule::factory()->create([
        'class_id' => $currentClass->id,
        'room_id' => $currentClass->room_id,
        'day_of_week' => 'Sunday',
        'start_time' => '09:30:00',
        'end_time' => '11:00:00',
    ]);

    $course = Course::factory()->create(['code' => 'BSBA']);
    $otherSubject = Subject::factory()->create([
        'course_id' => $course->id,
        'code' => 'OLD101',
        'title' => 'Previous Term Subject',
        'units' => 3,
    ]);
    $otherClass = Classes::factory()->create([
        'subject_id' => $otherSubject->id,
        'subject_code' => $otherSubject->code,
        'room_id' => Room::factory()->create()->id,
        'school_year' => '2025 - 2026',
        'semester' => 1,
        'section' => 'B',
    ]);

    ClassEnrollment::factory()->create([
        'student_id' => $student->id,
        'class_id' => $otherClass->id,
        'status' => true,
    ]);

    Schedule::factory()->create([
        'class_id' => $otherClass->id,
        'room_id' => $otherClass->room_id,
        'day_of_week' => 'Monday',
        'start_time' => '08:00:00',
        'end_time' => '09:00:00',
    ]);

    $viewData = app(StudentTimetableBuilder::class)->build($student);
    $html = view('pdf.student-timetable', $viewData)->render();

    expect($viewData['classes'])->toHaveCount(1)
        ->and($viewData['classes'][0]['subject_code'])->toBe($currentSubject->code)
        ->and($viewData['timetable']['school_year'])->toBe('2026 - 2027')
        ->and($viewData['timetable']['semester'])->toBe(1)
        ->and($viewData['timetable']['days'])->toContain('Sunday')
        ->and($viewData['timetable']['days'])->not->toContain('Monday')
        ->and($html)
        ->toContain('NEW101')
        ->toContain('Current Term Subject')
        ->toContain('Enrolled Classes (1)')
        ->not->toContain('OLD101')
        ->not->toContain('Previous Term Subject');

    $previousTermData = app(StudentTimetableBuilder::class)->build($student, '2025-2026', 1);

    expect($previousTermData['classes'])->toHaveCount(1)
        ->and($previousTermData['classes'][0]['subject_code'])->toBe('OLD101')
        ->and($previousTermData['timetable']['school_year'])->toBe('2025 - 2026')
        ->and($previousTermData['timetable']['days'])->toContain('Monday')
        ->and($previousTermData['timetable']['days'])->not->toContain('Sunday');
});

it('reports overlapping and invalid meetings in the fallback list instead of dropping or overwriting them', function (): void {
    ['student' => $student, 'class' => $firstClass] = createTimetableStudent(
        subjectCode: 'CONF101',
        subjectTitle: 'Conflict Meeting One',
    );

    Schedule::factory()->create([
        'class_id' => $firstClass->id,
        'room_id' => $firstClass->room_id,
        'day_of_week' => 'Monday',
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
    ]);

    $secondCourse = Course::factory()->create(['code' => 'BSIT']);
    $secondSubject = Subject::factory()->create([
        'course_id' => $secondCourse->id,
        'code' => 'CONF102',
        'title' => 'Conflict Meeting Two',
        'units' => 3,
    ]);
    $secondClass = Classes::factory()->create([
        'subject_id' => $secondSubject->id,
        'subject_code' => $secondSubject->code,
        'room_id' => Room::factory()->create()->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'section' => 'B',
    ]);
    ClassEnrollment::factory()->create([
        'student_id' => $student->id,
        'class_id' => $secondClass->id,
        'status' => true,
    ]);
    Schedule::factory()->create([
        'class_id' => $secondClass->id,
        'room_id' => $secondClass->room_id,
        'day_of_week' => 'Monday',
        'start_time' => '09:30:00',
        'end_time' => '11:00:00',
    ]);

    $thirdCourse = Course::factory()->create(['code' => 'BSIS']);
    $thirdSubject = Subject::factory()->create([
        'course_id' => $thirdCourse->id,
        'code' => 'BAD101',
        'title' => 'Invalid Meeting Day',
        'units' => 3,
    ]);
    $thirdClass = Classes::factory()->create([
        'subject_id' => $thirdSubject->id,
        'subject_code' => $thirdSubject->code,
        'room_id' => Room::factory()->create()->id,
        'school_year' => '2026 - 2027',
        'semester' => 1,
        'section' => 'C',
    ]);
    ClassEnrollment::factory()->create([
        'student_id' => $student->id,
        'class_id' => $thirdClass->id,
        'status' => true,
    ]);
    Schedule::factory()->create([
        'class_id' => $thirdClass->id,
        'room_id' => $thirdClass->room_id,
        'day_of_week' => 'Funday',
        'start_time' => '08:00:00',
        'end_time' => '09:00:00',
    ]);

    $viewData = app(StudentTimetableBuilder::class)->build($student);
    $unplaced = collect($viewData['timetable']['unplaced']);

    expect($unplaced)->toHaveCount(2)
        ->and($unplaced->pluck('subject_code')->all())->toContain('CONF102', 'BAD101')
        ->and($unplaced->firstWhere('subject_code', 'CONF102')['time_range'])->toBe('09:30 - 11:00')
        ->and($unplaced->firstWhere('subject_code', 'CONF102')['note'])->toContain('overlaps')
        ->and($unplaced->firstWhere('subject_code', 'BAD101')['note'])->toContain('invalid day or time');

    $html = view('pdf.student-timetable', $viewData)->render();

    expect($html)
        ->toContain('Additional Meetings Not Fitted in Weekly Grid (2)')
        ->toContain('CONF102 - Conflict Meeting Two')
        ->toContain('09:30 - 11:00')
        ->toContain('This meeting overlaps another meeting in the weekly grid.')
        ->toContain('BAD101 - Invalid Meeting Day')
        ->toContain('This meeting has an invalid day or time and could not be placed in the weekly grid.');
});
