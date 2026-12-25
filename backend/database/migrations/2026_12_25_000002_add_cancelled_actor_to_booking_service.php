<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add actor attribution to cancelled service sessions (additive).
     */
    public function up(): void
    {
        Schema::table('booking_service', function (Blueprint $table) {
            $table->string('cancelled_by_actor_type')->nullable()->after('cancelled_at');
            $table->uuid('cancelled_by_actor_id')->nullable()->after('cancelled_by_actor_type');
        });
    }

    public function down(): void
    {
        Schema::table('booking_service', function (Blueprint $table) {
            $table->dropColumn(['cancelled_by_actor_type', 'cancelled_by_actor_id']);
        });
    }
};
