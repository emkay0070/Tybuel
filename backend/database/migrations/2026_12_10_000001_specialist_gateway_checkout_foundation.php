<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FW-2 — Specialist Flutterwave gateway checkout foundation (ADDITIVE ONLY).
 *
 * Adds the gateway-attempt columns to `specialist_invoice_payments` so a
 * Flutterwave charge attempt can be persisted with the same authoritative
 * associations the Organization domain already stores (gateway name, gateway
 * transaction reference, channel, raw gateway response, processing timestamp).
 *
 * No existing column, constraint, index, or RLS policy is modified.
 */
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

        Schema::connection($this->connection)->table('specialist_invoice_payments', function (Blueprint $table) {
            if (!Schema::connection($this->connection)->hasColumn('specialist_invoice_payments', 'payment_gateway')) {
                $table->string('payment_gateway', 32)->nullable()->after('platform_payment_method_id');
            }
            if (!Schema::connection($this->connection)->hasColumn('specialist_invoice_payments', 'transaction_id')) {
                $table->string('transaction_id', 100)->nullable()->after('external_reference');
            }
            if (!Schema::connection($this->connection)->hasColumn('specialist_invoice_payments', 'payment_method')) {
                $table->string('payment_method', 50)->nullable()->after('transaction_id');
            }
            if (!Schema::connection($this->connection)->hasColumn('specialist_invoice_payments', 'gateway_response')) {
                $table->json('gateway_response')->nullable()->after('metadata');
            }
            if (!Schema::connection($this->connection)->hasColumn('specialist_invoice_payments', 'processed_at')) {
                $table->timestamp('processed_at')->nullable()->after('verified_at');
            }
        });

        // Lookup paths for gateway verification & webhook ownership resolution.
        $conn->statement("
            CREATE INDEX IF NOT EXISTS specialist_invoice_payments_transaction_id_idx
            ON specialist_invoice_payments (transaction_id)
            WHERE transaction_id IS NOT NULL
        ");
        $conn->statement("
            CREATE INDEX IF NOT EXISTS specialist_invoice_payments_external_reference_idx
            ON specialist_invoice_payments (external_reference)
            WHERE external_reference IS NOT NULL
        ");
    }

    public function down(): void
    {
        $conn = DB::connection($this->connection);

        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_transaction_id_idx');
        $conn->statement('DROP INDEX IF EXISTS specialist_invoice_payments_external_reference_idx');

        Schema::connection($this->connection)->table('specialist_invoice_payments', function (Blueprint $table) {
            $table->dropColumn([
                'payment_gateway',
                'transaction_id',
                'payment_method',
                'gateway_response',
                'processed_at',
            ]);
        });
    }
};
