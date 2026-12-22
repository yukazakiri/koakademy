<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\LegalNoticeSettingsService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateLegalNoticeSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user instanceof User) {
            return false;
        }

        if (! $user->can('updateLegalNotices', GeneralSetting::class)) {
            return false;
        }

        $rawScopeType = $this->input('scope_type', 'installation');
        if (! is_string($rawScopeType)) {
            return true; // Let validation return 422 for malformed scope_type
        }
        $scopeType = $rawScopeType;
        $rawSchoolId = $this->input('school_id');
        $schoolId = (is_int($rawSchoolId) || (is_string($rawSchoolId) && ctype_digit($rawSchoolId))) ? (int) $rawSchoolId : null;

        if (! in_array($scopeType, ['installation', 'school'], true)) {
            return true; // Let validation return 422 for malformed scope_type
        }

        return $user->can('manageLegalNoticeScope', [GeneralSetting::class, $scopeType, $schoolId]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'scope_type' => ['required', Rule::in(['installation', 'school'])],
            'school_id' => ['nullable', 'integer', 'required_if:scope_type,school', 'exists:schools,id'],
            'enrollment_consent' => ['required', 'array'],
            'enrollment_consent.heading' => ['nullable', 'string', 'max:160'],
            'enrollment_consent.statement' => ['nullable', 'string', 'max:'.LegalNoticeSettingsService::MAX_STATEMENT_LENGTH],
            'enrollment_consent.marketing_label' => ['nullable', 'string', 'max:500'],
            'enrollment_consent.terms_acknowledgement_enabled' => ['sometimes', 'boolean'],
        ];

        foreach (['privacy', 'terms'] as $section) {
            $rules[$section] = ['required', 'array'];
            $rules["{$section}.mode"] = [
                'required',
                Rule::in([
                    LegalNoticeSettingsService::MODE_UNCONFIGURED,
                    LegalNoticeSettingsService::MODE_CUSTOM,
                    LegalNoticeSettingsService::MODE_EXTERNAL_URL,
                ]),
            ];
            $rules["{$section}.title"] = ['nullable', 'string', 'max:160'];
            $rules["{$section}.version"] = ['nullable', 'string', 'max:64'];
            $rules["{$section}.effective_date"] = ['nullable', 'date_format:Y-m-d'];
            $rules["{$section}.last_updated"] = ['nullable', 'date_format:Y-m-d'];
            $rules["{$section}.external_url"] = [
                'nullable',
                'string',
                'max:'.LegalNoticeSettingsService::MAX_URL_LENGTH,
                'url:http,https',
                'not_regex:/[\x00-\x1F\x7F]/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    if (! is_string($value) || LegalNoticeSettingsService::sanitizeExternalUrl($value) === null) {
                        $fail('The external URL must be a valid http:// or https:// URL without control characters or backslashes.');
                    }
                },
            ];
            $rules["{$section}.body"] = ['nullable', 'string', 'max:'.LegalNoticeSettingsService::MAX_BODY_LENGTH];
            $rules["{$section}.summary"] = ['nullable', 'string', 'max:'.LegalNoticeSettingsService::MAX_SUMMARY_LENGTH];
            $rules["{$section}.template_key"] = ['nullable', 'string', 'max:64'];
            $rules["{$section}.contact_name"] = ['nullable', 'string', 'max:160'];
            $rules["{$section}.contact_email"] = ['nullable', 'email', 'max:255'];
            $rules["{$section}.contact_phone"] = ['nullable', 'string', 'max:64'];
            $rules["{$section}.contact_address"] = ['nullable', 'string', 'max:500'];
            $rules["{$section}.regulator_info"] = ['nullable', 'string', 'max:'.LegalNoticeSettingsService::MAX_SUMMARY_LENGTH];
        }

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (['privacy', 'terms'] as $section) {
                    $rawMode = $this->input("{$section}.mode");
                    if (! is_string($rawMode)) {
                        continue;
                    }
                    $mode = $rawMode;
                    if ($mode === LegalNoticeSettingsService::MODE_UNCONFIGURED) {
                        continue;
                    }

                    $title = is_string($this->input("{$section}.title")) ? mb_trim($this->input("{$section}.title")) : '';
                    $version = is_string($this->input("{$section}.version")) ? mb_trim($this->input("{$section}.version")) : '';

                    if ($title === '') {
                        $validator->errors()->add("{$section}.title", 'A document title is required when publishing this notice.');
                    }

                    if ($version === '' || mb_strtolower($version) === 'unconfigured') {
                        $validator->errors()->add("{$section}.version", 'Please provide a version identifier (for example, 2026.1) when publishing this notice.');
                    }

                    if ($mode === LegalNoticeSettingsService::MODE_CUSTOM) {
                        $rawBody = $this->input("{$section}.body");
                        $body = is_string($rawBody) ? mb_trim($rawBody) : '';
                        if ($body === '') {
                            $validator->errors()->add("{$section}.body", 'Notice content is required when using custom inline content.');
                        } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body) === 1) {
                            $validator->errors()->add("{$section}.body", 'Notice content must not contain control characters.');
                        }
                    }

                    if ($mode === LegalNoticeSettingsService::MODE_EXTERNAL_URL) {
                        $rawExternalUrl = $this->input("{$section}.external_url");
                        $externalUrl = is_string($rawExternalUrl) ? mb_trim($rawExternalUrl) : '';
                        if ($externalUrl === '') {
                            $validator->errors()->add("{$section}.external_url", 'An https:// or http:// external URL is required when using external link mode.');
                        }
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['privacy', 'terms'] as $section) {
            $data = $this->input($section);
            if (! is_array($data)) {
                continue;
            }

            foreach (['external_url', 'effective_date', 'last_updated', 'contact_email', 'contact_phone', 'contact_name', 'contact_address', 'regulator_info', 'summary', 'body', 'template_key'] as $key) {
                if (array_key_exists($key, $data) && is_string($data[$key]) && mb_trim($data[$key]) === '') {
                    $data[$key] = null;
                }
            }

            $this->merge([$section => $data]);
        }

        if ($this->input('scope_type') === 'installation') {
            $this->merge(['school_id' => null]);
        }
    }
}
