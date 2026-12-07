<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('repairs a legacy transaction table without altering existing payments', function (): void {
    config(['database.connections.transaction_type_upgrade' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]]);
    $connection = DB::connection('transaction_type_upgrade');
    $schema = $connection->getSchemaBuilder();
    $originalConnection = DB::getDefaultConnection();
    $originalSchema = Schema::getFacadeRoot();
    DB::setDefaultConnection('transaction_type_upgrade');
    Schema::swap($schema);

    try {
        $schema->create('transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('description');
            $table->string('status');
        });
        $connection->table('transactions')->insert(['id' => 1, 'description' => 'Existing payment', 'status' => 'Paid']);
        $before = (array) $connection->table('transactions')->where('id', 1)->first();

        expect(fn () => $connection->table('transactions')->insert([
            'description' => 'Synthetic assessment', 'status' => 'Paid', 'transaction_type' => 'enrollment',
        ]))->toThrow(QueryException::class);

        $migration = require database_path('migrations/2026_12_07_000001_restore_transaction_type_to_transactions.php');
        $migration->up();
        $migration->up();

        expect($schema->hasColumn('transactions', 'transaction_type'))->toBeTrue()
            ->and((array) $connection->table('transactions')->where('id', 1)->first())->toBe([...$before, 'transaction_type' => null]);

        $id = $connection->table('transactions')->insertGetId([
            'description' => 'Synthetic assessment', 'status' => 'Paid', 'transaction_type' => 'enrollment',
        ]);
        expect($connection->table('transactions')->where('id', $id)->value('transaction_type'))->toBe('enrollment');

        $migration->down();
        expect($schema->hasColumn('transactions', 'transaction_type'))->toBeTrue()
            ->and($connection->table('transactions')->where('id', $id)->value('transaction_type'))->toBe('enrollment');
    } finally {
        Schema::swap($originalSchema);
        DB::setDefaultConnection($originalConnection);
        DB::purge('transaction_type_upgrade');
    }
});

it('preserves a transaction type column that already exists', function (): void {
    config(['database.connections.transaction_type_existing' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]]);
    $connection = DB::connection('transaction_type_existing');
    $schema = $connection->getSchemaBuilder();
    $originalConnection = DB::getDefaultConnection();
    $originalSchema = Schema::getFacadeRoot();
    DB::setDefaultConnection('transaction_type_existing');
    Schema::swap($schema);

    try {
        $schema->create('transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('transaction_type')->nullable();
        });
        $connection->table('transactions')->insert(['id' => 1, 'transaction_type' => 'existing']);

        $migration = require database_path('migrations/2026_12_07_000001_restore_transaction_type_to_transactions.php');
        $migration->up();
        $migration->down();

        expect($connection->table('transactions')->where('id', 1)->value('transaction_type'))->toBe('existing');
    } finally {
        Schema::swap($originalSchema);
        DB::setDefaultConnection($originalConnection);
        DB::purge('transaction_type_existing');
    }
});
