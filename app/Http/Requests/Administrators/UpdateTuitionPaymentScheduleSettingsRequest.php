<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Enums\StudentType;
use App\Models\GeneralSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateTuitionPaymentScheduleSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateTuitionPaymentSchedule', GeneralSetting::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'profiles' => ['required', 'array'],
            'profiles.*.enabled' => ['required', 'boolean'],
            'profiles.*.installments' => ['sometimes', 'array', 'min:1', 'max:12'],
            'profiles.*.installments.*.key' => ['required_with:profiles.*.installments', 'string', 'max:32'],
            'profiles.*.installments.*.label' => ['required_with:profiles.*.installments', 'string', 'max:64'],
            'profiles.*.installments.*.percentage' => ['required_with:profiles.*.installments', 'numeric', 'min:0', 'max:100'],
            'profiles.*.installments.*.rounded' => ['required_with:profiles.*.installments', 'boolean'],
            'profiles.*.installments.*.is_remainder' => ['required_with:profiles.*.installments', 'boolean'],
            'profiles.*.percentages' => ['required_without:profiles.*.installments', 'array'],
            'profiles.*.percentages.*' => ['numeric', 'min:0', 'max:100'],
            'profiles.*.rounding_increment' => ['required', 'numeric', 'min:0.01', 'max:10000'],
            'profiles.*.rounding_mode' => ['required', Rule::in(['nearest', 'down', 'up'])],
            'profiles.*.rounded_terms' => ['required_without:profiles.*.installments', 'array'],
            'profiles.*.rounded_terms.*' => ['string', 'max:32'],
            'profiles.*.remainder_term' => ['required_without:profiles.*.installments', 'string', 'max:32'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('profiles', []) as $studentType => $profile) {
                if (StudentType::tryFrom((string) $studentType) === null) {
                    $validator->errors()->add("profiles.{$studentType}", 'The student type is invalid.');

                    continue;
                }

                if (isset($profile['installments']) && is_array($profile['installments'])) {
                    $keys = [];
                    $total = 0.0;
                    $remainderCount = 0;

                    foreach (array_values($profile['installments']) as $index => $item) {
                        $normalizedKey = Str::slug((string) ($item['key'] ?? ''), '_');
                        if ($normalizedKey === '') {
                            $validator->errors()->add("profiles.{$studentType}.installments.{$index}.key", 'Each installment must have a valid identifier.');
                        } elseif (in_array($normalizedKey, $keys, true)) {
                            $validator->errors()->add("profiles.{$studentType}.installments.{$index}.key", 'Installment identifiers must be unique within a profile.');
                        } else {
                            $keys[] = $normalizedKey;
                        }

                        $total += (float) ($item['percentage'] ?? 0);
                        $isRemainder = (bool) ($item['is_remainder'] ?? false);
                        $isRounded = (bool) ($item['rounded'] ?? false);
                        if ($isRemainder) {
                            $remainderCount++;
                            if ($isRounded) {
                                $validator->errors()->add("profiles.{$studentType}.installments.{$index}.rounded", 'The exact remainder installment cannot also be rounded.');
                            }
                        }
                    }

                    if ($remainderCount !== 1) {
                        $validator->errors()->add("profiles.{$studentType}.installments", 'Select exactly one installment to absorb the exact remainder.');
                    }

                    if (abs($total - 100) > 0.001) {
                        $validator->errors()->add("profiles.{$studentType}.installments", 'The installment percentages must total 100%.');
                    }

                    continue;
                }

                $percentages = is_array($profile['percentages'] ?? null) ? $profile['percentages'] : [];
                $total = collect($percentages)->sum(fn ($value): float => (float) $value);
                if (abs($total - 100) > 0.001) {
                    $validator->errors()->add("profiles.{$studentType}.percentages", 'The installment percentages must total 100%.');
                }
                if (isset($profile['remainder_term']) && ! array_key_exists((string) $profile['remainder_term'], $percentages)) {
                    $validator->errors()->add("profiles.{$studentType}.remainder_term", 'The exact remainder term must exist in percentages.');
                }
                if (in_array($profile['remainder_term'] ?? null, $profile['rounded_terms'] ?? [], true)) {
                    $validator->errors()->add("profiles.{$studentType}.rounded_terms", 'The exact remainder term cannot also be rounded.');
                }
            }
        }];
    }
}
