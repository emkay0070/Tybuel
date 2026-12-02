<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\SpecialistAssignment;
use App\Models\Subscription;
use App\Services\CapabilityResolver;
use App\Support\SeatLock;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * OrganizationQuotaOwnershipTest — verification of Organization-owned
 * membership, entitlements and billing.
 *
 * These tests pin the exact cross-provider behaviours of the
 * "one Organization, one subscription, shared entitlements, multiple
 * operating Providers" model:
 *
 *   • STAFF_SEAT and BRANCH quotas are owned and measured Organization-wide
 *     (a Professional plan's 10 seats are shared across every Provider under
 *     the Organization, not independently granted per Provider);
 *   • a separate Organization keeps its own independent allowance;
 *   • how the per-Provider seat advisory lock behaves across Providers that
 *     share one Organization;
 *   • Subscription ownership stays with the Organization, while
 *     representativeProviderId() is only a compatibility reference for
 *     legacy provider-keyed integrations.
 */
class OrganizationQuotaOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
    }

    // ------------------------------------------------------------------
    // Organization-wide quota verification
    // ------------------------------------------------------------------

    /**
     * A Professional-style plan grants 10 STAFF_SEAT entitlements to the
     * Organization. Provider A consumes 6, Provider B consumes 4, and
     * Provider C — sharing the same Organization — cannot add an eleventh
     * staff member. Neither consuming Provider can add one either.
     */
    public function test_staff_seat_quota_is_shared_organization_wide_across_providers()
    {
        $plan = $this->createPlan(['STAFF_SEAT' => 10]);
        $organization = $this->createOrganizationSubscription($plan);

        $providerA = $this->createProvider($organization);
        $providerB = $this->createProvider($organization);
        $providerC = $this->createProvider($organization);

        $this->assignSeats($providerA, 6);
        $this->assignSeats($providerB, 4);

        $resolver = app(CapabilityResolver::class);

        // The limit is the Organization's plan entitlement — identical no
        // matter which Provider asks.
        $this->assertSame(10, $resolver->limit($providerC->id, 'STAFF_SEAT'));

        // Usage aggregates every Provider beneath the Organization.
        $this->assertSame(10, $resolver->usage($providerA->id, 'STAFF_SEAT'));
        $this->assertSame(10, $resolver->usage($providerB->id, 'STAFF_SEAT'));
        $this->assertSame(10, $resolver->usage($providerC->id, 'STAFF_SEAT'));

        // No seats remain anywhere in the Organization.
        $this->assertSame(0, $resolver->remaining($providerC->id, 'STAFF_SEAT'));

        // Provider C cannot add an eleventh staff member...
        $this->assertFalse($resolver->canAdd($providerC->id, 'STAFF_SEAT'));

        // ...and neither can the Providers that already consumed the seats.
        $this->assertFalse($resolver->canAdd($providerA->id, 'STAFF_SEAT'));
        $this->assertFalse($resolver->canAdd($providerB->id, 'STAFF_SEAT'));
    }

    /**
     * A separate Organization has its own independent allowance: saturating
     * one Organization's seats must not reduce another Organization's plan.
     */
    public function test_a_separate_organization_has_an_independent_seat_allowance()
    {
        $plan = $this->createPlan(['STAFF_SEAT' => 10]);

        $orgOne = $this->createOrganizationSubscription($plan);
        $orgTwo = $this->createOrganizationSubscription($plan);

        $providerOne = $this->createProvider($orgOne);
        $providerTwo = $this->createProvider($orgTwo);

        $this->assignSeats($providerOne, 10);

        $resolver = app(CapabilityResolver::class);

        // Organization one is saturated.
        $this->assertSame(10, $resolver->usage($providerOne->id, 'STAFF_SEAT'));
        $this->assertFalse($resolver->canAdd($providerOne->id, 'STAFF_SEAT'));

        // Organization two is untouched: same plan, zero usage, able to add.
        $this->assertSame(10, $resolver->limit($providerTwo->id, 'STAFF_SEAT'));
        $this->assertSame(0, $resolver->usage($providerTwo->id, 'STAFF_SEAT'));
        $this->assertSame(10, $resolver->remaining($providerTwo->id, 'STAFF_SEAT'));
        $this->assertTrue($resolver->canAdd($providerTwo->id, 'STAFF_SEAT'));
    }

    /**
     * BRANCH is the other Organization-wide quota resource: locations created
     * under any Provider count against the Organization's single allowance.
     */
    public function test_branch_quota_is_shared_organization_wide_across_providers()
    {
        $plan = $this->createPlan(['BRANCH' => 3]);
        $organization = $this->createOrganizationSubscription($plan);

        $providerA = $this->createProvider($organization);
        $providerB = $this->createProvider($organization);

        $this->createLocations($providerA, 2);
        $this->createLocations($providerB, 1);

        $resolver = app(CapabilityResolver::class);

        $this->assertSame(3, $resolver->limit($providerB->id, 'BRANCH'));
        $this->assertSame(3, $resolver->usage($providerB->id, 'BRANCH'));
        $this->assertSame(0, $resolver->remaining($providerB->id, 'BRANCH'));
        $this->assertFalse($resolver->canAdd($providerB->id, 'BRANCH'));
    }

    /**
     * The seat-allocation advisory lock is keyed on the ORGANIZATION, not the
     * Provider, so that a shared Organization-wide seat quota is serialized
     * across every staff-creation path:
     *   • two allocations for DIFFERENT Providers beneath the SAME
     *     Organization contend on one lock and cannot overshoot together;
     *   • a Provider in a different Organization uses a different key and is
     *     not blocked by the first Organization's in-flight allocation.
     */
    public function test_staff_seat_allocation_is_serialized_organization_wide_across_providers()
    {
        $plan = $this->createPlan(['STAFF_SEAT' => 10]);

        $organization = $this->createOrganizationSubscription($plan);
        $providerA = $this->createProvider($organization);
        $providerB = $this->createProvider($organization);

        // A second, independent Organization must not contend with the first.
        $otherOrganization = $this->createOrganizationSubscription($plan);
        $providerOther = $this->createProvider($otherOrganization);

        // Providers beneath one Organization share a single lock key...
        $this->assertSame(SeatLock::key($providerA), SeatLock::key($providerB));
        // ...and a different Organization uses its own key.
        $this->assertNotSame(SeatLock::key($providerA), SeatLock::key($providerOther));

        $holderName = 'pgsql_org_quota_lock_holder';
        $workerName = 'pgsql_org_quota_lock_worker';

        foreach ([$holderName, $workerName] as $connectionName) {
            config(["database.connections.{$connectionName}" => config('database.connections.pgsql')]);
            DB::purge($connectionName);
        }

        $holder = DB::connection($holderName);
        $worker = DB::connection($workerName);

        try {
            // Provider A begins allocating a seat and holds its Organization's lock.
            $holder->beginTransaction();
            SeatLock::acquire($providerA, $holderName);

            // Phase 1 — a DIFFERENT Provider in the SAME Organization contends
            // on that Organization's lock and is serialized (blocked).
            $worker->statement("SET lock_timeout = '400ms'");
            $worker->beginTransaction();
            $sameOrgBlocked = false;
            try {
                SeatLock::acquire($providerB, $workerName);
            } catch (QueryException $exception) {
                $sameOrgBlocked = true;
                $this->assertStringContainsString('lock timeout', strtolower($exception->getMessage()));
            } finally {
                if ($worker->transactionLevel() > 0) {
                    $worker->rollBack();
                }
            }
            $this->assertTrue(
                $sameOrgBlocked,
                'Providers beneath one Organization must serialize on the shared Organization seat lock.'
            );

            // Phase 2 — a Provider in a different Organization is not blocked.
            $worker->beginTransaction();
            $otherOrgBlocked = false;
            try {
                SeatLock::acquire($providerOther, $workerName);
            } catch (QueryException $exception) {
                $otherOrgBlocked = true;
            } finally {
                if ($worker->transactionLevel() > 0) {
                    $worker->rollBack();
                }
            }
            $this->assertFalse(
                $otherOrgBlocked,
                'A separate Organization must keep an independent seat lock.'
            );
        } finally {
            if ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }
            DB::purge($holderName);
            DB::purge($workerName);
        }
    }

    // ------------------------------------------------------------------
    // Billing-reference verification
    // ------------------------------------------------------------------

    /**
     * The Organization owns the subscription. Calling the compatibility
     * reference representativeProviderId() must NOT quietly hand billing
     * ownership to the first Provider.
     */
    public function test_representative_provider_reference_does_not_transfer_billing_ownership()
    {
        $plan = $this->createPlan(['STAFF_SEAT' => 10]);
        $organization = $this->createOrganizationSubscription($plan);

        // Deterministic creation order for the representative Provider.
        $providerA = Provider::factory()
            ->forOrganization($organization)
            ->create(['created_at' => now()->subMinutes(10)]);
        $providerB = Provider::factory()
            ->forOrganization($organization)
            ->create(['created_at' => now()]);

        $subscription = Subscription::where('organization_id', $organization->id)->firstOrFail();

        // Ownership belongs to the Organization; no Provider was recorded.
        $this->assertSame($organization->id, $subscription->organization_id);
        $this->assertNull($subscription->provider_id);

        // The reference is drawn from the Organization's own Providers (the
        // earliest created) — a compatibility lookup, not an owner.
        $this->assertSame($providerA->id, $subscription->representativeProviderId());
        $this->assertTrue(
            $organization->providers()->whereKey($subscription->representativeProviderId())->exists(),
            'The representative Provider must belong to the owning Organization.'
        );
        $this->assertNotSame($providerB->id, $subscription->representativeProviderId());

        // Resolving the reference leaves ownership untouched.
        $subscription->refresh();
        $this->assertNull($subscription->provider_id);
        $this->assertSame($organization->id, $subscription->organization_id);
    }

    /**
     * A legacy row that still carries provider_id keeps working for
     * provider-keyed integrations, while ownership stays with the
     * Organization.
     */
    public function test_legacy_provider_keyed_subscription_remains_compatible_through_the_reference()
    {
        $plan = $this->createPlan(['STAFF_SEAT' => 10]);
        $organization = $this->createOrganizationSubscription($plan);
        $provider = $this->createProvider($organization);

        $subscription = Subscription::where('organization_id', $organization->id)->firstOrFail();
        $subscription->update(['provider_id' => $provider->id]);

        $subscription->refresh();
        $this->assertSame($provider->id, $subscription->representativeProviderId());
        $this->assertSame($organization->id, $subscription->organization_id);
    }

    /**
     * A Provider reads its subscription through its Organization rather than
     * owning an independent subscription.
     */
    public function test_a_provider_resolves_its_subscription_through_the_organization()
    {
        $plan = $this->createPlan(['STAFF_SEAT' => 10]);
        $organization = $this->createOrganizationSubscription($plan);
        $provider = $this->createProvider($organization);

        $this->assertNotNull($provider->subscription);
        $this->assertSame($organization->id, $provider->subscription->organization_id);
        $this->assertNull($provider->subscription->provider_id);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * Create an active plan with the given resource entitlements.
     *
     * @param array<string,int> $entitlements resource_code => limit (-1 = unlimited)
     */
    private function createPlan(array $entitlements): Plan
    {
        $plan = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Organization Quota Plan',
            'slug'          => 'org-quota-plan-' . uniqid(),
            'monthly_price' => 0,
            'yearly_price'  => 0,
            'is_active'     => true,
        ]);

        foreach ($entitlements as $resourceCode => $limit) {
            PlanEntitlement::create([
                'plan_id'       => $plan->id,
                'resource_code' => $resourceCode,
                'limit'         => $limit,
                'reset_period'  => 'never',
                'is_active'     => true,
            ]);
        }

        return $plan;
    }

    /**
     * Create an Organization together with its Organization-owned subscription.
     */
    private function createOrganizationSubscription(Plan $plan): Organization
    {
        $organization = Organization::factory()->create();

        Subscription::create([
            'organization_id' => $organization->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'starts_at'       => now(),
        ]);

        return $organization;
    }

    private function createProvider(Organization $organization): Provider
    {
        return Provider::factory()->forOrganization($organization)->create();
    }

    /**
     * Register $count eligible staff assignments owned by $provider.
     * Eligible assignments are the STAFF_SEAT usage unit.
     */
    private function assignSeats(Provider $provider, int $count): void
    {
        SpecialistAssignment::factory()->count($count)->create([
            'provider_id' => $provider->id,
            'status'      => 'active',
        ]);
    }

    /**
     * Create $count locations owned by $provider, slugged uniquely to avoid
     * factory slug collisions.
     */
    private function createLocations(Provider $provider, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Location::factory()->create([
                'provider_id' => $provider->id,
                'slug'        => 'org-quota-loc-' . Str::lower(Str::random(10)),
            ]);
        }
    }
}
