<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\EnrollmentConsentRecord;
use App\Models\LegalNoticeConfiguration;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manages deployment- and school-scoped legal notices (privacy policy, terms of
 * service, and enrollment consent presentation) plus append-only consent audit
 * records. Never auto-applies jurisdiction-specific templates based on country.
 */
final class LegalNoticeSettingsService
{
    public const string AUDIT_LOG_NAME = 'legal_notices';

    public const string MODE_UNCONFIGURED = 'unconfigured';

    public const string MODE_CUSTOM = 'custom';

    public const string MODE_EXTERNAL_URL = 'external_url';

    public const int MAX_BODY_LENGTH = 50000;

    public const int MAX_SUMMARY_LENGTH = 2000;

    public const int MAX_STATEMENT_LENGTH = 4000;

    public const int MAX_URL_LENGTH = 2048;

    public static function scope(?int $schoolId): string
    {
        return $schoolId === null ? 'installation' : 'school:'.$schoolId;
    }

    /**
     * Strictly sanitize external URLs to http/https only, rejecting control
     * characters, protocol-relative URLs, backslashes, and dangerous schemes.
     */
    public static function sanitizeExternalUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $value) ?? mb_trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > self::MAX_URL_LENGTH) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return null;
        }

        if (str_starts_with($trimmed, '//') || str_contains($trimmed, '\\')) {
            return null;
        }

        if (preg_match('/^https?:\/\/[^\/\s]/i', $trimmed) !== 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return $trimmed;
    }

    /**
     * Normalize raw stored or submitted configuration into the canonical shape.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalizeConfiguration(array $raw): array
    {
        $defaults = LegalNoticeTemplates::unconfiguredDefaults();

        return [
            'privacy' => $this->normalizeDocument(
                is_array($raw['privacy'] ?? null) ? $raw['privacy'] : [],
                $defaults['privacy'],
            ),
            'terms' => $this->normalizeDocument(
                is_array($raw['terms'] ?? null) ? $raw['terms'] : [],
                $defaults['terms'],
            ),
            'enrollment_consent' => $this->normalizeEnrollmentConsent(
                is_array($raw['enrollment_consent'] ?? null) ? $raw['enrollment_consent'] : [],
                $defaults['enrollment_consent'],
            ),
        ];
    }

    /**
     * Compute a deterministic SHA-256 hash for any JSON-serializable payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function hashPayload(array $payload): string
    {
        $canonical = $this->canonicalize($payload);

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Fetch the raw persisted configuration record for an exact scope.
     */
    public function findStoredRecord(?int $schoolId): ?LegalNoticeConfiguration
    {
        return LegalNoticeConfiguration::query()
            ->where('scope', self::scope($schoolId))
            ->first();
    }

    /**
     * Build payload for the operator System Management editor.
     *
     * @return array<string, mixed>
     */
    public function getEditorPayload(string $scopeType, ?int $schoolId): array
    {
        $targetSchoolId = $scopeType === 'school' ? $schoolId : null;
        $record = $this->findStoredRecord($targetSchoolId);
        $fallbackRecord = ($targetSchoolId !== null && ! $record instanceof LegalNoticeConfiguration)
            ? $this->findStoredRecord(null)
            : null;

        $configuration = $record instanceof LegalNoticeConfiguration
            ? $this->normalizeConfiguration($record->configuration ?? [])
            : LegalNoticeTemplates::unconfiguredDefaults();

        $updatedByUser = $record?->updatedBy()->select(['id', 'name', 'email'])->first();

        return [
            'scope_type' => $targetSchoolId === null ? 'installation' : 'school',
            'school_id' => $targetSchoolId,
            'scope' => self::scope($targetSchoolId),
            'has_override' => $record instanceof LegalNoticeConfiguration,
            'inherits_installation' => $targetSchoolId !== null
                && ! $record instanceof LegalNoticeConfiguration
                && $fallbackRecord instanceof LegalNoticeConfiguration,
            'installation_fallback_summary' => $fallbackRecord instanceof LegalNoticeConfiguration
                ? [
                    'privacy_mode' => $this->normalizeConfiguration($fallbackRecord->configuration ?? [])['privacy']['mode'],
                    'terms_mode' => $this->normalizeConfiguration($fallbackRecord->configuration ?? [])['terms']['mode'],
                    'revision' => $fallbackRecord->revision,
                ]
                : null,
            'revision' => $record?->revision,
            'content_sha256' => $record?->content_sha256,
            'updated_at' => $record?->updated_at?->toIso8601String(),
            'updated_by' => $updatedByUser !== null ? [
                'id' => $updatedByUser->id,
                'name' => $updatedByUser->name,
                'email' => $updatedByUser->email,
            ] : null,
            'configuration' => $configuration,
            'templates' => LegalNoticeTemplates::availableTemplates(),
        ];
    }

    /**
     * Save or update a legal notice configuration for installation or school scope.
     *
     * @param  array<string, mixed>  $validated
     */
    public function update(string $scopeType, ?int $schoolId, array $validated, ?User $actor = null): LegalNoticeConfiguration
    {
        $targetSchoolId = $scopeType === 'school' ? $schoolId : null;
        $scope = self::scope($targetSchoolId);
        $normalized = $this->normalizeConfiguration($validated);
        $hash = $this->hashPayload($normalized);

        return DB::transaction(function () use ($scope, $targetSchoolId, $normalized, $hash, $actor): LegalNoticeConfiguration {
            /** @var LegalNoticeConfiguration|null $existing */
            $existing = LegalNoticeConfiguration::query()
                ->where('scope', $scope)
                ->lockForUpdate()
                ->first();

            $oldSummary = $existing instanceof LegalNoticeConfiguration
                ? $this->summarizeForAudit($this->normalizeConfiguration($existing->configuration ?? []), $existing->content_sha256, $existing->revision)
                : null;

            if ($existing instanceof LegalNoticeConfiguration) {
                $existing->update([
                    'school_id' => $targetSchoolId,
                    'configuration' => $normalized,
                    'content_sha256' => $hash,
                    'revision' => $existing->revision + 1,
                    'updated_by' => $actor?->id,
                ]);
                $record = $existing->fresh() ?? $existing;
                $event = 'legal_notices_updated';
            } else {
                $record = LegalNoticeConfiguration::query()->create([
                    'scope' => $scope,
                    'school_id' => $targetSchoolId,
                    'configuration' => $normalized,
                    'content_sha256' => $hash,
                    'revision' => 1,
                    'updated_by' => $actor?->id,
                ]);
                $event = 'legal_notices_created';
            }

            $newSummary = $this->summarizeForAudit($normalized, $record->content_sha256, $record->revision);
            $this->logSettingsChange($record, $event, $oldSummary, $newSummary, $actor);

            return $record;
        });
    }

    /**
     * Resolve legal notices for a specific school ID (or installation when null).
     * Falls back to 'installation' only when the school has no own record.
     * Never infers or auto-publishes jurisdiction-specific templates from country_code.
     *
     * @return array<string, mixed>
     */
    public function resolveForSchoolId(?int $schoolId, bool $multiSchoolAmbiguous = false, bool $includeSchoolQueryParam = false): array
    {
        $school = null;
        if ($schoolId !== null) {
            $school = School::query()->where('is_active', true)->find($schoolId);
            if (! $school instanceof School) {
                return $this->resolveForInvalidSchool();
            }
        }

        $record = null;
        $resolvedScope = 'unconfigured';
        if ($school instanceof School) {
            $record = $this->findStoredRecord($school->id);
            if ($record instanceof LegalNoticeConfiguration) {
                $resolvedScope = self::scope($school->id);
            }
        }

        if (! $record instanceof LegalNoticeConfiguration) {
            $installationRecord = $this->findStoredRecord(null);
            if ($installationRecord instanceof LegalNoticeConfiguration) {
                $record = $installationRecord;
                $resolvedScope = 'installation';
            }
        }

        $configuration = $record instanceof LegalNoticeConfiguration
            ? $this->normalizeConfiguration($record->configuration ?? [])
            : LegalNoticeTemplates::unconfiguredDefaults();

        $schoolQuerySuffix = ($includeSchoolQueryParam && $school instanceof School)
            ? '?school='.$school->id
            : '';

        return $this->formatResolvedPayload(
            school: $school,
            record: $record,
            resolvedScope: $resolvedScope,
            configuration: $configuration,
            schoolQuerySuffix: $schoolQuerySuffix,
            multiSchoolAmbiguous: $multiSchoolAmbiguous,
            invalidSchool: false,
        );
    }

    /**
     * Resolve an explicit safe unconfigured state without leaking school metadata
     * when a public visitor requests an invalid or inactive school ID.
     *
     * @return array<string, mixed>
     */
    public function resolveForInvalidSchool(): array
    {
        return $this->formatResolvedPayload(
            school: null,
            record: null,
            resolvedScope: 'unconfigured',
            configuration: LegalNoticeTemplates::unconfiguredDefaults(),
            schoolQuerySuffix: '',
            multiSchoolAmbiguous: false,
            invalidSchool: true,
        );
    }

    /**
     * Resolve the active legal notice for a public request (legal pages or enrollment).
     *
     * @return array<string, mixed>
     */
    public function resolveForPublicRequest(Request $request, ?int $courseId = null): array
    {
        if ($request->query->has('school')) {
            $rawSchool = $request->query('school');
            if ($rawSchool !== null && $rawSchool !== '') {
                $schoolString = is_scalar($rawSchool) ? mb_trim((string) $rawSchool) : '';
                if (! ctype_digit($schoolString) || (int) $schoolString <= 0) {
                    return $this->resolveForInvalidSchool();
                }

                return $this->resolveForSchoolId((int) $schoolString, includeSchoolQueryParam: true);
            }
        }

        return $this->resolveForPublicContext($courseId);
    }

    /**
     * Resolve legal notices from course, TenantContext, or unambiguous single active school.
     *
     * @return array<string, mixed>
     */
    public function resolveForPublicContext(?int $courseId = null): array
    {
        $tenantSchoolId = app(TenantContext::class)->getCurrentSchoolId();
        if ($tenantSchoolId !== null) {
            return $this->resolveForSchoolId($tenantSchoolId);
        }

        if ($courseId !== null) {
            $course = Course::withoutSchoolScope()->with('department')->find($courseId);
            $derivedSchoolId = $course?->school_id ?? $course?->department?->school_id;
            if ($derivedSchoolId !== null) {
                return $this->resolveForSchoolId((int) $derivedSchoolId);
            }
        }

        $activeSchools = School::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($activeSchools->count() === 1) {
            return $this->resolveForSchoolId($activeSchools->first()->id);
        }

        return $this->resolveForSchoolId(
            null,
            multiSchoolAmbiguous: $activeSchools->count() > 1,
        );
    }

    /**
     * Validate a client-submitted legal_notice_hash token (when provided) against
     * the server-resolved active notice using a constant-time comparison.
     *
     * @param  array<string, mixed>  $resolved
     *
     * @throws ValidationException
     */
    public function assertNoticeHashMatches(array $resolved, ?string $submittedHash): void
    {
        if ($submittedHash === null) {
            return;
        }

        $expectedHash = (string) ($resolved['notice_hash'] ?? '');
        if ($submittedHash === '' || $expectedHash === '' || ! hash_equals($expectedHash, $submittedHash)) {
            throw ValidationException::withMessages([
                'legal_notice_hash' => 'The legal notice was updated while you were completing this form. Please reload the page and review the current notice before submitting.',
            ]);
        }
    }

    /**
     * Persist an append-only audit record using server-resolved notice data.
     *
     * @param  array<string, mixed>  $resolved
     */
    public function recordEnrollmentConsent(
        array $resolved,
        string $flow,
        ?Student $student,
        ?int $studentEnrollmentId,
        bool $marketingConsented,
        ?CarbonInterface $consentedAt = null,
    ): EnrollmentConsentRecord {
        $privacy = is_array($resolved['privacy'] ?? null) ? $resolved['privacy'] : [];
        $terms = is_array($resolved['terms'] ?? null) ? $resolved['terms'] : [];
        $enrollmentConsent = is_array($resolved['enrollment_consent'] ?? null) ? $resolved['enrollment_consent'] : [];

        $privacyBody = is_string($privacy['body'] ?? null) ? $privacy['body'] : null;
        $termsBody = is_string($terms['body'] ?? null) ? $terms['body'] : null;

        $snapshot = [
            'institution_name' => $resolved['institution_name'] ?? null,
            'revision' => $resolved['revision'] ?? null,
            'privacy' => [
                'mode' => (string) ($privacy['mode'] ?? self::MODE_UNCONFIGURED),
                'title' => (string) ($privacy['title'] ?? 'Privacy Notice'),
                'version' => (string) ($privacy['version'] ?? 'unconfigured'),
                'effective_date' => $privacy['effective_date'] ?? null,
                'last_updated' => $privacy['last_updated'] ?? null,
                'external_url' => $privacy['external_url'] ?? null,
                'summary' => $this->truncate($privacy['summary'] ?? null, self::MAX_SUMMARY_LENGTH),
                'template_key' => $privacy['template_key'] ?? null,
                'contact_name' => $privacy['contact_name'] ?? null,
                'contact_email' => $privacy['contact_email'] ?? null,
                'contact_phone' => $privacy['contact_phone'] ?? null,
                'contact_address' => $privacy['contact_address'] ?? null,
                'regulator_info' => $this->truncate($privacy['regulator_info'] ?? null, self::MAX_SUMMARY_LENGTH),
                'body_sha256' => $privacyBody !== null ? hash('sha256', $privacyBody) : null,
            ],
            'terms' => [
                'mode' => (string) ($terms['mode'] ?? self::MODE_UNCONFIGURED),
                'title' => (string) ($terms['title'] ?? 'Terms of Service'),
                'version' => (string) ($terms['version'] ?? 'unconfigured'),
                'effective_date' => $terms['effective_date'] ?? null,
                'last_updated' => $terms['last_updated'] ?? null,
                'external_url' => $terms['external_url'] ?? null,
                'template_key' => $terms['template_key'] ?? null,
                'body_sha256' => $termsBody !== null ? hash('sha256', $termsBody) : null,
            ],
            'enrollment_consent' => [
                'heading' => (string) ($enrollmentConsent['heading'] ?? 'Privacy Notice & Enrollment Consent'),
                'statement' => $this->truncate($enrollmentConsent['statement'] ?? null, self::MAX_STATEMENT_LENGTH),
                'marketing_label' => $this->truncate($enrollmentConsent['marketing_label'] ?? null, 500),
                'terms_acknowledgement_enabled' => (bool) ($enrollmentConsent['terms_acknowledgement_enabled'] ?? false),
            ],
        ];

        $effectiveDate = is_string($privacy['effective_date'] ?? null) && $privacy['effective_date'] !== ''
            ? $privacy['effective_date']
            : null;

        return EnrollmentConsentRecord::query()->create([
            'school_id' => $student?->school_id ?? ($resolved['school_id'] ?? null),
            'student_id' => $student?->id,
            'student_enrollment_id' => $studentEnrollmentId,
            'flow' => $flow,
            'privacy_consented' => true,
            'marketing_consented' => $marketingConsented,
            'consented_at' => $consentedAt ?? now(),
            'notice_scope' => (string) ($resolved['scope'] ?? 'unconfigured'),
            'notice_configuration_id' => $resolved['configuration_id'] ?? null,
            'notice_mode' => (string) ($privacy['mode'] ?? self::MODE_UNCONFIGURED),
            'notice_version' => $this->truncate((string) ($privacy['version'] ?? 'unconfigured'), 64) ?? 'unconfigured',
            'notice_effective_date' => $effectiveDate,
            'notice_url' => self::sanitizeExternalUrl(is_string($privacy['external_url'] ?? null) ? $privacy['external_url'] : null),
            'notice_content_sha256' => (string) ($resolved['notice_hash'] ?? $this->hashPayload($snapshot)),
            'notice_snapshot' => $snapshot,
        ]);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function normalizeDocument(array $raw, array $defaults): array
    {
        $mode = (string) ($raw['mode'] ?? $defaults['mode']);
        if (! in_array($mode, [self::MODE_UNCONFIGURED, self::MODE_CUSTOM, self::MODE_EXTERNAL_URL], true)) {
            $mode = self::MODE_UNCONFIGURED;
        }

        $title = $this->cleanNullableString($raw['title'] ?? null, 160) ?? (string) $defaults['title'];
        $version = $this->cleanNullableString($raw['version'] ?? null, 64)
            ?? ($mode === self::MODE_UNCONFIGURED ? 'unconfigured' : '1.0');
        $effectiveDate = $this->cleanDateString($raw['effective_date'] ?? null);
        $lastUpdated = $this->cleanDateString($raw['last_updated'] ?? null);
        $externalUrl = self::sanitizeExternalUrl(is_string($raw['external_url'] ?? null) ? $raw['external_url'] : null);
        $body = $this->cleanNullableString($raw['body'] ?? null, self::MAX_BODY_LENGTH, preserveNewlines: true);
        $summary = $this->cleanNullableString($raw['summary'] ?? null, self::MAX_SUMMARY_LENGTH, preserveNewlines: true);
        $templateKey = $this->cleanNullableString($raw['template_key'] ?? null, 64);

        $isUnconfigured = $mode === self::MODE_UNCONFIGURED;

        return [
            'mode' => $mode,
            'title' => $title,
            'version' => $isUnconfigured ? 'unconfigured' : $version,
            'effective_date' => $isUnconfigured ? null : $effectiveDate,
            'last_updated' => $isUnconfigured ? null : $lastUpdated,
            'external_url' => $mode === self::MODE_EXTERNAL_URL ? $externalUrl : null,
            'body' => $mode === self::MODE_CUSTOM ? $body : null,
            'summary' => $mode === self::MODE_EXTERNAL_URL ? $summary : null,
            'template_key' => $isUnconfigured ? null : $templateKey,
            'contact_name' => $isUnconfigured ? null : $this->cleanNullableString($raw['contact_name'] ?? null, 160),
            'contact_email' => $isUnconfigured ? null : $this->cleanNullableString($raw['contact_email'] ?? null, 255),
            'contact_phone' => $isUnconfigured ? null : $this->cleanNullableString($raw['contact_phone'] ?? null, 64),
            'contact_address' => $isUnconfigured ? null : $this->cleanNullableString($raw['contact_address'] ?? null, 500, preserveNewlines: true),
            'regulator_info' => $isUnconfigured ? null : $this->cleanNullableString($raw['regulator_info'] ?? null, self::MAX_SUMMARY_LENGTH, preserveNewlines: true),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function normalizeEnrollmentConsent(array $raw, array $defaults): array
    {
        return [
            'heading' => $this->cleanNullableString($raw['heading'] ?? null, 160) ?? (string) $defaults['heading'],
            'statement' => $this->cleanNullableString($raw['statement'] ?? null, self::MAX_STATEMENT_LENGTH, preserveNewlines: true),
            'marketing_label' => $this->cleanNullableString($raw['marketing_label'] ?? null, 500, preserveNewlines: true),
            'terms_acknowledgement_enabled' => (bool) ($raw['terms_acknowledgement_enabled'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    private function formatResolvedPayload(
        ?School $school,
        ?LegalNoticeConfiguration $record,
        string $resolvedScope,
        array $configuration,
        string $schoolQuerySuffix,
        bool $multiSchoolAmbiguous,
        bool $invalidSchool,
    ): array {
        $privacy = $configuration['privacy'];
        $terms = $configuration['terms'];
        $enrollmentConsent = $configuration['enrollment_consent'];

        $privacyPageUrl = '/privacy-policy'.$schoolQuerySuffix;
        $termsPageUrl = '/terms-of-service'.$schoolQuerySuffix;

        $privacyExternal = $privacy['mode'] === self::MODE_EXTERNAL_URL && is_string($privacy['external_url'] ?? null);
        $termsExternal = $terms['mode'] === self::MODE_EXTERNAL_URL && is_string($terms['external_url'] ?? null);

        $hashInput = [
            'scope' => $resolvedScope,
            'school_id' => $school?->id,
            'configuration_id' => $record?->id,
            'revision' => $record?->revision,
            'privacy' => $privacy,
            'terms' => $terms,
            'enrollment_consent' => $enrollmentConsent,
        ];

        return [
            'scope' => $resolvedScope,
            'school_id' => $school?->id,
            'institution_name' => $school?->name,
            'configuration_id' => $record?->id,
            'revision' => $record?->revision,
            'multi_school_ambiguous' => $multiSchoolAmbiguous,
            'invalid_school' => $invalidSchool,
            'privacy' => $privacy,
            'terms' => $terms,
            'enrollment_consent' => $enrollmentConsent,
            'privacy_page_url' => $privacyPageUrl,
            'terms_page_url' => $termsPageUrl,
            'privacy_url' => $privacyExternal ? $privacy['external_url'] : $privacyPageUrl,
            'privacy_external' => $privacyExternal,
            'terms_url' => $termsExternal ? $terms['external_url'] : $termsPageUrl,
            'terms_external' => $termsExternal,
            'notice_hash' => $this->hashPayload($hashInput),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function canonicalize(array $data): array
    {
        if (array_is_list($data)) {
            return array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->canonicalize($item) : $item,
                $data,
            );
        }

        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonicalize($value);
            }
        }

        return $data;
    }

    private function cleanNullableString(mixed $value, int $maxLength, bool $preserveNewlines = false): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = $preserveNewlines
            ? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", $value))
            : preg_replace('/[\x00-\x1F\x7F]/', '', $value);

        $trimmed = mb_trim((string) $normalized);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $maxLength);
    }

    private function cleanDateString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $matches) !== 1) {
            return null;
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        return $trimmed;
    }

    private function truncate(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $maxLength);
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    private function summarizeForAudit(array $configuration, string $hash, int $revision): array
    {
        return [
            'revision' => $revision,
            'content_sha256' => $hash,
            'privacy_mode' => $configuration['privacy']['mode'] ?? self::MODE_UNCONFIGURED,
            'privacy_version' => $configuration['privacy']['version'] ?? 'unconfigured',
            'privacy_effective_date' => $configuration['privacy']['effective_date'] ?? null,
            'privacy_external_url' => $configuration['privacy']['external_url'] ?? null,
            'privacy_template_key' => $configuration['privacy']['template_key'] ?? null,
            'terms_mode' => $configuration['terms']['mode'] ?? self::MODE_UNCONFIGURED,
            'terms_version' => $configuration['terms']['version'] ?? 'unconfigured',
            'terms_effective_date' => $configuration['terms']['effective_date'] ?? null,
            'terms_external_url' => $configuration['terms']['external_url'] ?? null,
            'terms_template_key' => $configuration['terms']['template_key'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>  $attributes
     */
    private function logSettingsChange(
        LegalNoticeConfiguration $record,
        string $event,
        ?array $old,
        array $attributes,
        ?User $actor,
    ): void {
        if (! function_exists('activity')) {
            return;
        }

        $logger = activity(self::AUDIT_LOG_NAME)
            ->performedOn($record)
            ->event($event)
            ->withChanges([
                'old' => $old ?? [],
                'attributes' => $attributes,
            ])
            ->withProperties([
                'scope' => $record->scope,
                'school_id' => $record->school_id,
                'revision' => $record->revision,
                'content_sha256' => $record->content_sha256,
                'ip_address' => request()?->ip(),
            ]);

        if ($actor instanceof User) {
            $logger->causedBy($actor);
        }

        $logger->log($event === 'legal_notices_created' ? 'Created legal notice configuration' : 'Updated legal notice configuration');
    }
}
