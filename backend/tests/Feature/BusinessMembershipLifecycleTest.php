<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderCapacity;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\InvoiceService;
use App\Services\OrganizationService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * CE-4 — Membership transition, downgrade safety and add-on validity.
 *
 * Proves capability resolution across the commercial lifecycle:
 *  - active trial → granted; trial expiry → revoked immediately (no cache
 *    flush required — eligibility is evaluated fresh on every call);
 *  - trial conversion / mid-cycle upgrade via verified payment settlement;
 *  - scheduled downgrade → entitlements retained until the paid period ends,
 *    then the expiry sweep applies the lower tier and revokes immediately;
 *  - cancellation → paid-through grace period, then revocation;
 *  - every transition path invalidates capability caches.
 *
 * Downgrade safety: existing booking/reminder overrides, staff/location
 * records and purchased capacity are preserved — never silently deleted —
 * while modification of restricted configuration is denied.
 *
 * Add-on validity: purchased capacity honours its paid validity window
 * (expired rows stop counting; records are never destructively removed).
 */
class BusinessMembershipLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const PRO_CODES = ['ANALYTICS_ADVANCED', 'BOOKING_SERVICE_RULES', 'BOOKING_LOCATION_RULES'];
    private const PREMIUM_CODES = ['ANALYTICS_ADVANCED', 'BOOKING_SERVICE_RULES', 'BOOKING_LOCATION_RULES', 'INTELLIGENCE_AI', 'BRANDING_CUSTOM'];

    private function ensurePlan(string $slug, array $codes): Plan
    {
        $plan = Plan::where('slug', $slug)->first() ?? Plan::create([
            'name'          => ucfirst($slug),
            'slug'          => $slug,
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);

        foreach ($codes as $code) {
            PlanEntitlement::firstOrCreate(
                ['plan_id' => $plan->id, 'resource_code' => $code],
                ['limit' => 1, 'reset_period' => 'never', 'is_active' => true]
            );
        }

        return $plan;
    }

    /** Organization + salon provider + owner (attached), no subscription. */
    private function orgWithOwner(): array
    {
        $owner = User::factory()->create();
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'CE4 Lifecycle Org']);
        $salonType = \App\Models\ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'CE4 Salon',
            'slug'             => 'ce4-salon-' . Str::random(5),
            'status'           => 'active',
        ]);

        DB::table('provider_users')->insert([
            'id'              => (string) Str::uuid(),
            'provider_id'     => $provider->id,
            'user_id'         => $owner->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return [$owner, $org, $provider];
    }

    private function createSubscription(Organization $org, Provider $provider, Plan $plan, array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(15),
            'renews_at'       => now()->addDays(15),
            'ends_at'         => now()->addDays(15),
        ], $overrides));
    }

    private function resolver(): CapabilityResolver
    {
        return app(CapabilityResolver::class);
    }

    // --- Trial lifecycle -------------------------------------------------

    public function test_active_trial_grants_capabilities_and_expiry_revokes_them_immediately(): void
    {
        $plan = $this->ensurePlan('professional', self::PRO_CODES);
        [, $org, $provider] = $this->orgWithOwner();

        $subscription = app(SubscriptionService::class)->startTrial($org->id, $plan->id);

        $this->assertSame('trialing', $subscription->status);
        $this->assertTrue($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));
        $this->assertTrue($this->resolver()->getCapabilitiesSummary($provider->id)['features']['ANALYTICS_ADVANCED'] ?? false);

        // Trial expiry takes effect immediately — eligibility is never cached,
        // so no explicit cache flush may be required to revoke access.
        $subscription->update(['trial_ends_at' => now()->subMinute()]);
        $this->assertFalse($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));
        $this->assertArrayNotHasKey(
            'ANALYTICS_ADVANCED',
            $this->resolver()->getCapabilitiesSummary($provider->id)['features']
        );

        // The scheduled sweep records the expiry; history is preserved and
        // entitlements stay revoked.
        $this->assertSame(1, app(SubscriptionService::class)->expireDueTrials());
        $this->assertSame('expired', $subscription->fresh()->status);
        $this->assertFalse($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));
    }

    public function test_trial_conversion_via_verified_payment_activates_plan_and_capabilities(): void
    {
        $professional = $this->ensurePlan('professional', self::PRO_CODES);
        $enterprise = $this->ensurePlan('enterprise', self::PREMIUM_CODES);
        [, $org, $provider] = $this->orgWithOwner();

        $subscription = app(SubscriptionService::class)->startTrial($org->id, $professional->id);

        $change = app(SubscriptionService::class)->requestPlanChange($subscription->id, $enterprise->id);
        $this->assertSame('payment_required', $change['action']);
        $this->assertNotNull($change['invoice'] ?? null);

        // Pending payment never changes entitlements: the trial keeps its
        // current tier and cannot leak the target tier.
        $this->assertSame($professional->id, $subscription->fresh()->plan_id);
        $this->assertTrue($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));
        $this->assertFalse($this->resolver()->allows($provider->id, 'INTELLIGENCE_AI'));

        // Successful payment settlement converts the trial and grants the
        // target capabilities immediately (transition clears the caches).
        app(InvoiceService::class)->markAsPaid($change['invoice']->id, 'manual_deposit', [
            'transaction_id' => 'TXN-CE4-TRIAL-001',
        ]);

        $fresh = $subscription->fresh();
        $this->assertSame($enterprise->id, $fresh->plan_id);
        $this->assertSame('active', $fresh->status);
        $this->assertTrue($this->resolver()->allows($provider->id, 'INTELLIGENCE_AI'));
    }

    // --- Paid upgrades ---------------------------------------------------

    public function test_mid_cycle_upgrade_grants_new_capabilities_after_settlement(): void
    {
        $starter = $this->ensurePlan('starter', []);
        $professional = $this->ensurePlan('professional', self::PRO_CODES);
        [, $org, $provider] = $this->orgWithOwner();
        $subscription = $this->createSubscription($org, $provider, $starter);

        $this->assertFalse($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));

        $change = app(SubscriptionService::class)->requestPlanChange($subscription->id, $professional->id);
        $this->assertSame('payment_required', $change['action']);
        $this->assertFalse($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));

        app(InvoiceService::class)->markAsPaid($change['invoice']->id, 'manual_deposit', [
            'transaction_id' => 'TXN-CE4-UPGRADE-001',
        ]);

        $this->assertSame($professional->id, $subscription->fresh()->plan_id);
        $this->assertTrue($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));
    }

    // --- Scheduled downgrade + expiry ------------------------------------

    public function test_scheduled_downgrade_keeps_entitlements_until_period_end_then_revokes(): void
    {
        $enterprise = $this->ensurePlan('enterprise', self::PREMIUM_CODES);
        $starter = $this->ensurePlan('starter', []);
        [, $org, $provider] = $this->orgWithOwner();
        $subscription = $this->createSubscription($org, $provider, $enterprise);

        $this->assertTrue($this->resolver()->allows($provider->id, 'INTELLIGENCE_AI'));

        $change = app(SubscriptionService::class)->requestPlanChange($subscription->id, $starter->id);
        $this->assertSame('downgrade_scheduled', $change['action']);
        $this->assertSame($enterprise->id, $subscription->fresh()->plan_id);
        $this->assertSame($starter->id, $subscription->fresh()->metadata['scheduled_plan_id'] ?? null);

        // Entitlements are retained for the period already paid for.
        $this->assertTrue($this->resolver()->allows($provider->id, 'INTELLIGENCE_AI'));

        // Period ends without renewal: the sweep applies the scheduled
        // downgrade, clears caches and the lower tier applies immediately.
        $subscription->fresh()->update(['ends_at' => now()->subMinute()]);
        $this->assertSame(1, app(SubscriptionService::class)->expireDueSubscriptions());

        $fresh = $subscription->fresh();
        $this->assertSame('expired', $fresh->status);
        $this->assertSame($starter->id, $fresh->plan_id);
        $this->assertArrayNotHasKey('scheduled_plan_id', $fresh->metadata ?? []);
        $this->assertFalse($this->resolver()->allows($provider->id, 'INTELLIGENCE_AI'));
        $this->assertFalse($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));
    }

    // --- Cancellation + renewal ------------------------------------------

    public function test_cancellation_keeps_paid_through_access_then_revokes(): void
    {
        $professional = $this->ensurePlan('professional', self::PRO_CODES);
        [, $org, $provider] = $this->orgWithOwner();
        $subscription = $this->createSubscription($org, $provider, $professional, [
            'ends_at' => now()->addDays(10),
            'renews_at' => now()->addDays(10),
        ]);

        $cancelled = app(SubscriptionService::class)->cancelSubscription($subscription->id, 'ce4 test');
        $this->assertSame('cancelled', $cancelled->status);

        // Paid-through grace period: capabilities remain until the period
        // the Organization already paid for ends.
        $this->assertTrue($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));

        // Past the paid-through period the cancellation stops granting.
        $subscription->fresh()->update(['ends_at' => now()->subDay()]);
        $this->assertFalse($this->resolver()->allows($provider->id, 'ANALYTICS_ADVANCED'));

        // Recovery stays possible: the subscription row is preserved intact
        // (nothing deleted), so resume/renew paths remain available.
        $this->assertNotNull(Subscription::find($subscription->id));
    }

    // --- Downgrade safety: records, configs, capacity ---------------------

    public function test_downgrade_preserves_existing_configs_records_and_capacity(): void
    {
        $professional = $this->ensurePlan('professional', self::PRO_CODES);
        $this->ensurePlan('starter', []);

        $org = Organization::factory()->create();
        $provider = Provider::factory()->forOrganization($org)->create(['type' => 'salon', 'active' => true]);
        $user = User::factory()->create(['status' => 'active']);
        \App\Models\ProviderUser::factory()->owner()->create([
            'user_id'     => $user->id,
            'provider_id' => $provider->id,
        ]);
        $subscription = $this->createSubscription($org, $provider, $professional);
        $token = $user->createToken('test-token')->plainTextToken;

        $location = Location::factory()->create(['provider_id' => $provider->id]);
        $service = Service::factory()->create(['provider_id' => $provider->id]);

        $capacity = new ProviderCapacity();
        $capacity->provider_id = $provider->id;
        $capacity->resource_code = 'STAFF_SEAT';
        $capacity->additional_capacity = 5;
        $capacity->expires_at = null;
        $capacity->is_active = true;
        $capacity->save();

        // Write an advanced location reminder override while entitled.
        $reminders = [
            ['id' => 'r1', 'minutes' => 60, 'enabled' => true, 'label' => '1 hour before'],
        ];
        $this->withToken($token)
            ->putJson("/api/v1/locations/{$location->id}/booking-config", [
                'booking_policy_override' => ['reminders' => $reminders],
            ])
            ->assertStatus(200)
            ->assertJsonPath('configuration.booking_policy_override.reminders.0.minutes', 60);

        $before = $this->withToken($token)
            ->getJson("/api/v1/locations/{$location->id}/booking-config")
            ->assertStatus(200)
            ->json();
        $this->assertNotNull($before['configuration']['booking_policy']['reminders'] ?? null);

        // Applied downgrade to Starter (transition clears capability caches).
        $subscription->fresh()->update(['plan_id' => $this->ensurePlan('starter', [])->id]);
        $this->resolver()->clearOrganizationCache($org->id);
        $this->assertFalse($this->resolver()->allows($provider->id, 'BOOKING_LOCATION_RULES'));

        // 1) Existing override reads stay open and byte-identical.
        $after = $this->withToken($token)
            ->getJson("/api/v1/locations/{$location->id}/booking-config")
            ->assertStatus(200)
            ->json();
        $this->assertEquals($before, $after, 'Existing configuration must survive the downgrade unchanged');

        // 2) Further modification of restricted configuration is denied.
        $this->withToken($token)
            ->putJson("/api/v1/locations/{$location->id}/booking-config", [
                'booking_policy_override' => ['reminders' => []],
            ])
            ->assertStatus(403)
            ->assertJson(['capability' => 'BOOKING_LOCATION_RULES']);

        // 3) The denied write changed nothing.
        $final = $this->withToken($token)
            ->getJson("/api/v1/locations/{$location->id}/booking-config")
            ->assertStatus(200)
            ->json();
        $this->assertEquals($before, $final, 'A denied write must never modify stored configuration');

        // 4) Business records and purchased capacity are preserved — no
        //    destructive removal on downgrade.
        $this->assertNotNull(Location::find($location->id));
        $this->assertNotNull(Service::find($service->id));
        $this->assertNotNull(ProviderCapacity::where('provider_id', $provider->id)->where('resource_code', 'STAFF_SEAT')->first());
        $this->assertGreaterThanOrEqual(
            5,
            $this->resolver()->limit($provider->id, 'STAFF_SEAT'),
            'Purchased capacity must remain counted after the downgrade'
        );
    }

    // --- Add-on validity --------------------------------------------------

    public function test_addon_capacity_respects_its_paid_validity_window(): void
    {
        $plan = $this->ensurePlan('professional', self::PRO_CODES);
        PlanEntitlement::firstOrCreate(
            ['plan_id' => $plan->id, 'resource_code' => 'STAFF_SEAT'],
            ['limit' => 2, 'reset_period' => 'never', 'is_active' => true]
        );

        [, $org, $provider] = $this->orgWithOwner();
        $this->createSubscription($org, $provider, $plan);
        $resolver = $this->resolver();

        // Baseline: plan base limit only.
        $this->assertSame(2, $resolver->limit($provider->id, 'STAFF_SEAT'));

        // A valid purchased add-on extends the limit (invalidation mirrors
        // AddOnPurchaseController, which clears caches after settlement).
        $valid = new ProviderCapacity();
        $valid->provider_id = $provider->id;
        $valid->resource_code = 'STAFF_SEAT';
        $valid->additional_capacity = 3;
        $valid->expires_at = null;
        $valid->is_active = true;
        $valid->save();
        $resolver->clearCache($provider->id);
        $this->assertSame(5, $resolver->limit($provider->id, 'STAFF_SEAT'));

        // An expired add-on stops counting — its paid window has elapsed —
        // while the row itself is preserved (never deleted).
        $expired = new ProviderCapacity();
        $expired->provider_id = $provider->id;
        $expired->resource_code = 'STAFF_SEAT';
        $expired->additional_capacity = 10;
        $expired->expires_at = now()->subDay();
        $expired->is_active = true;
        $expired->save();
        $resolver->clearCache($provider->id);

        $this->assertSame(5, $resolver->limit($provider->id, 'STAFF_SEAT'), 'Expired capacity must not extend the limit');
        $this->assertNotNull(ProviderCapacity::find($expired->id), 'Expired capacity rows are preserved, never deleted');
        $this->assertFalse($expired->isValid());
    }
}
