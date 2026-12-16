<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $database = getenv('FINANCIAL_MIGRATION_PG_DATABASE');

    if (! is_string($database) || ! str_starts_with($database, 'test_')) {
        $this->markTestSkipped('Set FINANCIAL_MIGRATION_PG_* to a dedicated empty PostgreSQL database named test_*.');
    }

    config(['database.connections.transaction_type_pg_test' => [
        'driver' => 'pgsql',
        'host' => getenv('FINANCIAL_MIGRATION_PG_HOST') ?: '127.0.0.1',
        'port' => getenv('FINANCIAL_MIGRATION_PG_PORT') ?: '5432',
        'database' => $database,
        'username' => getenv('FINANCIAL_MIGRATION_PG_USERNAME') ?: 'postgres',
        'password' => getenv('FINANCIAL_MIGRATION_PG_PASSWORD') ?: '',
        'charset' => 'utf8',
        'prefix' => '',
        'schema' => 'public',
        'sslmode' => 'prefer',
    ]]);

    $this->transactionTypeOriginalConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('transaction_type_pg_test');

    if (Schema::getTableListing() !== [] || DB::select("SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relkind = 'S'") !== []) {
        DB::setDefaultConnection($this->transactionTypeOriginalConnection);
        throw new RuntimeException('The PostgreSQL migration test database must be empty; no existing objects were changed.');
    }

    $this->transactionTypeTestConnection = DB::connection('transaction_type_pg_test');
    $this->transactionTypeTestConnection->beginTransaction();
});

afterEach(function (): void {
    if (isset($this->transactionTypeTestConnection)) {
        $this->transactionTypeTestConnection->rollBack();
        DB::setDefaultConnection($this->transactionTypeOriginalConnection);
        DB::disconnect('transaction_type_pg_test');
    }
});

function restoreTransactionTypeMigration(): object
{
    return require database_path('migrations/2026_12_07_000001_restore_transaction_type_to_transactions.php');
}

it('restores the missing transaction column for a legacy PostgreSQL table', function (): void {
    DB::statement('CREATE TABLE transactions (id bigserial PRIMARY KEY, description text NOT NULL, status text NOT NULL)');
    DB::table('transactions')->insert(['description' => 'Existing payment', 'status' => 'Paid']);

    expect(fn () => DB::transaction(fn () => DB::table('transactions')->insert([
        'description' => 'Synthetic assessment', 'status' => 'Paid', 'transaction_type' => 'enrollment',
    ])))->toThrow(QueryException::class);

    $migration = restoreTransactionTypeMigration();
    $migration->up();
    $migration->up();

    $column = DB::selectOne("SELECT data_type, character_maximum_length, is_nullable, column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'transactions' AND column_name = 'transaction_type'");
    expect($column->data_type)->toBe('character varying')
        ->and((int) $column->character_maximum_length)->toBe(255)
        ->and($column->is_nullable)->toBe('YES')
        ->and($column->column_default)->toBeNull()
        ->and(DB::table('transactions')->where('description', 'Existing payment')->value('status'))->toBe('Paid');

    $id = DB::table('transactions')->insertGetId([
        'description' => 'Synthetic assessment', 'status' => 'Paid', 'transaction_type' => 'enrollment',
    ]);
    expect(DB::table('transactions')->where('id', $id)->value('transaction_type'))->toBe('enrollment');
});

it('keeps an existing PostgreSQL transaction type and data when rolled back', function (): void {
    DB::statement('CREATE TABLE transactions (id bigserial PRIMARY KEY, transaction_type text)');
    DB::table('transactions')->insert(['transaction_type' => 'existing']);

    $migration = restoreTransactionTypeMigration();
    $migration->up();
    $migration->down();

    expect(DB::table('transactions')->value('transaction_type'))->toBe('existing')
        ->and(DB::selectOne("SELECT data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'transactions' AND column_name = 'transaction_type'")->data_type)->toBe('text');
});

it('leaves the database untouched when the transactions table does not exist', function (): void {
    $migration = restoreTransactionTypeMigration();
    $migration->up();
    $migration->down();

    expect(Schema::hasTable('transactions'))->toBeFalse();
});
