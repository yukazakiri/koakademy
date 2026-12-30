<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\McpAuditLog;
use Illuminate\Console\Command;
use Override;
use Spatie\Activitylog\Models\Activity;

final class CheckAuditDatabasePrivileges extends Command
{
    #[Override]
    protected $signature = 'audit:check-db-privileges';

    #[Override]
    protected $description = 'Check that the PostgreSQL application role can read and append, but cannot alter audit evidence.';

    public function handle(): int
    {
        $passed = true;

        foreach ([new Activity, new McpAuditLog] as $model) {
            $connection = $model->getConnection();
            $table = $model->getTable();

            if ($connection->getDriverName() !== 'pgsql') {
                $this->error("{$table}: PostgreSQL privilege verification unavailable on this connection.");
                $passed = false;

                continue;
            }

            // Check effective privileges, including inherited and column-level grants.
            // No DDL, writes, record access or permission changes are performed.
            $result = $connection->selectOne(<<<'SQL'
                SELECT current_user AS runtime_role,
                       pg_has_role(current_user, c.relowner, 'MEMBER') AS owner_or_member,
                       r.rolsuper AS is_superuser,
                       r.rolcreaterole AS can_create_roles,
                       has_table_privilege(current_user, c.oid, 'SELECT') AS can_select,
                       has_table_privilege(current_user, c.oid, 'INSERT') AS can_insert,
                       has_any_column_privilege(current_user, c.oid, 'UPDATE') AS can_update,
                       has_table_privilege(current_user, c.oid, 'DELETE') AS can_delete,
                       has_table_privilege(current_user, c.oid, 'TRUNCATE') AS can_truncate,
                       has_table_privilege(current_user, c.oid, 'TRIGGER') AS can_trigger
                FROM pg_class c
                JOIN pg_roles r ON r.rolname = current_user
                WHERE c.oid = to_regclass(?)
                SQL, [$table], false);

            if ($result === null) {
                $this->error("{$table}: audit relation not found.");
                $passed = false;

                continue;
            }

            $granted = static fn (mixed $value): bool => in_array($value, [true, 1, '1', 't', 'true'], true);
            $violations = [];
            foreach (['owner_or_member', 'is_superuser', 'can_create_roles', 'can_update', 'can_delete', 'can_truncate', 'can_trigger'] as $privilege) {
                if ($granted($result->{$privilege})) {
                    $violations[] = $privilege;
                }
            }
            foreach (['can_select', 'can_insert'] as $privilege) {
                if (! $granted($result->{$privilege})) {
                    $violations[] = 'missing_'.$privilege;
                }
            }

            if ($violations !== []) {
                $passed = false;
                $this->error("{$table} ({$result->runtime_role}): ".implode(', ', $violations));
            } else {
                $this->info("{$table} ({$result->runtime_role}): append/read privilege checks passed.");
            }
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
