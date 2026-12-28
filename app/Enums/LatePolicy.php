<?php

declare(strict_types=1);

namespace App\Enums;

enum LatePolicy: string
{
    case Allow = 'allow';
    case Block = 'block';
    case MarkLate = 'mark_late';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::Allow => 'Allow Late Submissions',
            self::Block => 'Block After Due Date',
            self::MarkLate => 'Accept and Mark Late',
        };
    }
}
