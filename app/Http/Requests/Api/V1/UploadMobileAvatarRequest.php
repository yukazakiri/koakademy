<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class UploadMobileAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'avatar' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'avatar.required' => 'Please choose a photo to upload.',
            'avatar.image' => 'Profile photo must be a valid image file.',
            'avatar.mimes' => 'Profile photo must be a JPG, PNG, or WebP image.',
            'avatar.max' => 'Profile photo must be 5 MB or smaller.',
        ];
    }
}
