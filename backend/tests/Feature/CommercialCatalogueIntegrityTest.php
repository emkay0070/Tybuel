<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Services\PlanService;
use Database\Seeders\PlanEntitlementSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 1 — Commercial catalogue integrity for the first client pilot.
 *
 * Locks the approved corrections:
 *  - no unsupported promises in customer-facing package copy
 *  - no outdated 14-day trial descriptions (approved duration: 30 days)
 *  - retired Free plans stay inactive through seeder runs and plan listings
 *  - Starter receives its essential operational entitlements
 *  - approved Specialist Starter/Pro prices and entitlements are preserved
 *  - plan features reach the API as arrays (plan cards render them)
 *  - the integrity migration is additive and idempotent
 *
 * Prices, staff/branch limits and add-on prices are deliberately NOT asserted
 * beyond the approved Specialist package values: they remain pending owner
 * approval.
 */
class CommercialCatalogueIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const BUSINESS_SLUGS = ['starter', 'professional', 'premium', 'enterprise'];

    private const RETIRED_SLUGS = ['free', 'free-trial', 'spa-free-trial', 'specialist-free'];

    /**
     * Customer-facing promises the product cannot honour today. Removed from
     * package descriptions by the approved Phase 1 corrections.
     */
    private const BANNED_TERMS = [
        'SMS',
        'API access',
        'white-label',
        'marketing tool',
        'custom branding',
        'wallet',
        '24/7',
        'SLA',
        'account manager',
        'training program',
        'priority support',
        'dedicated support',
    ];

    // ── Copy integrity ─────────────────────────────────────────────────────────

    public function test_active_package_copy_contains_no_unsupported_promises(): void
    {
        $this->seed(PlanSeeder::class);

        $plans = Plan::where('is_active', true)->get();
        $this->assertNotEmpty($plans, 'Expected an active package catalogue after seeding.');

        foreach ($plans as $plan) {
            $copy = $plan->description . ' ' . implode(' ', $this->featuresOf($plan));

            foreach (self::BANNED_TERMS as $term) {
                $this->assertFalse(
                    stripos($copy, $term) !== false,
                    "Package \"{$plan->slug}\" still promises \"{$term}\": {$copy}"
                );
            }
        }
    }

    public function test_no_package_describes_a_14_day_trial(): void
    {
        $this->seed(PlanSeeder::class);

        foreach (Plan::all() as $plan) {
            $copy = $plan->description . ' ' . implode(' ', $this->featuresOf($plan));

            $this->assertFalse(
                stripos($copy, '14 day') !== false,
                "Package \"{$plan->slug}\" still describes a 14-day trial: {$copy}"
            );
        }

        // The retired trial rows must state the approved 30-day duration.
        foreach (['free-trial', 'spa-free-trial'] as $slug) {
            $trialPlan = Plan::where('slug', $slug)->firstOrFail();
            $this->assertStringContainsString('30 days', $trialPlan->description);
        }
    }

    public function test_business_packages_only_commit_to_email_support(): void
    {
        $this->seed(PlanSeeder::class);

        foreach (Plan::whereIn('slug', self::BUSINESS_SLUGS)->get() as $plan) {
            $this->assertSame(
                'email',
                $plan->support_level,
                "Package \"{$plan->slug}\" must only commit to the support tier the pilot can deliver."
            );
        }
    }

    // ── Retired Free plans ─────────────────────────────────────────────────────

    public function test_retired_free_plans_stay_inactive_in_seeders_and_listings(): void
    {
        $this->seed(PlanSeeder::class);

        foreach (self::RETIRED_SLUGS as $slug) {
            $plan = Plan::where('slug', $slug)->firstOrFail();
            $this->assertFalse(
                $plan->is_active,
                "Retired plan \"{$slug}\" was reactivated by the seeder."
            );
        }

        $planService = app(PlanService::class);

        $allActive = $planService->getAllActivePlans()->pluck('slug')->all();
        foreach (self::RETIRED_SLUGS as $retired) {
            $this->assertNotContains($retired, $allActive, "Retired plan \"{$retired}\" leaked into the active catalogue.");
        }

        foreach (['salon', 'spa', 'specialist', 'independent_specialist'] as $providerType) {
            $slugs = $planService->getActivePlansByProvider($providerType)->pluck('slug')->all();

            foreach (self::RETIRED_SLUGS as $retired) {
                $this->assertNotContains(
                    $retired,
                    $slugs,
                    "Retired plan \"{$retired}\" leaked into the {$providerType} catalogue."
                );
            }
        }
    }

    // ── Starter entitlements ───────────────────────────────────────────────────

    public function test_starter_receives_essential_operational_entitlements(): void
    {
        $this->seed(PlanSeeder::class);
        $this->seed(PlanEntitlementSeeder::class);

        $starter = Plan::where('slug', 'starter')->firstOrFail();

        foreach (['CALENDAR_WEEK', 'CALENDAR_MONTH', 'CUSTOMER_PORTAL'] as $code) {
            $entitlement = PlanEntitlement::where('plan_id', $starter->id)
                ->where('resource_code', $code)
                ->first();

            $this->assertNotNull($entitlement, "Starter is missing its {$code} entitlement.");
            $this->assertTrue($entitlement->is_active, "Starter {$code} entitlement must be active.");
            $this->assertGreaterThan(0, $entitlement->limit, "Starter {$code} entitlement must be granted.");
        }

        // Approved allocation: advanced analytics is Professional and above.
        $analytics = PlanEntitlement::where('plan_id', $starter->id)
            ->where('resource_code', 'ANALYTICS_ADVANCED')
            ->first();

        $this->assertTrue(
            $analytics === null || ! $analytics->is_active || $analytics->limit <= 0,
            'Starter must not receive the Advanced analytics entitlement.'
        );
    }

    // ── Specialist catalogue preservation ──────────────────────────────────────

    public function test_seeding_preserves_the_approved_specialist_catalogue(): void
    {
        // The commercial migration has already configured the approved
        // catalogue; seeding must not resurrect specialist-free or reprice.
        $this->seed(PlanSeeder::class);
        $this->seed(PlanEntitlementSeeder::class);

        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $this->assertTrue($starter->is_active);
        $this->assertSame(15000.0, (float) $starter->monthly_price);
        $this->assertSame(150000.0, (float) $starter->yearly_price);

        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();
        $this->assertTrue($pro->is_active);
        $this->assertSame(35000.0, (float) $pro->monthly_price);
        $this->assertSame(350000.0, (float) $pro->yearly_price);

        $free = Plan::where('slug', 'specialist-free')->firstOrFail();
        $this->assertFalse($free->is_active, 'The retired specialist Free plan must stay inactive.');

        // PlanEntitlementSeeder wipes and rebuilds plan_entitlements — the
        // specialist capability entitlements must survive that rebuild.
        $this->assertFeatureEntitlements($starter, [
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_PROFILE',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_SETTINGS',
            'SPECIALIST_VERIFICATION',
        ]);

        $this->assertFeatureEntitlements($pro, [
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_PROFILE',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_SETTINGS',
            'SPECIALIST_VERIFICATION',
            'SPECIALIST_CAREER',
            'SPECIALIST_INTELLIGENCE',
            'SPECIALIST_FINANCE',
            'SPECIALIST_JOURNEY',
            'SPECIALIST_CLIENT_INSIGHTS',
        ]);
    }

    // ── Feature encoding (plan cards render features) ──────────────────────────

    public function test_seeded_features_decode_to_arrays_for_plan_cards(): void
    {
        $this->seed(PlanSeeder::class);

        foreach (Plan::whereIn('slug', self::BUSINESS_SLUGS)->get() as $plan) {
            $features = $plan->features;

            $this->assertIsArray(
                $features,
                "Package \"{$plan->slug}\" features must decode to an array, otherwise plan cards render no feature list."
            );
            $this->assertNotEmpty($features, "Package \"{$plan->slug}\" must advertise its feature list.");
        }
    }

    // ── Integrity migration behaviour ──────────────────────────────────────────

    public function test_integrity_migration_is_additive_and_idempotent(): void
    {
        $this->seed(PlanSeeder::class);

        $starter = Plan::where('slug', 'starter')->firstOrFail();

        // Simulate a wiped entitlement set (the state PlanEntitlementSeeder
        // historically left behind on a fresh database), then verify the
        // migration heals it without duplicating anything.
        PlanEntitlement::where('plan_id', $starter->id)
            ->where('resource_code', 'CALENDAR_WEEK')
            ->delete();
        $this->assertNull(
            PlanEntitlement::where('plan_id', $starter->id)->where('resource_code', 'CALENDAR_WEEK')->first(),
            'Precondition: the Starter CALENDAR_WEEK entitlement must be absent before the heal.'
        );

        $migration = include database_path('migrations/2026_12_15_000001_commercial_catalogue_integrity.php');

        $migration->up();

        $this->assertNotNull(
            PlanEntitlement::where('plan_id', $starter->id)->where('resource_code', 'CALENDAR_WEEK')->first(),
            'The integrity migration must grant Starter its essential operational entitlements.'
        );
        $this->assertFalse(
            Plan::where('slug', 'specialist-free')->firstOrFail()->is_active,
            'The integrity migration must keep the retired specialist Free plan inactive.'
        );

        $before = $this->entitlementCounts();
        $migration->up();

        $this->assertSame(
            $before,
            $this->entitlementCounts(),
            'Re-running the integrity migration must not duplicate entitlements.'
        );
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    private function featuresOf(Plan $plan): array
    {
        $features = $plan->features;

        // Tolerate legacy double-encoded rows written by older seeders.
        if (is_string($features)) {
            $decoded = json_decode($features, true);
            $features = is_array($decoded) ? $decoded : [];
        }

        return is_array($features) ? $features : [];
    }

    private function assertFeatureEntitlements(Plan $plan, array $codes): void
    {
        foreach ($codes as $code) {
            $entitlement = PlanEntitlement::where('plan_id', $plan->id)
                ->where('resource_code', $code)
                ->first();

            $this->assertNotNull($entitlement, "Package \"{$plan->slug}\" is missing the {$code} entitlement.");
            $this->assertTrue($entitlement->is_active, "Package \"{$plan->slug}\" {$code} entitlement must be active.");
        }
    }

    private function entitlementCounts(): array
    {
        return PlanEntitlement::query()
            ->selectRaw('plan_id, resource_code, count(*) as occurrences')
            ->groupBy('plan_id', 'resource_code')
            ->orderBy('plan_id')
            ->orderBy('resource_code')
            ->get()
            ->map(fn (PlanEntitlement $row) => "{$row->plan_id}:{$row->resource_code}={$row->occurrences}")
            ->all();
    }
}
