<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Retire the permanent `free` plan and the legacy trial pseudo-plans.
 *
 * TYBUEL launches commercially: trialing is represented by the Subscription's
 * status ('trialing') plus trial dates, on a real paid plan. The permanent
 * `free` plan and the `*-free-trial` plans are therefore redundant:
 *
 *   • free           — the permanent free tier being retired.
 *   • free-trial     — a salon plan whose only meaning was "a 14-day trial".
 *   • spa-free-trial — the spa equivalent.
 *
 * Retirement is a soft, data-only change: the plan rows are preserved (no
 * DELETE), so historical subscriptions and foreign keys keep resolving. Rows are
 * marked inactive so they no longer appear in the active-plan catalogue used by
 * new business onboarding and subscription selection. PlanService additionally
 * excludes these slugs defensively at query time.
 *
 * Any pre-existing subscription that references one of these plans continues to
 * resolve its plan normally.
 */
return new class extends Migration
{
    /**
     * Slugs retired from new business onboarding and subscription selection.
     * The rows themselves are deliberately preserved.
     */
    private const RETIRED_SLUGS = ['free', 'free-trial', 'spa-free-trial'];

    public function up(): void
    {
        DB::table('plans')
            ->whereIn('slug', self::RETIRED_SLUGS)
            ->update([
                'is_active'  => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Restores catalogue visibility only; it never recreates rows.
        DB::table('plans')
            ->whereIn('slug', self::RETIRED_SLUGS)
            ->update([
                'is_active'  => true,
                'updated_at' => now(),
            ]);
    }
};
