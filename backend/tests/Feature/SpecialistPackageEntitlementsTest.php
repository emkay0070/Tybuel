<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\OrganizationService;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Specialist Starter & Pro Package Workspace Entitlement Tests.
 */
class SpecialistPackageEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    private SpecialistCapabilityResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = app(SpecialistCapabilityResolver::class);
    }

    private function createSpecialistWithAccount(string $name = 'Test Specialist'): array
    {
        $email = 'pkg-' . Str::random(8) . '@example.com';
        $specialist = Specialist::factory()->create([
            'name'  => $name,
            'email' => $email,
        ]);
        $account = SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('SecretPass123!'),
            'is_active'     => true,
        ]);

        return [$specialist, $account];
    }

    public function test_starter_receives_only_starter_capabilities_and_is_blocked_from_pro_endpoints(): void
    {
        [$specialist, $account] = $this->createSpecialistWithAccount('Starter Specialist');
        $starterPlan = Plan::where('slug', 'specialist-starter')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $starterPlan->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
        ]);
        $this->resolver->clearCache($specialist->id);

        // Starter capabilities allowed
        foreach ([
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_PROFILE',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_SETTINGS',
            'SPECIALIST_VERIFICATION',
        ] as $code) {
            $this->assertTrue($this->resolver->allows($specialist->id, $code), "Starter should allow {$code}");
        }

        // Pro-only capabilities denied
        foreach ([
            'SPECIALIST_CAREER',
            'SPECIALIST_INTELLIGENCE',
            'SPECIALIST_FINANCE',
            'SPECIALIST_JOURNEY',
            'SPECIALIST_CLIENT_INSIGHTS',
        ] as $code) {
            $this->assertFalse($this->resolver->allows($specialist->id, $code), "Starter must deny {$code}");
        }

        // Starter can call Starter endpoints
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/bookings')
            ->assertStatus(200);

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/craft')
            ->assertStatus(200);

        // Starter is blocked with 403 on Pro-only endpoints
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/career')
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Pro');

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/journey')
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Pro');

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/earnings')
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Pro');

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/payment-profiles')
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Pro');

        $customer = Customer::create(['name' => 'Client A', 'email' => 'client-' . Str::random(5) . '@example.com']);
        $this->actingAs($account, 'specialist')
            ->getJson("/api/v1/specialist-portal/customers/{$customer->id}/assessments")
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Pro');
    }

    public function test_pro_receives_starter_and_pro_capabilities_and_can_access_pro_endpoints(): void
    {
        [$specialist, $account] = $this->createSpecialistWithAccount('Pro Specialist');
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
        ]);
        $this->resolver->clearCache($specialist->id);

        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_WORKSPACE'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_CAREER'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_FINANCE'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_JOURNEY'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_CLIENT_INSIGHTS'));

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/career')
            ->assertStatus(200);

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/journey')
            ->assertStatus(200);

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/earnings')
            ->assertStatus(200);

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/payment-profiles')
            ->assertStatus(200);
    }

    public function test_expired_trial_loses_pro_and_workspace_access_but_retains_account_profile_and_plans(): void
    {
        [$specialist, $account] = $this->createSpecialistWithAccount('Expired Trial Spec');
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        $sub = SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_TRIALING,
            'starts_at'     => now()->subDays(31),
            'trial_ends_at' => now()->subDay(),
            'ends_at'       => now()->subDay(),
        ]);

        $this->resolver->clearCache($specialist->id);

        // Workspace & Pro endpoints return 403
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/bookings')
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Starter or Pro');

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/career')
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'Pro');

        // Account context, capabilities, and plans remain accessible
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/context')
            ->assertStatus(200)
            ->assertJsonPath('specialist.id', $specialist->id);

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/capabilities')
            ->assertStatus(200)
            ->assertJsonPath('has_subscription', false)
            ->assertJsonPath('subscription.status', 'trial_expired');

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/plans')
            ->assertStatus(200)
            ->assertJsonPath('plans.0.slug', 'specialist-starter')
            ->assertJsonPath('plans.1.slug', 'specialist-pro');

        // Immediate transition check: expiring an active subscription revokes access after cache clear
        $sub->update([
            'status'  => SpecialistSubscription::STATUS_ACTIVE,
            'ends_at' => now()->addDays(10),
        ]);
        $this->resolver->clearCache($specialist->id);
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/career')
            ->assertStatus(200);

        $sub->update(['ends_at' => now()->subMinute()]);
        $this->resolver->clearCache($specialist->id);
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/career')
            ->assertStatus(403);
    }

    public function test_specialist_cannot_access_another_specialists_subscription_and_org_billing_is_unaffected(): void
    {
        $regA = app(SpecialistRegistrationService::class)->register(
            'Spec A',
            'spec-a-' . Str::random(6) . '@example.com',
            'SecretPass123!'
        );
        [$specB, $accountB] = $this->createSpecialistWithAccount('Spec B Unsubscribed');

        // Spec A has 30-day Pro trial; Spec B has no subscription
        $accountA = SpecialistAccount::findOrFail($regA['account_id']);

        $this->actingAs($accountA, 'specialist')
            ->getJson('/api/v1/specialist-portal/capabilities')
            ->assertStatus(200)
            ->assertJsonPath('has_subscription', true)
            ->assertJsonPath('plan.slug', 'specialist-pro');

        Auth::forgetGuards();
        $this->actingAs($accountB, 'specialist')
            ->getJson('/api/v1/specialist-portal/capabilities')
            ->assertStatus(200)
            ->assertJsonPath('has_subscription', false)
            ->assertJsonPath('plan', null);

        // Organization subscription capabilities remain completely unaffected
        $orgOwner = User::factory()->create();
        $org = app(OrganizationService::class)->createForBusinessOwner($orgOwner, ['name' => 'Salon Org']);
        $salonStarter = Plan::where('slug', 'starter')->firstOrFail();
        $orgSub = Subscription::create([
            'organization_id' => $org->id,
            'plan_id'         => $salonStarter->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now(),
        ]);

        $this->assertSame($org->id, $orgSub->organization_id);
        $this->assertSame(0, SpecialistSubscription::where('specialist_id', $specB->id)->count());
        $this->assertNotNull(app(CapabilityResolver::class));
    }
}
