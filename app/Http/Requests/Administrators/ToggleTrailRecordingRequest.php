<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Models\GeneralSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ToggleTrailRecordingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateObservability', GeneralSetting::class) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['pause', 'resume'])],
        ];
    }
}
