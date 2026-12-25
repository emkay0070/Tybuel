<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add genuine cancellation timestamps to bookings and service sessions.
     *
     * PSI-02 Issue 3: Record when a booking and each of its service sessions
     * were genuinely cancelled, through existing cancellation paths only.
     * Never backfill invented timestamps; never substitute updated_at.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('updated_at');
            $table->uuid('cancelled_by_actor_id')->nullable()->after('cancelled_at');
            $table->string('cancelled_by_actor_type')->nullable()->after('cancelled_by_actor_id');
            $table->index('cancelled_at');
        });

        Schema::table('booking_service', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('actual_end_at');
            $table->index('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['cancelled_at']);
            $table->dropColumn(['cancelled_by_actor_type', 'cancelled_by_actor_id', 'cancelled_at']);
        });

        Schema::table('booking_service', function (Blueprint $table) {
            $table->dropIndex(['cancelled_at']);
            $table->dropColumn(['cancelled_at']);
        });
    }
};
