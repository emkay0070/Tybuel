<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Payment methods created after the original capability migration received
     * the column defaults (all false). Backfill those rows so the booking flow
     * can resolve online and in-person payment methods again.
     */
    public function up(): void
    {
        DB::table('payment_methods')
            ->where('provider', 'cash')
            ->where('supports_online_payment', false)
            ->where('supports_in_person_payment', false)
            ->where('supports_partial_payment', false)
            ->update(['supports_in_person_payment' => true]);

        DB::table('payment_methods')
            ->where('provider', '!=', 'cash')
            ->where('supports_online_payment', false)
            ->where('supports_in_person_payment', false)
            ->where('supports_partial_payment', false)
            ->update([
                'supports_online_payment' => true,
                'supports_in_person_payment' => true,
                'supports_partial_payment' => true,
            ]);
    }

    public function down(): void
    {
        // Backfilled capabilities are intentionally not reverted.
    }
};
