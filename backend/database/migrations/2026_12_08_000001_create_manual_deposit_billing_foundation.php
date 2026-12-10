<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MD-1: Payment Configuration & Billing Foundation
 *
 * 1. Extends `platform_payment_methods` with structured manual-deposit fields
 *    (method_category, recipient_name, destination, instructions, currency).
 * 2. Extends Organization `payments` with manual-deposit submission & verification
 *    audit columns + external reference uniqueness.
 * 3. Creates dedicated `specialist_invoices` and `specialist_invoice_payments`
 *    tables with FORCE ROW LEVEL SECURITY keyed on `app.current_specialist_id`.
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

        // 1. Platform payment method manual-deposit fields
        Schema::connection($this->connection)->table('platform_payment_methods', function (Blueprint $table) use ($conn) {
            if (!Schema::connection($this->connection)->hasColumn('platform_payment_methods', 'method_category')) {
                $table->string('method_category', 32)->nullable()->after('type');
            }
            if (!Schema::connection($this->connection)->hasColumn('platform_payment_methods', 'currency')) {
                $table->string('currency', 3)->default('UGX')->after('verification_mode');
            }
            if (!Schema::connection($this->connection)->hasColumn('platform_payment_methods', 'recipient_name')) {
                $table->string('recipient_name')->nullable()->after('currency');
            }
            if (!Schema::connection($this->connection)->hasColumn('platform_payment_methods', 'destination')) {
                $table->string('destination')->nullable()->after('recipient_name');
            }
            if (!Schema::connection($this->connection)->hasColumn('platform_payment_methods', 'instructions')) {
                $table->text('instructions')->nullable()->after('destination');
            }
        });

        // 2. Organization invoice payments manual-deposit submission & verification fields
        Schema::connection($this->connection)->table('invoice_payments', function (Blueprint $table) {
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'platform_payment_method_id')) {
                $table->uuid('platform_payment_method_id')->nullable()->after('invoice_id');
                $table->foreign('platform_payment_method_id')
                    ->references('id')
                    ->on('platform_payment_methods')
                    ->onDelete('set null');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'payer_name')) {
                $table->string('payer_name')->nullable()->after('payment_method');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'payer_contact')) {
                $table->string('payer_contact', 50)->nullable()->after('payer_name');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'external_reference')) {
                $table->string('external_reference')->nullable()->after('transaction_id');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'proof_reference')) {
                $table->string('proof_reference')->nullable()->after('external_reference');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'customer_notes')) {
                $table->text('customer_notes')->nullable()->after('proof_reference');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('customer_notes');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'verified_amount')) {
                $table->decimal('verified_amount', 10, 2)->nullable()->after('submitted_at');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('verified_amount');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'verified_by')) {
                $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->onDelete('set null');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'verification_notes')) {
                $table->text('verification_notes')->nullable()->after('verified_by');
            }
            if (!Schema::connection($this->connection)->hasColumn('invoice_payments', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('verification_notes');
            }
        });

        $conn->statement("
            CREATE UNIQUE INDEX IF NOT EXISTS invoice_payments_method_external_ref_unique
            ON invoice_payments (platform_payment_method_id, external_reference)
            WHERE external_reference IS NOT NULL
              AND platform_payment_method_id IS NOT NULL
              AND status IN ('pending_verification', 'completed')
        ");

        // 3. Dedicated Specialist Invoices
        Schema::connection($this->connection)->create('specialist_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('specialist_id');
            $table->uuid('specialist_subscription_id')->nullable();
            $table->uuid('plan_id');
            $table->string('invoice_number')->unique();
            $table->string('billing_purpose', 40); // initial_paid, trial_conversion, upgrade, renewal, cycle_change, reactivation
            $table->string('billing_cycle', 16);   // monthly, yearly
            $table->string('status', 32)->default('awaiting_payment'); // awaiting_payment, pending_verification, paid, rejected, cancelled, expired
            $table->string('currency', 3)->default('UGX');
            $table->decimal('subtotal', 10, 2);
            $table->decimal('tax', 10, 2)->default(0);
            $table->decimal('discount', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('specialist_id')->references('id')->on('specialists')->onDelete('cascade');
            $table->foreign('specialist_subscription_id')
                ->references('id')
                ->on('specialist_subscriptions')
                ->onDelete('set null');
            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('restrict');

            $table->index(['specialist_id', 'status']);
            $table->index('plan_id');
            $table->index('expires_at');
        });

        // 4. Dedicated Specialist Invoice Payments (submission attempts & verification history)
        Schema::connection($this->connection)->create('specialist_invoice_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('specialist_invoice_id');
            $table->uuid('specialist_id');
            $table->uuid('platform_payment_method_id')->nullable();
            $table->string('status', 32)->default('pending_verification'); // awaiting_payment, pending_verification, verified, rejected, cancelled, expired
            $table->decimal('expected_amount', 10, 2);
            $table->string('currency', 3)->default('UGX');
            $table->string('payer_name')->nullable();
            $table->string('payer_contact', 50)->nullable();
            $table->string('external_reference')->nullable();
            $table->string('proof_reference')->nullable();
            $table->text('customer_notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('verified_amount', 10, 2)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->onDelete('set null');
            $table->text('verification_notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('specialist_invoice_id')
                ->references('id')
                ->on('specialist_invoices')
                ->onDelete('cascade');
            $table->foreign('specialist_id')
                ->references('id')
                ->on('specialists')
                ->onDelete('cascade');
            $table->foreign('platform_payment_method_id')
                ->references('id')
                ->on('platform_payment_methods')
                ->onDelete('set null');

            $table->index(['specialist_invoice_id', 'status']);
            $table->index(['specialist_id', 'status']);
        });

        $conn->statement("
            CREATE UNIQUE INDEX specialist_invoice_payments_method_external_ref_unique
            ON specialist_invoice_payments (platform_payment_method_id, external_reference)
            WHERE external_reference IS NOT NULL
              AND platform_payment_method_id IS NOT NULL
              AND status IN ('pending_verification', 'verified')
        ");

        // Enforce at most one verified settlement per Specialist invoice
        $conn->statement("
            CREATE UNIQUE INDEX specialist_invoice_payments_one_verified_per_invoice
            ON specialist_invoice_payments (specialist_invoice_id)
            WHERE status = 'verified'
        ");

        // 5. Specialist-self RLS on specialist_invoices and specialist_invoice_payments
        $selfId = "NULLIF(current_setting('app.current_specialist_id', true), '')::uuid";
        foreach (['specialist_invoices', 'specialist_invoice_payments'] as $table) {
            $conn->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            $conn->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            $conn->statement("
                CREATE POLICY {$table}_specialist_self_isolation
                ON {$table}
                FOR ALL
                TO PUBLIC
                USING (specialist_id = {$selfId})
                WITH CHECK (specialist_id = {$selfId})
            ");
        }
    }

    public function down(): void
    {
        $conn = DB::connection($this->connection);
        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_one_verified_per_invoice');
        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_method_external_ref_unique');
        $conn->statement('DROP INDEX IF EXISTS invoice_payments_method_external_ref_unique');
        Schema::connection($this->connection)->dropIfExists('specialist_invoice_payments');
        Schema::connection($this->connection)->dropIfExists('specialist_invoices');

        Schema::connection($this->connection)->table('invoice_payments', function (Blueprint $table) {
            if (Schema::connection($this->connection)->hasColumn('invoice_payments', 'verified_by')) {
                $table->dropConstrainedForeignId('verified_by');
            }
            if (Schema::connection($this->connection)->hasColumn('invoice_payments', 'platform_payment_method_id')) {
                $table->dropForeign(['platform_payment_method_id']);
            }
            $cols = array_values(array_filter([
                'platform_payment_method_id',
                'payer_name',
                'payer_contact',
                'external_reference',
                'proof_reference',
                'customer_notes',
                'submitted_at',
                'verified_amount',
                'verified_at',
                'verification_notes',
                'rejection_reason',
            ], fn (string $col) => Schema::connection($this->connection)->hasColumn('invoice_payments', $col)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::connection($this->connection)->table('platform_payment_methods', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'method_category',
                'currency',
                'recipient_name',
                'destination',
                'instructions',
            ], fn (string $col) => Schema::connection($this->connection)->hasColumn('platform_payment_methods', $col)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
