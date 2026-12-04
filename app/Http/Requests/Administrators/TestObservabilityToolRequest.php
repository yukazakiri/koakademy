<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Models\GeneralSetting;
use App\Services\ObservabilityToolsSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TestObservabilityToolRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateObservability', GeneralSetting::class) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tool' => ['required', 'string', Rule::in(ObservabilityToolsSettingsService::PROBEABLE_TOOLS)],
            'candidate' => ['sometimes', 'array'],
            'candidate.token' => ['nullable', 'string', 'max:2048'],
            'candidate.api_token' => ['nullable', 'string', 'max:2048'],
            'candidate.clear_token' => ['sometimes', 'boolean'],
            'candidate.ingest_uri' => ['nullable', 'string', 'max:255'],
            'candidate.server_url' => ['nullable', 'string', 'max:512'],
            'candidate.api_url' => ['nullable', 'string', 'max:512'],
        ];
    }
}
