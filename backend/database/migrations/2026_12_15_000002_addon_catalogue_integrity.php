<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 — Add-on catalogue integrity for the first client pilot.
 *
 * The pilot sells only add-ons the platform actually fulfils end to end:
 * EXTRA_STAFF_SEAT and EXTRA_BRANCH (org-wide capacity, verified payment,
 * Platform Owner management).
 *
 *  - Deactivate unfulfilled catalogue entries so they are never exposed for
 *    sale (SMS never sends — log-only driver; no marketing campaign module;
 *    AI request credits are never consumed; the marketplace boost has no
 *    fulfilment or renewal engine).
 *  - Correct EXTRA_STAFF_SEAT / EXTRA_BRANCH to a one-time billing model:
 *    purchased seat/branch capacity is perpetual and there is no recurring
 *    charge engine for add-ons, so advertising "recurring" would be false.
 *
 * Deliberately does NOT touch: prices (add-on prices remain pending owner
 * approval), units, plan catalogue, subscriptions, invoices, payments,
 * provider capacity rows or any tenant data.
 *
 * Additive and idempotent — safe to re-run.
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
        $now = now();

        // 1. Unfulfilled products must never be offered.
        $conn->table('platform_products')
            ->whereIn('code', [
                'SMS_500',
                'SMS_1000',
                'AI_500',
                'AI_1000',
                'MARKETING_PACK_5',
                'MARKETPLACE_BOOST_MONTHLY',
            ])
            ->update([
                'is_active'   => false,
                'updated_at'  => $now,
            ]);

        // 2. Seat/branch add-ons are one-time purchases of perpetual capacity.
        $conn->table('platform_products')
            ->whereIn('code', ['EXTRA_STAFF_SEAT', 'EXTRA_BRANCH'])
            ->update([
                'billing_model' => 'one_time',
                'updated_at'    => $now,
            ]);
    }

    public function down(): void
    {
        // Additive catalogue corrections; preserve pilot data on rollback.
    }
};
