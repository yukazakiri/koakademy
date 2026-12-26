<?php

declare(strict_types=1);

use App\Models\Course;
use App\Models\School;
use App\Models\Student;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $defaults = StudentConfigurationService::defaults(legacy: true);
    app(StudentConfigurationService::class)->update($defaults);
    $school = School::factory()->create(['name' => 'KoAkademy']);
    app(StudentConfigurationService::class)->update($defaults, $school->id);
    app(TenantContext::class)->setCurrentSchool($school);
});

it('cleans up stored documents when the enrollment transaction fails after upload', function (): void {
    Storage::fake('private');

    $course = Course::factory()->create([
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    Student::creating(static function (): void {
        throw new RuntimeException('Simulated persistence failure after file upload');
    });

    $payload = [
        'first_name' => 'Rollback',
        'last_name' => 'Applicant',
        'email' => 'rollback-doc@example.edu',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2001-05-10',
        'gender' => 'male',
        'nationality' => 'Filipino',
        'address' => '123 Test St',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Test Guardian',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Test Guardian',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09987654321',
        ],
        'documents' => [
            [
                'type' => 'birth_certificate',
                'file' => UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf'),
            ],
        ],
        'consent' => true,
    ];

    $this->withoutExceptionHandling();

    expect(fn () => $this->post(route('enrollment.store'), $payload))
        ->toThrow(RuntimeException::class, 'Simulated persistence failure after file upload');

    expect(Student::query()->where('email', 'rollback-doc@example.edu')->exists())->toBeFalse()
        ->and(Storage::disk('private')->allFiles('enrollment-documents'))->toBe([]);
});

it('rejects partial document uploads and cleans up already-stored files when storage fails', function (): void {
    $fakeDisk = Storage::fake('private');
    $putCalls = 0;

    $mockDisk = Mockery::mock($fakeDisk)->makePartial();
    $mockDisk->shouldReceive('putFileAs')
        ->twice()
        ->andReturnUsing(function (string $path, $file, string $name) use ($fakeDisk, &$putCalls) {
            $putCalls++;
            if ($putCalls === 1) {
                return $fakeDisk->putFileAs($path, $file, $name);
            }

            return false;
        });

    Storage::shouldReceive('disk')
        ->with('private')
        ->andReturn($mockDisk);

    $course = Course::factory()->create([
        'department' => 'TESDA',
        'is_active' => true,
    ]);

    $response = $this->post(route('enrollment.store'), [
        'first_name' => 'Partial',
        'last_name' => 'Upload',
        'email' => 'partial-doc@example.edu',
        'student_type' => 'tesda',
        'course_id' => $course->id,
        'birth_date' => '2001-05-10',
        'gender' => 'female',
        'nationality' => 'Filipino',
        'address' => '456 Test St',
        'income_bracket_mode' => 'annual',
        'use_same_parent_income' => true,
        'family_income_bracket' => 'below_250k',
        'contacts' => [
            'emergency_contact_name' => 'Test Guardian',
            'emergency_contact_phone' => '09987654321',
        ],
        'parents' => [
            'guardian_name' => 'Test Guardian',
            'guardian_relationship' => 'Parent',
            'guardian_contact' => '09987654321',
        ],
        'documents' => [
            [
                'type' => 'birth_certificate',
                'file' => UploadedFile::fake()->create('doc1.pdf', 100, 'application/pdf'),
            ],
            [
                'type' => 'form_138',
                'file' => UploadedFile::fake()->create('doc2.pdf', 100, 'application/pdf'),
            ],
        ],
        'consent' => true,
    ]);

    $response->assertSessionHasErrors('documents.1.file');

    expect(Student::query()->where('email', 'partial-doc@example.edu')->exists())->toBeFalse()
        ->and($fakeDisk->allFiles('enrollment-documents'))->toBe([]);
});
