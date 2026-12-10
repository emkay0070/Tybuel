<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MD-2: Targeted MD-1 Integrity Hardening & Checkout Support
 *
 * A. Creates shared cross-billing `platform_payment_references` so verified
 *    deposits cannot settle invoices across Organization and Specialist billing,
 *    while unverified submissions cannot permanently reserve or block another
 *    customer's legitimate transaction reference.
 * B. Enforces database-level Specialist invoice/payment ownership consistency via
 *    composite unique (id, specialist_id) + composite FK.
 * C. Enforces atomic single-open-invoice constraint on `specialist_invoices` even
 *    when no subscription or invoice row exists yet.
 * D. Adds `expires_at` and `billing_purpose` on Organization `invoices` for
 *    consistent checkout expiry & retry lifecycles.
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

        // A. Shared cross-billing transaction reference registry
        if (!Schema::connection($this->connection)->hasTable('platform_payment_references')) {
            Schema::connection($this->connection)->create('platform_payment_references', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('platform_payment_method_id');
                $table->string('method_category', 32)->nullable();
                $table->string('destination_snapshot')->nullable();
                $table->string('normalized_reference');
                $table->string('billing_domain', 20); // organization | specialist
                $table->uuid('invoice_id');
                $table->uuid('payment_id');
                $table->string('claim_state', 24)->default('pending_verification'); // pending_verification | settled | released
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();

                $table->foreign('platform_payment_method_id')
                    ->references('id')
                    ->on('platform_payment_methods')
                    ->onDelete('cascade');

                $table->index(['billing_domain', 'invoice_id']);
                $table->index(['normalized_reference', 'claim_state']);
            });
        }

        // Cross-billing atomic uniqueness on SETTLED deposits (by channel method & destination account)
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS platform_payment_references_settled_method_unique
            ON platform_payment_references (platform_payment_method_id, normalized_reference)
            WHERE claim_state = 'settled'
        ");
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS platform_payment_references_settled_dest_unique
            ON platform_payment_references (COALESCE(method_category, ''), destination_snapshot, normalized_reference)
            WHERE destination_snapshot IS NOT NULL
              AND destination_snapshot <> ''
              AND claim_state = 'settled'
        ");
        // Prevent duplicate pending submissions for the exact same invoice & reference
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS platform_payment_references_invoice_pending_unique
            ON platform_payment_references (billing_domain, invoice_id, platform_payment_method_id, normalized_reference)
            WHERE claim_state = 'pending_verification'
        ");

        // Grant non-superuser runtime role access to shared settlement registry (safe when role absent)
        $conn->statement("
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'tybuel_app') THEN
                    EXECUTE 'GRANT SELECT, INSERT, UPDATE ON TABLE platform_payment_references TO tybuel_app';
                END IF;
            END $$;
        ");

        // Refine per-table partial unique indexes: global uniqueness applies to VERIFIED/COMPLETED settlements;
        // per-invoice uniqueness prevents duplicate pending submissions without locking out another customer.
        $conn->statement('DROP INDEX IF EXISTS invoice_payments_method_external_ref_unique');
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS invoice_payments_method_external_ref_verified_unique
            ON invoice_payments (platform_payment_method_id, external_reference)
            WHERE external_reference IS NOT NULL
              AND platform_payment_method_id IS NOT NULL
              AND status = 'completed'
        ");
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS invoice_payments_invoice_pending_ref_unique
            ON invoice_payments (invoice_id, platform_payment_method_id, external_reference)
            WHERE external_reference IS NOT NULL
              AND platform_payment_method_id IS NOT NULL
              AND status = 'pending_verification'
        ");

        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_method_external_ref_unique');
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS specialist_invoice_payments_method_external_ref_verified_unique
            ON specialist_invoice_payments (platform_payment_method_id, external_reference)
            WHERE external_reference IS NOT NULL
              AND platform_payment_method_id IS NOT NULL
              AND status = 'verified'
        ");
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS specialist_invoice_payments_invoice_pending_ref_unique
            ON specialist_invoice_payments (specialist_invoice_id, platform_payment_method_id, external_reference)
            WHERE external_reference IS NOT NULL
              AND platform_payment_method_id IS NOT NULL
              AND status = 'pending_verification'
        ");

        // B. Enforce Specialist invoice/payment ownership consistency at DB level
        $conn->statement("
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_constraint WHERE conname = 'specialist_invoices_id_specialist_unique'
                ) THEN
                    ALTER TABLE specialist_invoices
                        ADD CONSTRAINT specialist_invoices_id_specialist_unique UNIQUE (id, specialist_id);
                END IF;
            END $$;
        ");
        $conn->statement("
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_constraint WHERE conname = 'specialist_invoice_payments_invoice_owner_fk'
                ) THEN
                    ALTER TABLE specialist_invoice_payments
                        ADD CONSTRAINT specialist_invoice_payments_invoice_owner_fk
                        FOREIGN KEY (specialist_invoice_id, specialist_id)
                        REFERENCES specialist_invoices (id, specialist_id)
                        ON DELETE CASCADE;
                END IF;
            END $$;
        ");

        // C. Atomic single-open-invoice partial unique index for Specialists
        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS specialist_invoices_one_open_per_specialist_unique
            ON specialist_invoices (specialist_id)
            WHERE status IN ('awaiting_payment', 'pending_verification')
        ");

        // D. Organization invoices expiry & billing purpose columns
        Schema::connection($this->connection)->table('invoices', function (Blueprint $table) {
            if (!Schema::connection($this->connection)->hasColumn('invoices', 'billing_purpose')) {
                $table->string('billing_purpose', 40)->nullable()->after('status');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoices', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('due_date');
            }
        });
    }

    public function down(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement('DROP INDEX IF EXISTS specialist_invoices_one_open_per_specialist_unique');
        $conn->statement('ALTER TABLE specialist_invoice_payments DROP CONSTRAINT IF EXISTS specialist_invoice_payments_invoice_owner_fk');
        $conn->statement('ALTER TABLE specialist_invoices DROP CONSTRAINT IF EXISTS specialist_invoices_id_specialist_unique');

        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_invoice_pending_ref_unique');
        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_method_external_ref_verified_unique');
        $conn->statement('DROP INDEX IF EXISTS invoice_payments_invoice_pending_ref_unique');
        $conn->statement('DROP INDEX IF EXISTS invoice_payments_method_external_ref_verified_unique');

        $conn->statement('DROP INDEX IF EXISTS platform_payment_references_invoice_pending_unique');
        $conn->statement('DROP INDEX IF EXISTS platform_payment_references_settled_dest_unique');
        $conn->statement('DROP INDEX IF EXISTS platform_payment_references_settled_method_unique');
        Schema::connection($this->connection)->dropIfExists('platform_payment_references');

        Schema::connection($this->connection)->table('invoices', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'billing_purpose',
                'expires_at',
            ], fn (string $col) => Schema::connection($this->connection)->hasColumn('invoices', $col)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
