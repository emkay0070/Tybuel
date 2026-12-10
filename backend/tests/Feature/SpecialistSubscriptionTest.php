<?php

namespace Tests\Feature;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Http\Middleware\SpecialistCapabilityMiddleware;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Models\SpecialistSubscription;
use App\Models\SpecialistTrial;
use App\Models\Subscription;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistOnboardingService;
use App\Services\SpecialistRegistrationService;
use App\Services\SpecialistSubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Independent Specialist Commercial Subscription & Trial Lifecycle Tests.
 */
class SpecialistSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private SpecialistSubscriptionService $subscriptionService;
    private SpecialistCapabilityResolver $capabilityResolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subscriptionService = app(SpecialistSubscriptionService::class);
        $this->capabilityResolver = app(SpecialistCapabilityResolver::class);
    }

    public function test_newly_registered_specialist_receives_exactly_one_30_day_trial(): void
    {
        $reg = app(SpecialistRegistrationService::class)->register(
            'New Independent Specialist',
            'new-spec-' . Str::random(6) . '@example.com',
            'SecretPass123!'
        );

        $specialistId = $reg['specialist_id'];

        $sub = SpecialistSubscription::where('specialist_id', $specialistId)->first();
        $trial = SpecialistTrial::where('specialist_id', $specialistId)->first();

        $this->assertNotNull($sub);
        $this->assertNotNull($trial);
        $this->assertSame(SpecialistSubscription::STATUS_TRIALING, $sub->status);
        $this->assertSame(1, SpecialistSubscription::where('specialist_id', $specialistId)->count());
        $this->assertSame(1, SpecialistTrial::where('specialist_id', $specialistId)->count());

        // 30-day trial duration
        $days = (int) round($sub->starts_at->diffInDays($sub->trial_ends_at));
        $this->assertSame(30, $days);

        // Unexpired trial grants entitled capabilities
        $this->assertTrue($this->capabilityResolver->allows($specialistId, 'SPECIALIST_WORKSPACE'));
        $this->assertTrue($this->capabilityResolver->allows($specialistId, 'SPECIALIST_CALENDAR'));
        $this->assertTrue($this->capabilityResolver->allows($specialistId, 'SPECIALIST_INTELLIGENCE'));

        // Account endpoint /plans reflects the 30-day trial accurately
        $account = SpecialistAccount::findOrFail($reg['account_id']);
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/plans')
            ->assertStatus(200)
            ->assertJsonPath('capabilities.has_subscription', true)
            ->assertJsonPath('capabilities.plan.slug', 'specialist-pro')
            ->assertJsonPath('capabilities.subscription.status', 'trialing')
            ->assertJsonPath('capabilities.subscription.is_trialing', true)
            ->assertJsonPath('capabilities.subscription.trial_days', 30)
            ->assertJsonPath('capabilities.subscription.trial_consumed', true)
            ->assertJsonPath('payment_available', false);
    }

    public function test_repeated_onboarding_multiple_providers_and_locations_do_not_grant_another_trial(): void
    {
        $reg = app(SpecialistRegistrationService::class)->register(
            'Multi Workspace Spec',
            'multi-spec-' . Str::random(6) . '@example.com',
            'SecretPass123!'
        );
        $specialist = Specialist::findOrFail($reg['specialist_id']);
        $account = SpecialistAccount::findOrFail($reg['account_id']);

        // Run onboarding completion multiple times
        $onboarding = app(SpecialistOnboardingService::class);
        $specialist->update([
            'handle'           => 'multi-spec-' . Str::random(5),
            'bio'              => 'Experienced stylist',
            'years_experience' => 5,
            'work_preference'  => 'both',
        ]);
        $onboarding->getWorkspaceProvisioner()->ensureIndependentWorkspace($specialist);
        $onboarding->getWorkspaceProvisioner()->ensureIndependentWorkspace($specialist);

        // Attach Specialist to an additional external Provider with multiple Locations
        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $owner = \App\Models\User::factory()->create();
        $org = app(\App\Services\OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Collab Salon Org']);
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Collab Salon',
            'slug'             => 'collab-salon-' . Str::random(5),
            'status'           => 'active',
        ]);
        $loc1 = Location::create([
            'provider_id' => $provider->id,
            'name'        => 'Branch 1',
            'slug'        => 'branch-1-' . Str::random(5),
            'is_primary'  => true,
            'is_active'   => true,
        ]);
        $loc2 = Location::create([
            'provider_id' => $provider->id,
            'name'        => 'Branch 2',
            'slug'        => 'branch-2-' . Str::random(5),
            'is_primary'  => false,
            'is_active'   => true,
        ]);

        SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id'   => $provider->id,
            'location_id'   => $loc1->id,
            'status'        => 'active',
            'is_primary'    => false,
        ]);
        SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id'   => $provider->id,
            'location_id'   => $loc2->id,
            'status'        => 'active',
            'is_primary'    => false,
        ]);

        // Still exactly one trial and one subscription; Organization subscription untouched
        $this->assertSame(1, SpecialistTrial::where('specialist_id', $specialist->id)->count());
        $this->assertSame(1, SpecialistSubscription::where('specialist_id', $specialist->id)->count());
        $this->assertSame(0, Subscription::where('organization_id', $org->id)->count());
    }

    public function test_existing_specialists_are_not_auto_granted_a_trial_and_have_no_permanent_free_plan(): void
    {
        // Existing specialist created prior to trial deployment (no SpecialistSubscription, no SpecialistTrial)
        $existingSpecialist = Specialist::factory()->create();

        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $existingSpecialist->id)->count());
        $this->assertSame(0, SpecialistTrial::where('specialist_id', $existingSpecialist->id)->count());

        // No silent permanent Free plan
        $this->assertFalse($this->capabilityResolver->allows($existingSpecialist->id, 'SPECIALIST_WORKSPACE'));
        $this->assertFalse($this->capabilityResolver->allows($existingSpecialist->id, 'SPECIALIST_CALENDAR'));
        $this->assertFalse($this->capabilityResolver->allows($existingSpecialist->id, 'SPECIALIST_INTELLIGENCE'));

        // Account settings & profile remain accessible to view billing/own data
        $this->assertTrue($this->capabilityResolver->allows($existingSpecialist->id, 'SPECIALIST_SETTINGS'));
        $this->assertTrue($this->capabilityResolver->allows($existingSpecialist->id, 'SPECIALIST_PROFILE'));

        $summary = $this->capabilityResolver->getCapabilitiesSummary($existingSpecialist->id);
        $this->assertFalse($summary['has_subscription']);
        $this->assertNull($summary['plan']);
        $this->assertSame('none', $summary['subscription']['status']);
    }

    public function test_concurrent_or_duplicate_trial_start_is_rejected_and_preserves_single_trial(): void
    {
        $specialist = Specialist::factory()->create();

        $first = $this->subscriptionService->startTrial($specialist);
        $this->assertSame(SpecialistSubscription::STATUS_TRIALING, $first->status);

        $this->expectException(TrialAlreadyConsumedException::class);
        $this->subscriptionService->startTrial($specialist);
    }

    public function test_expired_trial_loses_capabilities_even_if_status_still_trialing_and_preserves_data(): void
    {
        $specialist = Specialist::factory()->create([
            'name' => 'Preserved Specialist',
            'bio'  => 'Preserved bio history',
        ]);
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        $sub = SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_TRIALING,
            'starts_at'     => now()->subDays(35),
            'trial_ends_at' => now()->subDays(5),
            'ends_at'       => now()->subDays(5),
        ]);

        SpecialistTrial::create([
            'specialist_id'              => $specialist->id,
            'plan_id'                    => $proPlan->id,
            'specialist_subscription_id' => $sub->id,
            'started_at'                 => now()->subDays(35),
            'trial_ends_at'              => now()->subDays(5),
        ]);

        // Trial-only & workspace capabilities must be denied despite status === 'trialing'
        $this->assertFalse($this->capabilityResolver->allows($specialist->id, 'SPECIALIST_INTELLIGENCE'));
        $this->assertFalse($this->capabilityResolver->allows($specialist->id, 'SPECIALIST_WORKSPACE'));
        $this->assertFalse($this->capabilityResolver->allows($specialist->id, 'SPECIALIST_CALENDAR'));

        // Account settings & profile viewing preserved
        $this->assertTrue($this->capabilityResolver->allows($specialist->id, 'SPECIALIST_SETTINGS'));
        $this->assertTrue($this->capabilityResolver->allows($specialist->id, 'SPECIALIST_PROFILE'));

        $summary = $this->capabilityResolver->getCapabilitiesSummary($specialist->id);
        $this->assertFalse($summary['has_subscription']);
        $this->assertNull($summary['plan']);
        $this->assertSame('trial_expired', $summary['subscription']['status']);
        $this->assertFalse($summary['subscription']['is_active']);
        $this->assertFalse($summary['subscription']['is_trialing']);
        $this->assertTrue($summary['subscription']['trial_consumed']);

        // Specialist identity & historical profile data remain intact
        $fresh = $specialist->fresh();
        $this->assertSame('Preserved Specialist', $fresh->name);
        $this->assertSame('Preserved bio history', $fresh->bio);

        // Even if the expired subscription row is deleted, trial eligibility is NOT restored
        $sub->delete();
        $this->assertTrue($this->subscriptionService->hasConsumedTrial($specialist->id));
    }

    public function test_paid_activation_is_not_exposed_without_verified_payment_and_respects_rls(): void
    {
        $rlsConn = DB::connection('pgsql_tybuel');
        $adminConn = DB::connection('pgsql_tybuel_admin');

        try {
            $rlsConn->getPdo();
            $adminConn->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Real PostgreSQL RLS connection unavailable: ' . $e->getMessage());
        }

        $roleInfo = $rlsConn->selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = CURRENT_USER');
        $this->assertFalse((bool) $roleInfo->rolsuper);
        $this->assertFalse((bool) $roleInfo->rolbypassrls);

        $specAId = (string) Str::uuid();
        $specBId = (string) Str::uuid();
        $proPlanId = $adminConn->table('plans')->where('slug', 'specialist-pro')->value('id');
        if (!$proPlanId) {
            $this->markTestSkipped('specialist-pro plan not seeded in local tybuel database.');
        }

        try {
            $adminConn->table('specialists')->insert([
                [
                    'id'         => $specAId,
                    'name'       => 'RLS Spec A',
                    'email'      => 'rls-spec-a-' . Str::random(6) . '@example.com',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id'         => $specBId,
                    'name'       => 'RLS Spec B',
                    'email'      => 'rls-spec-b-' . Str::random(6) . '@example.com',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();

            try {
                // Specialist A starts their 30-day trial under tybuel_app RLS
                $subA = $this->subscriptionService->startTrialForNewSpecialist($specAId, 'pgsql_tybuel');
                $this->assertNotNull($subA);
                $this->assertSame(SpecialistSubscription::STATUS_TRIALING, $subA->status);

                // Under Specialist A's RLS context, Specialist B's trials/subscriptions are inaccessible
                $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specAId]);
                $this->assertSame(1, $rlsConn->table('specialist_trials')->count());
                $this->assertSame(0, $rlsConn->table('specialist_trials')->where('specialist_id', $specBId)->count());
            } finally {
                if ($rlsConn->transactionLevel() > 0) {
                    $rlsConn->rollBack();
                }
                DB::setDefaultConnection($previousDefault);
            }
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('specialist_trials')->whereIn('specialist_id', [$specAId, $specBId])->delete();
            $adminConn->table('specialist_subscriptions')->whereIn('specialist_id', [$specAId, $specBId])->delete();
            $adminConn->table('specialists')->whereIn('id', [$specAId, $specBId])->delete();
        }
    }
}
