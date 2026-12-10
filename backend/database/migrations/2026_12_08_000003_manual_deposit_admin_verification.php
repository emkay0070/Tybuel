<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MD-3: Platform Payment Administration Schema Support
 *
 * 1. Preserves historical collection destination snapshots on both Organization
 *    `invoice_payments` and Specialist `specialist_invoice_payments` so editing
 *    or disabling a `PlatformPaymentMethod` never rewrites historical payment
 *    records.
 * 2. Adds stale-purchase resolution state columns on payments/invoices.
 * 3. Creates `platform_payment_audit_logs` for immutable administrative and
 *    financial verification audit history.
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
        $conn = DB::connection($this->connection);

        foreach (['invoice_payments', 'specialist_invoice_payments'] as $tableName) {
            Schema::connection($this->connection)->table($tableName, function (Blueprint $table) use ($tableName) {
                $schema = Schema::connection($this->connection);
                if (!$schema->hasColumn($tableName, 'payment_method_name_snapshot')) {
                    $table->string('payment_method_name_snapshot', 120)->nullable();
                }
                if (!$schema->hasColumn($tableName, 'method_category_snapshot')) {
                    $table->string('method_category_snapshot', 32)->nullable();
                }
                if (!$schema->hasColumn($tableName, 'recipient_name_snapshot')) {
                    $table->string('recipient_name_snapshot')->nullable();
                }
                if (!$schema->hasColumn($tableName, 'destination_snapshot')) {
                    $table->string('destination_snapshot')->nullable();
                }
                if (!$schema->hasColumn($tableName, 'resolution_status')) {
                    $table->string('resolution_status', 40)->nullable();
                }
                if (!$schema->hasColumn($tableName, 'resolution_reason')) {
                    $table->text('resolution_reason')->nullable();
                }
            });
        }

        if (!Schema::connection($this->connection)->hasTable('platform_payment_audit_logs')) {
            Schema::connection($this->connection)->create('platform_payment_audit_logs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->onDelete('set null');
                $table->string('action', 64);
                $table->string('billing_domain', 24)->nullable();
                $table->string('subject_type', 64);
                $table->uuid('subject_id');
                $table->uuid('invoice_id')->nullable();
                $table->uuid('payment_id')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['action', 'created_at']);
                $table->index(['billing_domain', 'invoice_id']);
                $table->index(['subject_type', 'subject_id']);
            });
        }

        // Runtime app role can append audit entries when triggered by admin/payment endpoints;
        // never exposed directly to customers.
        $conn->statement("
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'tybuel_app') THEN
                    EXECUTE 'GRANT SELECT, INSERT ON TABLE platform_payment_audit_logs TO tybuel_app';
                END IF;
            END $$;
        ");
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('platform_payment_audit_logs');

        foreach (['specialist_invoice_payments', 'invoice_payments'] as $tableName) {
            Schema::connection($this->connection)->table($tableName, function (Blueprint $table) use ($tableName) {
                $schema = Schema::connection($this->connection);
                $cols = array_values(array_filter([
                    'payment_method_name_snapshot',
                    'method_category_snapshot',
                    'recipient_name_snapshot',
                    'destination_snapshot',
                    'resolution_status',
                    'resolution_reason',
                ], fn (string $col) => $schema->hasColumn($tableName, $col)));

                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
