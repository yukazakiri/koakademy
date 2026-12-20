<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use Attribute;

/**
 * Declares which `action` argument values on a multi-action MCP tool are strictly
 * read-only (for example `list`, `get`, `preview`, `inspect`).
 *
 * Used by KoAkademy's dynamic AI agent bridge (`ExecuteModuleMcpTool`) to allow
 * read-only preview/inspection calls without an interactive approval prompt while
 * requiring explicit human approval for every mutating action.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ReadOnlyActions
{
    /** @var list<string> */
    public array $actions;

    /**
     * @param  list<string>  $actions
     */
    public function __construct(array $actions)
    {
        $normalized = [];
        foreach ($actions as $action) {
            $value = mb_strtolower(mb_trim($action));
            if ($value !== '') {
                $normalized[] = $value;
            }
        }

        $this->actions = array_values(array_unique($normalized));
    }

    public function allows(?string $action): bool
    {
        if ($action === null) {
            return false;
        }

        return in_array(mb_strtolower(mb_trim($action)), $this->actions, true);
    }
}
