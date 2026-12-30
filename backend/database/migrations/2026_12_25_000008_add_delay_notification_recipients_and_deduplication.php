<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->uuid('specialist_id')->nullable()->after('staff_id');
            $table->string('dedupe_key', 191)->nullable()->unique();
            $table->index(['specialist_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['specialist_id', 'read_at']);
            $table->dropUnique(['dedupe_key']);
            $table->dropColumn(['specialist_id', 'dedupe_key']);
        });
    }
};
