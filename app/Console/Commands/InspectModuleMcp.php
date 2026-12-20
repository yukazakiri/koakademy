<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\ModuleMcpRegistry;
use App\Mcp\Servers\KoAkademyServer;
use App\Modules\ModuleManifestRepository;
use Illuminate\Console\Command;
use Override;

final class InspectModuleMcp extends Command
{
    #[Override]
    protected $signature = 'modules:mcp-inspect
        {--module= : Filter output to a specific module name, alias, or prefix}
        {--all : Include Composer-installed extensions even when vendor scanning is disabled}
        {--json : Output machine-readable JSON instead of tables}';

    #[Override]
    protected $description = 'Inspect all installed extension modules\' MCP tools, resources, prompts, skills, and validation status.';

    public function handle(ModuleManifestRepository $manifests, ModuleMcpRegistry $registry): int
    {
        if ($this->option('all')) {
            config(['modules.scan.enabled' => true]);
        }

        $filter = is_string($this->option('module')) ? mb_trim($this->option('module')) : '';
        $entries = $registry->inspectAll();

        if ($filter !== '') {
            $needle = mb_strtolower($filter);
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => strcasecmp((string) $entry['name'], $needle) === 0
                    || strcasecmp((string) $entry['alias'], $needle) === 0
                    || strcasecmp((string) $entry['prefix'], $needle) === 0,
            ));
        }

        $validationErrors = class_exists(\Laravel\Mcp\Server\Tool::class)
            ? $registry->validateModules(
                $manifests->installed(),
                KoAkademyServer::coreTools(),
                KoAkademyServer::coreResources(),
                KoAkademyServer::corePrompts(),
            )
            : [];

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'modules' => $entries,
                'validation_errors' => $validationErrors,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $validationErrors === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($entries === []) {
            $this->warn($filter !== '' ? "No installed module matched [{$filter}]." : 'No installed modules found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = [
                (string) $entry['name'],
                (string) $entry['prefix'],
                (string) $entry['status'],
                $entry['first_party'] ? '1st-party' : '3rd-party',
                (string) count($entry['tools']),
                (string) count($entry['resources']),
                (string) count($entry['prompts']),
                (string) count($entry['skills']),
                implode(', ', $entry['redact_keys']),
            ];
        }

        $this->table(
            ['Module', 'Prefix', 'Status', 'Origin', 'Tools', 'Resources', 'Prompts', 'Skills', 'Redact Keys'],
            $rows,
        );

        foreach ($entries as $entry) {
            if ($entry['tools'] === [] && $entry['resources'] === [] && $entry['prompts'] === [] && $entry['skills'] === []) {
                continue;
            }

            $this->newLine();
            $this->info("{$entry['name']} (v{$entry['version']}, prefix: {$entry['prefix']}-, status: {$entry['status']})");

            foreach ($entry['tools'] as $tool) {
                if (isset($tool['error'])) {
                    $this->error("  [tool:error] {$tool['class']} — {$tool['error']}");

                    continue;
                }

                $mode = $tool['is_read_only']
                    ? 'read-only'
                    : ($tool['read_only_actions'] !== []
                        ? 'mixed (read-only actions: '.implode(', ', $tool['read_only_actions']).')'
                        : 'mutating (approval required)');
                $this->line("  [tool] {$tool['name']} [{$mode}]");
            }

            foreach ($entry['resources'] as $resource) {
                $label = isset($resource['error'])
                    ? "{$resource['class']} — {$resource['error']}"
                    : (string) $resource['uri'];
                $this->line("  [resource] {$label}");
            }

            foreach ($entry['prompts'] as $prompt) {
                $label = isset($prompt['error'])
                    ? "{$prompt['class']} — {$prompt['error']}"
                    : (string) $prompt['name'];
                $this->line("  [prompt] {$label}");
            }

            foreach ($entry['skills'] as $skillUri) {
                $this->line("  [skill] {$skillUri}");
            }
        }

        if ($validationErrors !== []) {
            $this->newLine();
            $this->error('Validation errors:');
            foreach ($validationErrors as $error) {
                $this->error("  - {$error}");
            }

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('All inspected module MCP contracts passed validation.');

        return self::SUCCESS;
    }
}
