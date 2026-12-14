<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PO-3: Ecosystem & Commercial Administrative Audit History
 *
 * Records every sensitive platform administrative mutation performed from the
 * Ecosystem & Commercial Management modules (Organization lifecycle status,
 * Specialist verification review, Specialist account lifecycle, commercial
 * package create/edit).
 *
 * Each entry captures the authenticated actor identity, the affected subject,
 * the previous values, the new values and the operator-supplied reason. The
 * table is append-only from the application's perspective and is never exposed
 * to customers, providers or specialists.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        if (!Schema::connection($this->connection)->hasTable('platform_ecosystem_audit_logs')) {
            Schema::connection($this->connection)->create('platform_ecosystem_audit_logs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->onDelete('set null');
                $table->string('actor_email', 255)->nullable();
                $table->string('action', 64);
                $table->string('subject_domain', 32);
                $table->string('subject_type', 64);
                $table->uuid('subject_id');
                $table->string('subject_label', 255)->nullable();
                $table->json('previous_values')->nullable();
                $table->json('new_values')->nullable();
                $table->text('reason')->nullable();
                $table->timestamps();

                $table->index(['subject_domain', 'subject_id']);
                $table->index(['action', 'created_at']);
            });
        }

        $conn = DB::connection($this->connection);

        // The runtime application role may append audit entries triggered by
        // platform administrative endpoints; the table is never read by tenant
        // scoped requests.
        $conn->statement("
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'tybuel_app') THEN
                    EXECUTE 'GRANT SELECT, INSERT ON TABLE platform_ecosystem_audit_logs TO tybuel_app';
                END IF;
            END $$;
        ");
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('platform_ecosystem_audit_logs');
    }
};
