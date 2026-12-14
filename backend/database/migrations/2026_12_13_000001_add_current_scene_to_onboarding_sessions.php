<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PR-2 (D9): persist the canonical onboarding scene identifier.
 *
 * `current_step` keeps its legacy six-value vocabulary for compatibility with
 * existing drafts and the checklist. The wizard, however, renders more scenes
 * than that vocabulary can distinguish, so resume-after-refresh needs its own
 * stable identifier. Nullable: every pre-existing session simply has no scene
 * recorded yet and resumes at the welcome scene.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('onboarding_sessions', 'current_scene')) {
                $table->string('current_scene', 40)->nullable()->after('current_step');
            }
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('onboarding_sessions', 'current_scene')) {
                $table->dropColumn('current_scene');
            }
        });
    }
};
