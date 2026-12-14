<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PO-4: Administrative Delegation & Governance
 *
 * Four additive tables, all owned by the platform administration domain:
 *
 * 1. `platform_admin_assignments` — durable, database-managed delegated
 *    administrative assignments bound to an existing User identity. The
 *    founding Platform Owner is NOT stored here; it remains a server-side
 *    `PLATFORM_OWNERS` bootstrap and can never be created, edited or removed
 *    through these tables.
 * 2. `platform_admin_audit_logs` — append-only administrative audit history
 *    (role changes, permission changes, account access changes, settings and
 *    system operation authorisation).
 * 3. `platform_system_operation_runs` — execution history for the registered
 *    system operation registry, including the in-flight row used to prevent
 *    duplicate/concurrent execution.
 * 4. `platform_settings` — allowlisted platform-level application settings.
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
        $conn = $this->connection;

        if (! Schema::connection($conn)->hasTable('platform_admin_assignments')) {
            Schema::connection($conn)->create('platform_admin_assignments', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 32);
                // invited | active | suspended | revoked
                $table->string('status', 24)->default('invited');
                // Explicit permission overrides relative to the role baseline.
                $table->json('granted_permissions')->nullable();
                $table->json('revoked_permissions')->nullable();

                $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('invite_token_hash', 64)->nullable()->unique();
                $table->timestamp('invited_at')->nullable();
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('activated_at')->nullable();

                $table->foreignId('suspended_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('suspended_at')->nullable();
                $table->text('suspension_reason')->nullable();

                $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('revoked_at')->nullable();
                $table->text('revocation_reason')->nullable();

                $table->string('last_reason', 500)->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index('role');
            });
        }

        if (! Schema::connection($conn)->hasTable('platform_admin_audit_logs')) {
            Schema::connection($conn)->create('platform_admin_audit_logs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->onDelete('set null');
                $table->string('actor_email', 255)->nullable();
                $table->string('action', 64);
                // administrator | settings | system_operation
                $table->string('subject_domain', 32);
                $table->string('subject_type', 64);
                // Not a uuid: administrator subjects are `users` identities
                // (integer ids) while other domains may use uuid subjects.
                $table->string('subject_id', 64)->nullable();
                $table->string('subject_label', 255)->nullable();
                $table->json('previous_values')->nullable();
                $table->json('new_values')->nullable();
                $table->text('reason')->nullable();
                $table->timestamps();

                $table->index(['subject_domain', 'subject_id']);
                $table->index(['action', 'created_at']);
            });
        }

        if (! Schema::connection($conn)->hasTable('platform_system_operation_runs')) {
            Schema::connection($conn)->create('platform_system_operation_runs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('operation_key', 64);
                $table->string('operation_name', 255);
                $table->string('risk', 16);
                $table->string('environment', 32);
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_email', 255)->nullable();
                // queued | running | succeeded | failed | refused
                $table->string('status', 24)->default('queued');
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->integer('exit_code')->nullable();
                $table->text('output')->nullable();
                $table->text('error')->nullable();
                $table->text('reason')->nullable();
                $table->timestamps();

                $table->unique(['operation_key', 'id']);
                $table->index(['operation_key', 'status']);
                $table->index(['status', 'started_at']);
            });
        }

        if (! Schema::connection($conn)->hasTable('platform_settings')) {
            Schema::connection($conn)->create('platform_settings', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->json('value')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        // The runtime application role administers platform governance records;
        // none of these tables are readable from tenant-scoped requests.
        DB::connection($conn)->statement("
            DO \$\$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'tybuel_app') THEN
                    EXECUTE 'GRANT SELECT, INSERT, UPDATE ON TABLE platform_admin_assignments TO tybuel_app';
                    EXECUTE 'GRANT SELECT, INSERT ON TABLE platform_admin_audit_logs TO tybuel_app';
                    EXECUTE 'GRANT SELECT, INSERT, UPDATE ON TABLE platform_system_operation_runs TO tybuel_app';
                    EXECUTE 'GRANT SELECT, INSERT, UPDATE ON TABLE platform_settings TO tybuel_app';
                END IF;
            END \$\$;
        ");
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('platform_settings');
        Schema::connection($this->connection)->dropIfExists('platform_system_operation_runs');
        Schema::connection($this->connection)->dropIfExists('platform_admin_audit_logs');
        Schema::connection($this->connection)->dropIfExists('platform_admin_assignments');
    }
};
