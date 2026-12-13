<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\TenantContext;
use App\Settings\SiteSettings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\Activitylog\Models\Activity;

final readonly class DocumentTemplateSettingsService
{
    public const string CONFIG_KEY = 'document_templates';

    public const string AUDIT_LOG_NAME = 'document_templates';

    /**
     * Canonical document types configurable in System Settings.
     *
     * @var array<string, array{key: string, label: string, description: string, default_orientation: string}>
     */
    public const array DOCUMENT_TYPES = [
        'assessment_form' => [
            'key' => 'assessment_form',
            'label' => 'Assessment Form',
            'description' => 'Student load, class schedule matrix, tuition breakdown, and payment schedule sent to students.',
            'default_orientation' => 'landscape',
        ],
        'certificate_of_enrollment' => [
            'key' => 'certificate_of_enrollment',
            'label' => 'Certificate of Enrollment (COR)',
            'description' => 'Official registrar certification confirming active enrollment and enrolled subject load.',
            'default_orientation' => 'portrait',
        ],
        'registration_form' => [
            'key' => 'registration_form',
            'label' => 'Registration Form',
            'description' => 'Student, adviser, or receipt copy of registered subjects, sections, and class schedules.',
            'default_orientation' => 'portrait',
        ],
        'grade_report' => [
            'key' => 'grade_report',
            'label' => 'Grade Report',
            'description' => 'Term grade record, transcript-style sheet, or grade slip with weighted GWA.',
            'default_orientation' => 'portrait',
        ],
        'official_receipt' => [
            'key' => 'official_receipt',
            'label' => 'Official eReceipt',
            'description' => 'Cryptographically signed payment receipt with QR verification code.',
            'default_orientation' => 'portrait',
        ],
        'official_invoice' => [
            'key' => 'official_invoice',
            'label' => 'Official eInvoice / SOA',
            'description' => 'Statement of Account / official balance invoice issued by finance.',
            'default_orientation' => 'portrait',
        ],
    ];

    public function __construct(
        private SiteSettings $siteSettings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'provider' => (string) config('document-templates.default_provider', BuiltInDocumentTemplateProvider::PROVIDER_KEY),
            'default_template' => (string) config('document-templates.default_template', BuiltInDocumentTemplateProvider::DEFAULT_TEMPLATE),
            'document_templates' => [
                'assessment_form' => null,
                'certificate_of_enrollment' => null,
                'registration_form' => null,
                'grade_report' => null,
                'official_receipt' => null,
                'official_invoice' => null,
            ],
            'options' => [
                'paper_size' => 'A4',
                'accent_color' => '#1e40af',
                'use_school_brand_color' => false,
                'show_logo' => true,
                'show_qr_verification' => true,
                'show_signatories' => true,
                'show_document_control_number' => true,
                'footer_note' => '',
                'signatories' => [
                    'assessed_by_label' => 'Assessed By',
                    'registrar_label' => 'Registrar',
                    'registrar_name' => '',
                    'cashier_label' => 'Cashier',
                    'cashier_name' => '',
                ],
            ],
            'revision' => 1,
            'updated_at' => null,
            'updated_by' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $settings = GeneralSetting::query()->first();
        $configured = is_array($settings?->more_configs[self::CONFIG_KEY] ?? null)
            ? $settings->more_configs[self::CONFIG_KEY]
            : [];

        $normalized = $this->normalize($configured);
        $normalized['options']['effective_accent_color'] = $this->resolveEffectiveAccentColor($normalized['options']);

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function update(array $payload, ?User $actor = null, ?string $reason = null): array
    {
        $settings = GeneralSetting::firstOrCreateGlobal([
            'site_name' => (string) (config('app.name') ?: 'KoAkademy'),
        ]);

        $beforeRaw = is_array($settings->more_configs[self::CONFIG_KEY] ?? null)
            ? $settings->more_configs[self::CONFIG_KEY]
            : [];
        $before = $this->normalize($beforeRaw);

        $merged = $this->normalize($payload);
        $merged['revision'] = (int) ($before['revision'] ?? 1) + 1;
        $merged['updated_at'] = now()->toIso8601String();
        $merged['updated_by'] = $actor instanceof User
            ? [
                'id' => $actor->id,
                'name' => $actor->name,
                'email' => $actor->email,
            ]
            : null;

        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $moreConfigs[self::CONFIG_KEY] = $merged;
        $settings->update(['more_configs' => $moreConfigs]);

        $diff = $this->computeDiff($before, $merged);

        $this->recordAudit(
            settings: $settings,
            event: 'updated',
            description: 'Updated document template provider settings',
            actor: $actor,
            revision: (int) $merged['revision'],
            reason: $reason,
            changedKeys: $diff['changed_keys'],
            old: $diff['old'],
            attributes: $diff['attributes'],
        );

        $merged['options']['effective_accent_color'] = $this->resolveEffectiveAccentColor($merged['options']);

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    public function resetToDefaults(?User $actor = null, ?string $reason = null): array
    {
        $settings = GeneralSetting::firstOrCreateGlobal([
            'site_name' => (string) (config('app.name') ?: 'KoAkademy'),
        ]);

        $beforeRaw = is_array($settings->more_configs[self::CONFIG_KEY] ?? null)
            ? $settings->more_configs[self::CONFIG_KEY]
            : [];
        $before = $this->normalize($beforeRaw);

        $defaults = self::defaults();
        $defaults['revision'] = (int) ($before['revision'] ?? 1) + 1;
        $defaults['updated_at'] = now()->toIso8601String();
        $defaults['updated_by'] = $actor instanceof User
            ? [
                'id' => $actor->id,
                'name' => $actor->name,
                'email' => $actor->email,
            ]
            : null;

        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $moreConfigs[self::CONFIG_KEY] = $defaults;
        $settings->update(['more_configs' => $moreConfigs]);

        $diff = $this->computeDiff($before, $defaults);

        $this->recordAudit(
            settings: $settings,
            event: 'reset',
            description: 'Reset document template settings to KoAkademy Assessment Classic defaults',
            actor: $actor,
            revision: (int) $defaults['revision'],
            reason: $reason,
            changedKeys: $diff['changed_keys'],
            old: $diff['old'],
            attributes: $diff['attributes'],
        );

        $defaults['options']['effective_accent_color'] = $this->resolveEffectiveAccentColor($defaults['options']);

        return $defaults;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function auditHistory(int $limit = 20): array
    {
        $bounded = max(1, min(100, $limit));

        return Activity::query()
            ->where('log_name', self::AUDIT_LOG_NAME)
            ->with('causer:id,name,email')
            ->latest('id')
            ->limit($bounded)
            ->get()
            ->map(fn (Activity $activity): array => $this->serializeActivity($activity))
            ->values()
            ->all();
    }

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginatedAuditHistory(int $perPage = 20): LengthAwarePaginator
    {
        $bounded = max(1, min(50, $perPage));

        return Activity::query()
            ->where('log_name', self::AUDIT_LOG_NAME)
            ->with('causer:id,name,email')
            ->latest('id')
            ->paginate($bounded)
            ->through(fn (Activity $activity): array => $this->serializeActivity($activity));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalize(array $raw): array
    {
        $defaults = self::defaults();
        $rawDocTemplates = is_array($raw['document_templates'] ?? null) ? $raw['document_templates'] : [];
        $normalizedDocTemplates = [];

        foreach (array_keys(self::DOCUMENT_TYPES) as $typeKey) {
            $value = $rawDocTemplates[$typeKey] ?? null;
            $normalizedDocTemplates[$typeKey] = is_string($value) && mb_trim($value) !== ''
                ? mb_trim($value)
                : null;
        }

        $rawOptions = is_array($raw['options'] ?? null) ? $raw['options'] : [];
        $rawSignatories = is_array($rawOptions['signatories'] ?? null) ? $rawOptions['signatories'] : [];
        $defaultOptions = $defaults['options'];
        $defaultSignatories = $defaultOptions['signatories'];

        $paperSize = is_string($rawOptions['paper_size'] ?? null) ? mb_trim($rawOptions['paper_size']) : $defaultOptions['paper_size'];
        if (! in_array($paperSize, ['A4', 'Letter', 'Legal'], true)) {
            $paperSize = $defaultOptions['paper_size'];
        }

        $accentColor = is_string($rawOptions['accent_color'] ?? null) ? mb_trim($rawOptions['accent_color']) : $defaultOptions['accent_color'];
        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $accentColor) !== 1) {
            $accentColor = $defaultOptions['accent_color'];
        }

        $provider = is_string($raw['provider'] ?? null) && mb_trim($raw['provider']) !== ''
            ? mb_trim($raw['provider'])
            : $defaults['provider'];

        $defaultTemplate = is_string($raw['default_template'] ?? null) && mb_trim($raw['default_template']) !== ''
            ? mb_trim($raw['default_template'])
            : $defaults['default_template'];

        return [
            'provider' => $provider,
            'default_template' => $defaultTemplate,
            'document_templates' => $normalizedDocTemplates,
            'options' => [
                'paper_size' => $paperSize,
                'accent_color' => mb_strtolower($accentColor),
                'use_school_brand_color' => (bool) ($rawOptions['use_school_brand_color'] ?? $defaultOptions['use_school_brand_color']),
                'show_logo' => (bool) ($rawOptions['show_logo'] ?? $defaultOptions['show_logo']),
                'show_qr_verification' => (bool) ($rawOptions['show_qr_verification'] ?? $defaultOptions['show_qr_verification']),
                'show_signatories' => (bool) ($rawOptions['show_signatories'] ?? $defaultOptions['show_signatories']),
                'show_document_control_number' => (bool) ($rawOptions['show_document_control_number'] ?? $defaultOptions['show_document_control_number']),
                'footer_note' => mb_substr(mb_trim((string) ($rawOptions['footer_note'] ?? $defaultOptions['footer_note'])), 0, 400),
                'signatories' => [
                    'assessed_by_label' => mb_substr(mb_trim((string) ($rawSignatories['assessed_by_label'] ?? $defaultSignatories['assessed_by_label'])), 0, 80) ?: $defaultSignatories['assessed_by_label'],
                    'registrar_label' => mb_substr(mb_trim((string) ($rawSignatories['registrar_label'] ?? $defaultSignatories['registrar_label'])), 0, 80) ?: $defaultSignatories['registrar_label'],
                    'registrar_name' => mb_substr(mb_trim((string) ($rawSignatories['registrar_name'] ?? $defaultSignatories['registrar_name'])), 0, 120),
                    'cashier_label' => mb_substr(mb_trim((string) ($rawSignatories['cashier_label'] ?? $defaultSignatories['cashier_label'])), 0, 80) ?: $defaultSignatories['cashier_label'],
                    'cashier_name' => mb_substr(mb_trim((string) ($rawSignatories['cashier_name'] ?? $defaultSignatories['cashier_name'])), 0, 120),
                ],
            ],
            'revision' => max(1, (int) ($raw['revision'] ?? 1)),
            'updated_at' => is_string($raw['updated_at'] ?? null) ? $raw['updated_at'] : null,
            'updated_by' => is_array($raw['updated_by'] ?? null) ? $raw['updated_by'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveEffectiveAccentColor(array $options): string
    {
        if ((bool) ($options['use_school_brand_color'] ?? false)) {
            $brandColor = is_string($this->siteSettings->theme_color)
                ? mb_trim($this->siteSettings->theme_color)
                : '';

            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $brandColor) === 1) {
                return mb_strtolower($brandColor);
            }
        }

        $configured = is_string($options['accent_color'] ?? null) ? mb_trim($options['accent_color']) : '';

        return preg_match('/^#[0-9A-Fa-f]{6}$/', $configured) === 1 ? mb_strtolower($configured) : '#1e40af';
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{changed_keys: list<string>, old: array<string, mixed>, attributes: array<string, mixed>}
     */
    private function computeDiff(array $before, array $after): array
    {
        $flatBefore = $this->flattenConfig($before);
        $flatAfter = $this->flattenConfig($after);

        $changedKeys = [];
        $old = [];
        $attributes = [];

        foreach (array_unique(array_merge(array_keys($flatBefore), array_keys($flatAfter))) as $key) {
            $oldValue = $flatBefore[$key] ?? null;
            $newValue = $flatAfter[$key] ?? null;

            if ($oldValue !== $newValue) {
                $changedKeys[] = $key;
                $old[$key] = $oldValue;
                $attributes[$key] = $newValue;
            }
        }

        return [
            'changed_keys' => $changedKeys,
            'old' => $old,
            'attributes' => $attributes,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function flattenConfig(array $config): array
    {
        $flat = [
            'provider' => $config['provider'] ?? null,
            'default_template' => $config['default_template'] ?? null,
        ];

        foreach ((array) ($config['document_templates'] ?? []) as $docKey => $value) {
            $flat["document_templates.{$docKey}"] = $value;
        }

        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        foreach (['paper_size', 'accent_color', 'use_school_brand_color', 'show_logo', 'show_qr_verification', 'show_signatories', 'show_document_control_number', 'footer_note'] as $optKey) {
            $flat["options.{$optKey}"] = $options[$optKey] ?? null;
        }

        $signatories = is_array($options['signatories'] ?? null) ? $options['signatories'] : [];
        foreach (['assessed_by_label', 'registrar_label', 'registrar_name', 'cashier_label', 'cashier_name'] as $sigKey) {
            $flat["options.signatories.{$sigKey}"] = $signatories[$sigKey] ?? null;
        }

        return $flat;
    }

    /**
     * @param  list<string>  $changedKeys
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $attributes
     */
    private function recordAudit(
        GeneralSetting $settings,
        string $event,
        string $description,
        ?User $actor,
        int $revision,
        ?string $reason,
        array $changedKeys,
        array $old,
        array $attributes,
    ): void {
        if (! function_exists('activity')) {
            return;
        }

        $schoolId = app(TenantContext::class)->getCurrentSchoolId() ?? $actor?->school_id;
        $normalizedReason = is_string($reason) && mb_trim($reason) !== '' ? mb_substr(mb_trim($reason), 0, 255) : null;

        $logger = activity(self::AUDIT_LOG_NAME)
            ->performedOn($settings)
            ->event($event)
            ->withChanges([
                'old' => $old,
                'attributes' => $attributes,
            ])
            ->withProperties([
                'school_id' => $schoolId,
                'section' => self::CONFIG_KEY,
                'revision' => $revision,
                'reason' => $normalizedReason,
                'changed_keys' => $changedKeys,
                'old' => $old,
                'attributes' => $attributes,
                'ip_address' => request()?->ip(),
            ]);

        if ($actor instanceof User) {
            $logger->causedBy($actor);
        }

        $logger->log($description);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeActivity(Activity $activity): array
    {
        $props = $activity->properties?->toArray() ?? [];

        return [
            'id' => $activity->id,
            'event' => (string) ($activity->event ?? 'updated'),
            'description' => (string) $activity->description,
            'revision' => isset($props['revision']) && is_numeric($props['revision']) ? (int) $props['revision'] : null,
            'reason' => isset($props['reason']) && is_string($props['reason']) ? $props['reason'] : null,
            'changed_keys' => is_array($props['changed_keys'] ?? null) ? array_values($props['changed_keys']) : [],
            'old' => is_array($props['old'] ?? null) ? $props['old'] : [],
            'attributes' => is_array($props['attributes'] ?? null) ? $props['attributes'] : [],
            'ip_address' => isset($props['ip_address']) && is_string($props['ip_address']) ? $props['ip_address'] : null,
            'causer' => $activity->causer instanceof User
                ? [
                    'id' => $activity->causer->id,
                    'name' => $activity->causer->name,
                    'email' => $activity->causer->email,
                ]
                : null,
            'created_at' => $activity->created_at?->toIso8601String(),
            'created_at_human' => $activity->created_at?->diffForHumans() ?? '',
        ];
    }
}
