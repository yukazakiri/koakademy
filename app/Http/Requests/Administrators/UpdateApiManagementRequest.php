<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Models\GeneralSetting;
use App\Services\GeneralSettingsService;
use App\Services\MobilePasskeySettingsService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateApiManagementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateApi', GeneralSetting::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'public_api_enabled' => ['required', 'boolean'],
            'public_settings_enabled' => ['required', 'boolean'],
            'public_settings_fields' => ['required', 'array'],
            'public_settings_fields.*' => [
                'string',
                Rule::in(array_keys(GeneralSettingsService::publicApiFieldDefinitions())),
            ],
            'mcp_enabled' => ['sometimes', 'boolean'],
            'mcp_write_enabled' => ['sometimes', 'boolean'],
            'mcp_student_self_service_enabled' => ['sometimes', 'boolean'],
            'mcp_modules' => ['sometimes', 'array'],
            'mcp_modules.*' => ['boolean'],
            'site_name' => ['nullable', 'string', 'max:255'],
            'site_description' => ['nullable', 'string'],
            'theme_color' => ['nullable', 'string', 'max:50'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'support_phone' => ['nullable', 'string', 'max:50'],
            'social_network' => ['nullable', 'array'],
            'social_network.facebook' => ['nullable', 'url', 'max:255'],
            'social_network.instagram' => ['nullable', 'url', 'max:255'],
            'social_network.twitter' => ['nullable', 'url', 'max:255'],
            'social_network.linkedin' => ['nullable', 'url', 'max:255'],
            'social_network.youtube' => ['nullable', 'url', 'max:255'],
            'social_network.tiktok' => ['nullable', 'url', 'max:255'],
            'school_portal_url' => ['nullable', 'url', 'max:255'],
            'school_portal_enabled' => ['required', 'boolean'],
            'online_enrollment_enabled' => ['required', 'boolean'],
            'school_portal_maintenance' => ['required', 'boolean'],
            'school_portal_title' => ['nullable', 'string', 'max:255'],
            'school_portal_description' => ['nullable', 'string'],
            'mobile_passkeys' => ['sometimes', 'array'],
            'mobile_passkeys.mode' => ['required_with:mobile_passkeys', 'string', Rule::in(['auto', 'enabled', 'disabled'])],
            'mobile_passkeys.include_official_app' => ['required_with:mobile_passkeys', 'boolean'],
            'mobile_passkeys.official_extra_sha256' => ['nullable', 'array', 'max:10'],
            'mobile_passkeys.official_extra_sha256.*' => [
                'string',
                'max:128',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || MobilePasskeySettingsService::normalizeSha256($value) === null) {
                        $fail('Each official Android SHA-256 fingerprint must be a valid 64-character hex fingerprint.');
                    }
                },
            ],
            'mobile_passkeys.white_label_apps' => ['nullable', 'array', 'max:25'],
            'mobile_passkeys.white_label_apps.*.label' => ['required', 'string', 'max:120'],
            'mobile_passkeys.white_label_apps.*.package_name' => [
                'required',
                'string',
                'max:180',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! MobilePasskeySettingsService::isValidPackageName($value)) {
                        $fail('Enter a valid reverse-DNS Android package name (e.g. edu.school.hub).');
                    }
                },
            ],
            'mobile_passkeys.white_label_apps.*.enabled' => ['required', 'boolean'],
            'mobile_passkeys.white_label_apps.*.sha256_fingerprints' => ['required', 'array', 'min:1', 'max:10'],
            'mobile_passkeys.white_label_apps.*.sha256_fingerprints.*' => [
                'string',
                'max:128',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || MobilePasskeySettingsService::normalizeSha256($value) === null) {
                        $fail('Each white-label SHA-256 fingerprint must be a valid 64-character hex fingerprint.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'public_settings_fields.required' => 'Select at least one field to manage for the public website API.',
            'public_settings_fields.*.in' => 'One of the selected public API fields is not supported.',
        ];
    }
}
