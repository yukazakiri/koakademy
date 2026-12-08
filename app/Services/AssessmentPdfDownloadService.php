<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AssessmentFormPdfRenderer;
use App\Models\Resource;
use App\Models\StudentEnrollment;
use App\Services\Documents\DocumentTemplateRegistry;
use App\Support\PrivateExportStorage;
use App\Support\ResourceStorageLocator;
use App\Support\StreamedStorage;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final readonly class AssessmentPdfDownloadService
{
    public function __construct(
        private AssessmentFormPdfRenderer $renderer,
        private GeneralSettingsService $generalSettingsService,
    ) {}

    public function download(StudentEnrollment $enrollment, ?int $resourceId = null): Response
    {
        if ($enrollment->trashed()) {
            abort(404, 'Assessment file not found');
        }

        if ($resourceId !== null && $resourceId > 0) {
            $resource = $enrollment->resources()->whereKey($resourceId)->first();

            if (! $resource instanceof Resource) {
                abort(404, 'Assessment file not found');
            }

            $located = $this->locateResource($resource);

            if ($located === null) {
                abort(404, 'File not found on disk');
            }

            return $this->streamFromDisk($enrollment, $resource, $located['disk'], $located['path']);
        }

        $resource = $enrollment
            ->resources()
            ->where('type', 'assessment')
            ->latest('id')
            ->first();

        if ($resource instanceof Resource) {
            $located = $this->locateResource($resource);

            if ($located !== null) {
                return $this->streamFromDisk($enrollment, $resource, $located['disk'], $located['path']);
            }
        }

        $generatedResource = $this->generateAndStore($enrollment);

        return $this->streamFromDisk(
            $enrollment,
            $generatedResource,
            (string) ($generatedResource->disk ?: PrivateExportStorage::disk()),
            (string) $generatedResource->file_path,
        );
    }

    /**
     * @return array{disk: string, path: string}|null
     */
    private function locateResource(Resource $resource): ?array
    {
        $rawPath = is_string($resource->file_path) ? mb_trim($resource->file_path) : '';

        if ($rawPath === '') {
            return null;
        }

        $candidatePaths = [$rawPath];
        $normalizedKey = ResourceStorageLocator::normalizeStorageKey($rawPath);

        if ($normalizedKey !== null && $normalizedKey !== $rawPath) {
            $candidatePaths[] = $normalizedKey;
        }

        $candidateDisks = PrivateExportStorage::candidateDisks(
            is_string($resource->disk) ? $resource->disk : null
        );

        foreach ($candidatePaths as $path) {
            $disk = PrivateExportStorage::locate($path, $candidateDisks);

            if ($disk !== null) {
                return ['disk' => $disk, 'path' => $path];
            }
        }

        return null;
    }

    private function streamFromDisk(
        StudentEnrollment $enrollment,
        Resource $resource,
        string $disk,
        string $filePath,
    ): Response {
        // Copies written to the web-exposed public disk before the private
        // export migration are moved onto the private disk on first read.
        if ($disk === 'public' && PrivateExportStorage::relocateFromPublicDisk($filePath)) {
            $disk = PrivateExportStorage::disk();
        }

        try {
            $fileContent = Storage::disk($disk)->get($filePath);
            $mimeType = Storage::disk($disk)->mimeType($filePath) ?: 'application/pdf';
            $fileName = $this->sanitizeDownloadFileName($resource->file_name, $enrollment->id);

            $metadata = is_array($resource->metadata) ? $resource->metadata : [];
            $templateHeader = (is_string($metadata['template_provider'] ?? null) && is_string($metadata['template_key'] ?? null))
                ? $metadata['template_provider'].':'.$metadata['template_key']
                : app(DocumentTemplateRegistry::class)->resolve('assessment_form')['header_value'];

            return response($fileContent)
                ->header('Content-Type', $mimeType)
                ->header('Content-Disposition', 'attachment; filename="'.$fileName.'"')
                ->header('X-Content-Type-Options', 'nosniff')
                ->header('X-Document-Template', $templateHeader);
        } catch (Throwable $exception) {
            Log::error('Error accessing assessment file', [
                'enrollment_id' => $enrollment->id,
                'resource_id' => $resource->id,
                'error' => $exception->getMessage(),
            ]);

            abort(500, 'Error accessing the file');
        }
    }

    private function generateAndStore(StudentEnrollment $enrollment): Resource
    {
        $storageDisk = PrivateExportStorage::disk();
        $storageDirectory = 'assessments';
        $fileName = sprintf('assessment-%d-%s-%s.pdf', $enrollment->id, now()->format('YmdHis'), Str::random(8));
        $storagePath = $storageDirectory.'/'.$fileName;
        $temporaryPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'assessment_download_'.Str::uuid()->toString().'.pdf';

        Storage::disk($storageDisk)->makeDirectory($storageDirectory);

        $uploadedToStorage = false;

        try {
            $this->renderer->render($enrollment, $temporaryPath);

            if (! is_file($temporaryPath) || filesize($temporaryPath) === 0) {
                throw new RuntimeException('Generated assessment PDF is missing or empty.');
            }

            StreamedStorage::putFileFromPath($storageDisk, $storagePath, $temporaryPath, ['visibility' => 'private']);
            $uploadedToStorage = true;

            $schoolYear = (string) ($enrollment->school_year ?: ($this->generalSettingsService->getCurrentSchoolYearString() ?? ''));
            $semesterNumber = (int) ($enrollment->semester ?: $this->generalSettingsService->getCurrentSemester());
            $semesterLabel = (string) (
                $this->generalSettingsService->getAvailableSemesters()[$semesterNumber]
                ?? match ($semesterNumber) {
                    1 => '1st Semester',
                    2 => '2nd Semester',
                    3 => 'Summer',
                    default => '',
                }
            );

            $resolvedTemplate = app(DocumentTemplateRegistry::class)->resolve('assessment_form');

            return $enrollment->resources()->create([
                'resourceable_id' => $enrollment->id,
                'resourceable_type' => $enrollment::class,
                'type' => 'assessment',
                'file_path' => $storagePath,
                'file_name' => $fileName,
                'mime_type' => 'application/pdf',
                'disk' => $storageDisk,
                'file_size' => Storage::disk($storageDisk)->size($storagePath),
                'metadata' => [
                    'school_year' => $schoolYear,
                    'semester' => $semesterLabel,
                    'generation_method' => 'on_demand_download',
                    'generated_at' => format_timestamp_now(),
                    'storage_disk' => $storageDisk,
                    'storage_key' => $storagePath,
                    'template_provider' => $resolvedTemplate['provider_key'],
                    'template_key' => $resolvedTemplate['template_key'],
                    'template_revision' => $resolvedTemplate['revision'],
                ],
            ]);
        } catch (Throwable $exception) {
            if ($uploadedToStorage) {
                try {
                    Storage::disk($storageDisk)->delete($storagePath);
                } catch (Throwable) {
                    // Preserve original failure while best-effort cleaning up orphaned file.
                }
            }

            Log::error('Failed to generate assessment PDF on demand', [
                'enrollment_id' => $enrollment->id,
                'error' => $exception->getMessage(),
            ]);

            abort(500, 'Unable to generate assessment PDF right now.');
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    private function sanitizeDownloadFileName(?string $fileName, int $enrollmentId): string
    {
        $base = is_string($fileName) ? basename(str_replace(["\r", "\n", '"'], '', $fileName)) : '';

        return $base !== '' ? $base : sprintf('assessment-%d.pdf', $enrollmentId);
    }
}
