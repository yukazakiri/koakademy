<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('students')) {
            return;
        }

        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable('students');

        $connection->transaction(function () use ($connection, $table): void {
            // Exclude concurrent inserts while the maximum ID and default are set.
            $connection->statement("SET LOCAL lock_timeout = '5s'");
            $connection->statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");

            $column = $connection->selectOne(<<<'SQL'
                SELECT
                    a.attidentity,
                    format_type(a.atttypid, a.atttypmod) AS data_type,
                    pg_get_expr(d.adbin, d.adrelid) AS default_expression
                FROM pg_attribute AS a
                LEFT JOIN pg_attrdef AS d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                WHERE a.attrelid = to_regclass(?) AND a.attname = 'id'
                    AND a.attnum > 0 AND NOT a.attisdropped
                SQL, [$table]);

            if ($column === null || $column->data_type !== 'bigint') {
                throw new RuntimeException('The students.id column must be a bigint before its sequence can be repaired.');
            }

            // Never replace an identity column or a pre-existing custom default.
            if ($column->attidentity !== '' || $column->default_expression !== null) {
                return;
            }

            $sequence = $connection->selectOne("SELECT pg_get_serial_sequence(?, 'id') AS name", [$table])->name;

            if ($sequence === null) {
                // Do not attach an unrelated sequence that happens to share a name.
                $metadata = $connection->selectOne(<<<'SQL'
                    SELECT n.nspname AS schema_name,
                        to_regclass(format('%I.%I', n.nspname, 'students_id_seq')) AS conventional_sequence
                    FROM pg_class AS c
                    JOIN pg_namespace AS n ON n.oid = c.relnamespace
                    WHERE c.oid = to_regclass(?)
                    SQL, [$table]);

                if ($metadata->conventional_sequence !== null) {
                    throw new RuntimeException('An unrelated students_id_seq already exists; resolve its ownership before repairing students.id.');
                }

                $sequence = $connection->getQueryGrammar()->wrapTable($metadata->schema_name.'.students_id_seq');

                $connection->statement("CREATE SEQUENCE {$sequence} AS bigint");
                $connection->statement("ALTER SEQUENCE {$sequence} OWNED BY {$table}.id");
            } else {
                // A sequence may already be owned by this column even though
                // the default was removed. Preserve its existing progress.
                $state = $connection->selectOne("SELECT last_value, is_called FROM {$sequence}");
            }

            $bounds = $connection->selectOne("SELECT COALESCE(MAX(id), 0) AS max_id FROM {$table}");
            $maximum = max(0, (int) $bounds->max_id);

            if (isset($state) && ($state->is_called || (int) $state->last_value > 1)) {
                $maximum = max($maximum, (int) $state->last_value);
            }

            if ($maximum === PHP_INT_MAX) {
                throw new RuntimeException('The students.id sequence cannot advance beyond the bigint maximum.');
            }

            $connection->selectOne('SELECT setval(?::regclass, ?, false)', [$sequence, $maximum + 1]);
            $connection->statement("ALTER TABLE {$table} ALTER COLUMN id SET DEFAULT nextval(".$connection->getPdo()->quote($sequence).'::regclass)');
        });
    }

    public function down(): void
    {
        // Dropping the repaired default would break future student creation.
    }
};
