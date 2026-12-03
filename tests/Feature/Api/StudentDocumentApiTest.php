<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocumentRecord;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class StudentDocumentApiTest extends TestCase
{
    public function test_student_can_list_upload_preview_download_and_delete_unverified_documents(): void
    {
        $privateDisk = (string) config('filesystems.private_disk', 'private');
        Storage::fake($privateDisk);

        $school = School::factory()->create();
        $user = User::factory()->create([
            'name' => 'Miguel Reyes',
            'email' => 'miguel.docs@student.koakademy.edu',
            'role' => UserRole::Student,
            'school_id' => $school->id,
        ]);

        $student = Student::withoutSchoolScope()->create([
            'school_id' => $school->id,
            'institution_id' => $school->id,
            'user_id' => $user->id,
            'student_id' => '20263001',
            'first_name' => 'Miguel',
            'last_name' => 'Reyes',
            'birth_date' => '2005-03-10',
            'gender' => 'male',
            'status' => StudentStatus::Enrolled->value,
            'email' => $user->email,
            'academic_year' => 1,
        ]);

        Sanctum::actingAs($user, ['mobile:read', 'mobile:write']);

        // 1. List initial checklist
        $indexResponse = $this->getJson('/api/v1/student/documents');
        $indexResponse->assertOk()
            ->assertJsonPath('data.student.student_id', '20263001')
            ->assertJsonPath('data.summary.uploaded_count', 0);

        $documents = $indexResponse->json('data.documents');
        $this->assertIsArray($documents);
        $this->assertNotEmpty($documents);

        // 2. Upload PDF to birth_certificate
        $uploadPdf = $this->postJson('/api/v1/student/documents', [
            'document_type' => 'birth_certificate',
            'file' => UploadedFile::fake()->create('psa-birth-cert.pdf', 240, 'application/pdf'),
        ]);

        $uploadPdf->assertCreated()
            ->assertJsonPath('uploaded_document.key', 'birth_certificate')
            ->assertJsonPath('uploaded_document.status', StudentDocumentRecord::StatusPendingReview)
            ->assertJsonPath('uploaded_document.has_file', true)
            ->assertJsonPath('uploaded_document.can_delete', true)
            ->assertJsonPath('data.summary.uploaded_count', 1)
            ->assertJsonPath('data.summary.pending_review_count', 1);

        $previewUrl = (string) $uploadPdf->json('uploaded_document.preview_url');
        $downloadUrl = (string) $uploadPdf->json('uploaded_document.download_url');
        $this->assertStringContainsString('/api/v1/student/documents/birth_certificate/file', $downloadUrl);
        $this->assertStringContainsString('preview=1', $previewUrl);

        // 3. Preview and download stream the stored file with nosniff header
        $this->get('/api/v1/student/documents/birth_certificate/file?preview=1')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('/api/v1/student/documents/birth_certificate/file')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 4. Upload image to picture_1x1 (and verify PDF is rejected for image-only slot)
        $this->postJson('/api/v1/student/documents', [
            'document_type' => 'picture_1x1',
            'file' => UploadedFile::fake()->create('not-an-image.pdf', 100, 'application/pdf'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->postJson('/api/v1/student/documents', [
            'document_type' => 'picture_1x1',
            'file' => UploadedFile::fake()->image('id-photo.jpg', 300, 300),
        ])
            ->assertCreated()
            ->assertJsonPath('uploaded_document.key', 'picture_1x1')
            ->assertJsonPath('uploaded_document.image_only', true)
            ->assertJsonPath('data.summary.uploaded_count', 2);

        // 5. Delete pending_review document succeeds
        $this->deleteJson('/api/v1/student/documents/birth_certificate')
            ->assertOk()
            ->assertJsonPath('data.summary.uploaded_count', 1);

        // Deleting an already-empty slot returns 404
        $this->deleteJson('/api/v1/student/documents/birth_certificate')
            ->assertNotFound();

        // 6. Verified document cannot be deleted by student (403 DOCUMENT_LOCKED)
        StudentDocumentRecord::withoutSchoolScope()
            ->where('student_id', $student->id)
            ->where('document_key', 'picture_1x1')
            ->update([
                'status' => StudentDocumentRecord::StatusVerified,
                'verified_at' => now(),
            ]);

        $this->deleteJson('/api/v1/student/documents/picture_1x1')
            ->assertForbidden()
            ->assertJsonPath('code', 'DOCUMENT_LOCKED');

        // Listing reflects can_delete=false for verified slot
        $refreshed = $this->getJson('/api/v1/student/documents')->assertOk();
        $pictureSlot = collect($refreshed->json('data.documents'))
            ->firstWhere('key', 'picture_1x1');
        $this->assertIsArray($pictureSlot);
        $this->assertSame(StudentDocumentRecord::StatusVerified, $pictureSlot['status']);
        $this->assertFalse($pictureSlot['can_delete']);
    }

    public function test_student_documents_api_enforces_roles_abilities_and_validation(): void
    {
        $privateDisk = (string) config('filesystems.private_disk', 'private');
        Storage::fake($privateDisk);

        $school = School::factory()->create();

        // Non-student cannot access student documents API
        $facultyUser = User::factory()->create([
            'role' => UserRole::Professor,
            'school_id' => $school->id,
        ]);
        Sanctum::actingAs($facultyUser, ['mobile:read', 'mobile:write']);
        $this->getJson('/api/v1/student/documents')->assertForbidden();
        $this->postJson('/api/v1/student/documents', [
            'document_type' => 'birth_certificate',
            'file' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'),
        ])->assertForbidden();

        // Student with read-only token cannot upload or delete
        $studentUser = User::factory()->create([
            'role' => UserRole::Student,
            'school_id' => $school->id,
        ]);
        Student::withoutSchoolScope()->create([
            'school_id' => $school->id,
            'institution_id' => $school->id,
            'user_id' => $studentUser->id,
            'student_id' => '20263002',
            'first_name' => 'Lia',
            'last_name' => 'Cruz',
            'birth_date' => '2005-07-01',
            'gender' => 'female',
            'status' => StudentStatus::Enrolled->value,
            'email' => $studentUser->email,
            'academic_year' => 1,
        ]);

        Sanctum::actingAs($studentUser, ['mobile:read']);
        $this->getJson('/api/v1/student/documents')->assertOk();
        $this->postJson('/api/v1/student/documents', [
            'document_type' => 'birth_certificate',
            'file' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'),
        ])->assertForbidden();

        // Invalid document_type returns 422
        Sanctum::actingAs($studentUser, ['mobile:read', 'mobile:write']);
        $this->postJson('/api/v1/student/documents', [
            'document_type' => 'non_existent_slot',
            'file' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document_type']);
    }
}
