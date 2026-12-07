<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();

        $repair = function () use ($connection): void {
            if (! Schema::hasTable('transactions')) {
                return;
            }

            if ($connection->getDriverName() === 'pgsql') {
                // Avoid blocking cashier traffic indefinitely and serialize concurrent repairs.
                $connection->statement("SET LOCAL lock_timeout = '5s'");
                $table = $connection->getQueryGrammar()->wrapTable('transactions');
                $connection->statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
            }

            if (Schema::hasColumn('transactions', 'transaction_type')) {
                return;
            }

            Schema::table('transactions', function (Blueprint $table): void {
                $table->string('transaction_type')->nullable();
            });
        };

        // MySQL commits DDL implicitly, so only wrap PostgreSQL's lock and
        // schema change in a transaction.
        if ($connection->getDriverName() === 'pgsql') {
            $connection->transaction($repair);
        } else {
            $repair();
        }
    }

    public function down(): void
    {
        // Some installations already owned this column; never drop finance data on rollback.
    }
};
