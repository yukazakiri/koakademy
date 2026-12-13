<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Models\GeneralSetting;
use App\Services\Documents\BuiltInDocumentTemplateProvider;
use App\Services\Documents\DocumentTemplateRegistry;
use App\Services\Documents\DocumentTemplateSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateDocumentTemplateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateDocumentTemplates', GeneralSetting::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $registry = app(DocumentTemplateRegistry::class);
        $providerKeys = $registry->providerKeys();
        $selectedProvider = is_string($this->input('provider')) && in_array($this->input('provider'), $providerKeys, true)
            ? (string) $this->input('provider')
            : BuiltInDocumentTemplateProvider::PROVIDER_KEY;
        $templateKeys = $registry->templateKeysForProvider($selectedProvider);

        $rules = [
            'provider' => ['required', 'string', Rule::in($providerKeys)],
            'default_template' => ['required', 'string', Rule::in($templateKeys)],
            'document_templates' => ['nullable', 'array'],
            'options' => ['required', 'array'],
            'options.paper_size' => ['required', 'string', Rule::in(['A4', 'Letter', 'Legal'])],
            'options.accent_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'options.use_school_brand_color' => ['required', 'boolean'],
            'options.show_logo' => ['required', 'boolean'],
            'options.show_qr_verification' => ['required', 'boolean'],
            'options.show_signatories' => ['required', 'boolean'],
            'options.show_document_control_number' => ['required', 'boolean'],
            'options.footer_note' => ['nullable', 'string', 'max:400'],
            'options.signatories' => ['nullable', 'array'],
            'options.signatories.assessed_by_label' => ['nullable', 'string', 'max:80'],
            'options.signatories.registrar_label' => ['nullable', 'string', 'max:80'],
            'options.signatories.registrar_name' => ['nullable', 'string', 'max:120'],
            'options.signatories.cashier_label' => ['nullable', 'string', 'max:80'],
            'options.signatories.cashier_name' => ['nullable', 'string', 'max:120'],
            'change_reason' => ['nullable', 'string', 'max:255'],
        ];

        foreach (array_keys(DocumentTemplateSettingsService::DOCUMENT_TYPES) as $documentType) {
            $rules["document_templates.{$documentType}"] = ['nullable', 'string', Rule::in($templateKeys)];
        }

        return $rules;
    }
}
