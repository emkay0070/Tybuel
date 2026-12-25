<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The unified invitation already separates position/profession (identity)
 * from workspace access authority (`role`), but the profession selection was
 * dropped before persistence — accept() could therefore never know the
 * invitee was a service professional.
 *
 * Additive, nullable: every existing invitation keeps its current behaviour
 * (no profession = ordinary workforce relationship, no Specialist created).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->uuid('profession_id')->nullable()->after('role');
            $table->foreign('profession_id')->references('id')->on('professions')->nullOnDelete();
            $table->index('profession_id');
        });
    }

    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('profession_id');
        });
    }
};
