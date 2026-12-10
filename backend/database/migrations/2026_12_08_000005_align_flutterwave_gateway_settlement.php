<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DDL runs as pgsql_tybuel_admin outside tests.
     */
    protected $connection = 'pgsql_tybuel_admin';

    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        $conn = DB::connection($this->connection);

        Schema::connection($this->connection)->table('platform_payment_references', function (Blueprint $table) {
            $table->uuid('platform_payment_method_id')->nullable()->change();
        });

        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS platform_payment_references_settled_gateway_unique
            ON platform_payment_references (COALESCE(method_category, ''), normalized_reference)
            WHERE platform_payment_method_id IS NULL
              AND claim_state = 'settled'
        ");
    }

    public function down(): void
    {
        $conn = DB::connection($this->connection);
        $conn->statement('DROP INDEX IF EXISTS platform_payment_references_settled_gateway_unique');
    }
};
