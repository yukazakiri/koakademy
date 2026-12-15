<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\DocumentTemplateProvider;
use Throwable;

final class DocumentTemplateRegistry
{
    /** @var array<string, DocumentTemplateProvider>|null */
    private ?array $resolvedProviders = null;

    public function __construct(
        private readonly DocumentTemplateSettingsService $settingsService,
    ) {}

    /**
     * Public provider metadata safe for frontend & API serialization (no PHP class names).
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     supported_document_types: list<string>,
     *     templates: list<array<string, mixed>>
     * }>
     */
    public function providers(): array
    {
        $list = [];

        foreach ($this->loadProviders() as $provider) {
            $list[] = [
                'key' => $provider->key(),
                'label' => $provider->label(),
                'description' => $provider->description(),
                'supported_document_types' => $provider->supportedDocumentTypes(),
                'templates' => $provider->templates(),
            ];
        }

        return $list;
    }

    /**
     * @return list<string>
     */
    public function providerKeys(): array
    {
        return array_keys($this->loadProviders());
    }

    public function getProvider(string $key): ?DocumentTemplateProvider
    {
        return $this->loadProviders()[$key] ?? null;
    }

    /**
     * @return list<string>
     */
    public function templateKeysForProvider(string $providerKey): array
    {
        $provider = $this->getProvider($providerKey) ?? $this->fallbackProvider();

        return array_values(array_map(
            static fn (array $template): string => (string) $template['key'],
            $provider->templates(),
        ));
    }

    /**
     * @return list<array{key: string, label: string, description: string, default_orientation: string}>
     */
    public function documentTypes(): array
    {
        return array_values(DocumentTemplateSettingsService::DOCUMENT_TYPES);
    }

    /**
     * Resolve the active template provider, view, PDF page options, and theme tokens for a document type.
     *
     * @param  array<string, mixed>  $runtimeOptions
     * @return array{
     *     provider_key: string,
     *     provider_label: string,
     *     template_key: string,
     *     template_label: string,
     *     version: string,
     *     revision: int,
     *     header_value: string,
     *     view: string,
     *     pdf_options: array<string, mixed>,
     *     theme: array<string, mixed>
     * }
     */
    public function resolve(
        string $documentType,
        ?string $overrideTemplateKey = null,
        ?string $overrideProviderKey = null,
        array $runtimeOptions = [],
    ): array {
        $settings = $this->settingsService->get();

        $providerKey = is_string($overrideProviderKey) && mb_trim($overrideProviderKey) !== ''
            ? mb_trim($overrideProviderKey)
            : (string) ($settings['provider'] ?? BuiltInDocumentTemplateProvider::PROVIDER_KEY);

        $provider = $this->getProvider($providerKey) ?? $this->fallbackProvider();

        $perDocumentKey = is_array($settings['document_templates'] ?? null)
            ? ($settings['document_templates'][$documentType] ?? null)
            : null;

        $templateKey = is_string($overrideTemplateKey) && mb_trim($overrideTemplateKey) !== ''
            ? mb_trim($overrideTemplateKey)
            : (is_string($perDocumentKey) && mb_trim($perDocumentKey) !== ''
                ? mb_trim($perDocumentKey)
                : (string) ($settings['default_template'] ?? BuiltInDocumentTemplateProvider::DEFAULT_TEMPLATE));

        $persistedOptions = is_array($settings['options'] ?? null) ? $settings['options'] : [];
        $mergedOptions = array_replace_recursive($persistedOptions, $runtimeOptions);

        // If runtimeOptions supplied an explicit accent_color without use_school_brand_color, keep effective_accent_color aligned.
        if (isset($runtimeOptions['accent_color']) && ! (bool) ($mergedOptions['use_school_brand_color'] ?? false)) {
            $mergedOptions['effective_accent_color'] = $runtimeOptions['accent_color'];
        }

        $resolved = $provider->resolve($documentType, $templateKey, $mergedOptions);
        $revision = (int) ($settings['revision'] ?? 1);

        return [
            ...$resolved,
            'revision' => $revision,
            'header_value' => $resolved['provider_key'].':'.$resolved['template_key'],
        ];
    }

    /**
     * @return array<string, DocumentTemplateProvider>
     */
    private function loadProviders(): array
    {
        if ($this->resolvedProviders !== null) {
            return $this->resolvedProviders;
        }

        $definitions = config('document-templates.providers', []);
        $providers = [];

        if (is_array($definitions)) {
            foreach ($definitions as $configKey => $definition) {
                if (! is_array($definition) || ! ($definition['enabled'] ?? true)) {
                    continue;
                }

                $class = $definition['class'] ?? null;
                if (! is_string($class) || $class === '' || ! class_exists($class)) {
                    continue;
                }

                try {
                    $instance = app($class);
                } catch (Throwable) {
                    continue;
                }

                if (! $instance instanceof DocumentTemplateProvider) {
                    continue;
                }

                $key = is_string($configKey) && $configKey !== '' ? $configKey : $instance->key();
                $providers[$key] = $instance;
            }
        }

        if ($providers === []) {
            $builtin = app(BuiltInDocumentTemplateProvider::class);
            $providers[$builtin->key()] = $builtin;
        }

        $this->resolvedProviders = $providers;

        return $this->resolvedProviders;
    }

    private function fallbackProvider(): DocumentTemplateProvider
    {
        $providers = $this->loadProviders();
        $defaultKey = (string) config('document-templates.default_provider', BuiltInDocumentTemplateProvider::PROVIDER_KEY);

        if (isset($providers[$defaultKey])) {
            return $providers[$defaultKey];
        }

        return reset($providers) ?: app(BuiltInDocumentTemplateProvider::class);
    }
}
