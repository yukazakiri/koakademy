<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RequiresCapability
{
    public function __construct(public string $key) {}
}
