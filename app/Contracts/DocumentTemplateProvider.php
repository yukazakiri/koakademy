<?php

declare(strict_types=1);

namespace App\Contracts;

interface DocumentTemplateProvider
{
    public function key(): string;

    public function label(): string;

    public function description(): string;

    /**
     * Canonical document type keys supported by this provider.
     *
     * @return list<string>
     */
    public function supportedDocumentTypes(): array;

    /**
     * Selectable document design/layout definitions exposed to System Settings.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     is_default: bool,
     *     badge: string,
     *     supported_types: list<string>,
     *     preview_palette: array{primary: string, accent: string, surface: string, border: string}
     * }>
     */
    public function templates(): array;

    /**
     * Resolve the Blade view, PDF page options, and theme tokens for a document type.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     provider_key: string,
     *     provider_label: string,
     *     template_key: string,
     *     template_label: string,
     *     version: string,
     *     view: string,
     *     pdf_options: array<string, mixed>,
     *     theme: array<string, mixed>
     * }
     */
    public function resolve(string $documentType, ?string $templateKey = null, array $options = []): array;
}
