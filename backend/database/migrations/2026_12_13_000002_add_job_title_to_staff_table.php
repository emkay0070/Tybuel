<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR-2 (D6): business-specific job title on the provider-local Staff record.
 *
 * Staff.role was deliberately removed (see
 * 2026_09_30_120000_remove_role_and_specializations_from_staff): authority
 * belongs to ProviderUser.role and professional identity belongs to the
 * Specialist/profession registry. The staff screens nevertheless collect a
 * business-specific designation ("Senior Stylist") that had nowhere to live
 * and was silently discarded. This column stores that display-only title; it
 * is never read as an authorization role.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            if (! Schema::hasColumn('staff', 'job_title')) {
                $table->string('job_title', 80)->nullable()->after('email');
            }
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            if (Schema::hasColumn('staff', 'job_title')) {
                $table->dropColumn('job_title');
            }
        });
    }
};
