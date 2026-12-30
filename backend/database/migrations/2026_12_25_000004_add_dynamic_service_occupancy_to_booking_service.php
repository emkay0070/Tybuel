<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FLOW-01 — Dynamic Service Occupancy (additive).
     *
     * `expected_finish_at` stores ONLY an explicitly revised expected finish.
     * It stays NULL for every session that has never been revised, so the
     * derived estimate (actual start + originally booked service duration)
     * remains the authoritative expectation and no historical estimate
     * revision is fabricated for existing records.
     *
     * The original reservation (start_time / end_time) and the actual
     * occupancy (started_at / actual_end_at) are untouched by this migration.
     */
    public function up(): void
    {
        Schema::table('booking_service', function (Blueprint $table) {
            $table->timestamp('expected_finish_at')->nullable()->after('session_status');
            $table->timestamp('expected_finish_revised_at')->nullable()->after('expected_finish_at');
        });
    }

    public function down(): void
    {
        Schema::table('booking_service', function (Blueprint $table) {
            $table->dropColumn(['expected_finish_at', 'expected_finish_revised_at']);
        });
    }
};
