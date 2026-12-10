<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DDL executes through pgsql_tybuel_admin outside tests so tybuel_app stays least-privilege.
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
        Schema::connection($this->connection)->table('notification_jobs', function (Blueprint $table) {
            if (!Schema::connection($this->connection)->hasColumn('notification_jobs', 'idempotency_key')) {
                $table->string('idempotency_key', 191)->nullable()->after('related_id');
            }
        });

        DB::connection($this->connection)->statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS notification_jobs_idempotency_key_unique ON notification_jobs (idempotency_key) WHERE idempotency_key IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement(
            'DROP INDEX IF EXISTS notification_jobs_idempotency_key_unique'
        );

        Schema::connection($this->connection)->table('notification_jobs', function (Blueprint $table) {
            if (Schema::connection($this->connection)->hasColumn('notification_jobs', 'idempotency_key')) {
                $table->dropColumn('idempotency_key');
            }
        });
    }
};
