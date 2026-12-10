<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\InvoiceService;
use App\Services\OrganizationService;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistRegistrationService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Phase 1 — Paid Plan Transition Integrity Tests (Organization & Specialist).
 */
class PlanTransitionIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function createOrgWithSubscription(string $planSlug, string $status = 'active', ?string $cycle = 'monthly'): array
    {
        $owner = User::factory()->create();
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Integrity Org']);
        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Integrity Salon',
            'slug'             => 'integrity-salon-' . Str::random(5),
            'status'           => 'active',
        ]);

        \Illuminate\Support\Facades\DB::table('provider_users')->insert([
            'id'              => (string) Str::uuid(),
            'provider_id'     => $provider->id,
            'user_id'         => $owner->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $plan = Plan::where('slug', $planSlug)->firstOrFail();
        $sub = Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'status'          => $status,
            'billing_cycle'   => $cycle,
            'starts_at'       => now()->subDays(15),
            'trial_ends_at'   => $status === 'trialing' ? now()->addDays(15) : null,
            'renews_at'       => $status === 'active' ? now()->addDays(15) : null,
            'ends_at'         => $status === 'active' ? now()->addDays(15) : ($status === 'expired' ? now()->subDay() : null),
        ]);

        return [$owner, $org, $provider, $sub, $plan];
    }

    public function test_organization_cannot_upgrade_without_verified_payment_and_duplicate_upgrade_is_blocked(): void
    {
        [$owner, $org, $provider, $sub, $starter] = $this->createOrgWithSubscription('starter', 'active');
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        \App\Models\PlanEntitlement::firstOrCreate(
            ['plan_id' => $enterprise->id, 'resource_code' => 'INTELLIGENCE_AI'],
            ['limit' => 1, 'is_active' => true]
        );

        $res = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/change-plan', [
                'plan_id' => $enterprise->id,
            ]);

        $res->assertStatus(202)
            ->assertJsonPath('payment_required', true)
            ->assertJsonPath('subscription.plan_id', $starter->id)
            ->assertJsonPath('currency', 'UGX');

        $invoiceId = $res->json('invoice.id');
        $this->assertNotNull($invoiceId);

        // Effective plan & capabilities MUST remain Starter while payment is pending
        $this->assertSame($starter->id, $sub->fresh()->plan_id);
        $this->assertFalse(app(CapabilityResolver::class)->allows($provider->id, 'INTELLIGENCE_AI'));

        // Duplicate upgrade request while pending invoice exists returns 409
        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/change-plan', [
                'plan_id' => $enterprise->id,
            ])
            ->assertStatus(409);

        // Verified payment activates the target plan
        app(InvoiceService::class)->markAsPaid($invoiceId, 'manual_deposit', [
            'transaction_id' => 'TXN-TEST-001',
        ]);

        $freshSub = $sub->fresh();
        $this->assertSame($enterprise->id, $freshSub->plan_id);
        $this->assertSame('active', $freshSub->status);
        $this->assertTrue(app(CapabilityResolver::class)->allows($provider->id, 'INTELLIGENCE_AI'));
    }

    public function test_organization_trial_to_paid_requires_payment_and_expired_subscription_is_rejected(): void
    {
        [$owner, $org, $provider, $trialSub, $pro] = $this->createOrgWithSubscription('professional', 'trialing');
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        // Trial -> paid requires payment; trial remains trialing on current plan
        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/change-plan', [
                'plan_id' => $enterprise->id,
            ])
            ->assertStatus(202)
            ->assertJsonPath('payment_required', true)
            ->assertJsonPath('subscription.status', 'trialing')
            ->assertJsonPath('subscription.plan_id', $pro->id);

        // Direct unpaid bypass via SubscriptionService::changePlan() is blocked
        $this->expectException(ValidationException::class);
        app(SubscriptionService::class)->changePlan($trialSub->id, $enterprise->id);
    }

    public function test_expired_organization_subscription_cannot_change_plan_and_downgrade_schedules_at_renewal(): void
    {
        [$owner, $org, $provider, $expiredSub] = $this->createOrgWithSubscription('starter', 'expired');
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/change-plan', [
                'plan_id' => $enterprise->id,
            ])
            ->assertStatus(422);

        // Active downgrade schedules at renewal without dropping current plan immediately
        [$owner2, $org2, $provider2, $activeEntSub, $entPlan] = $this->createOrgWithSubscription('enterprise', 'active');
        $starter = Plan::where('slug', 'starter')->firstOrFail();

        $this->actingAs($owner2, 'sanctum')
            ->withHeader('X-Provider-Id', $provider2->id)
            ->postJson('/api/v1/membership/change-plan', [
                'plan_id' => $starter->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('downgrade_scheduled', true)
            ->assertJsonPath('subscription.plan_id', $entPlan->id);

        $this->assertSame($starter->id, $activeEntSub->fresh()->metadata['scheduled_plan_id'] ?? null);
    }

    public function test_specialist_cannot_upgrade_without_verified_payment_and_downgrade_schedules_at_renewal(): void
    {
        $email = 'spec-int-' . Str::random(6) . '@example.com';
        $specialist = Specialist::factory()->create(['email' => $email]);
        $account = SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('SecretPass123!'),
            'is_active'     => true,
        ]);

        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();

        $sub = SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $starter->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
            'billing_cycle' => 'monthly',
            'starts_at'     => now()->subDays(15),
            'renews_at'     => now()->addDays(15),
            'ends_at'       => now()->addDays(15),
        ]);

        $resolver = app(SpecialistCapabilityResolver::class);
        $resolver->clearCache($specialist->id);

        // Starter -> Pro requires verified payment; plan stays Starter and Pro remains locked
        $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/plans/change', [
                'plan_id' => $pro->id,
            ])
            ->assertStatus(202)
            ->assertJsonPath('payment_required', true)
            ->assertJsonPath('subscription.plan_id', $starter->id)
            ->assertJsonPath('target_plan.id', $pro->id)
            ->assertJsonPath('currency', 'UGX')
            ->assertJsonPath('prorated', true);

        $this->assertSame($starter->id, $sub->fresh()->plan_id);
        $this->assertFalse($resolver->allows($specialist->id, 'SPECIALIST_CAREER'));

        // Pro -> Starter schedules downgrade at renewal
        $sub->update(['plan_id' => $pro->id]);
        $resolver->clearCache($specialist->id);

        $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/plans/change', [
                'plan_id' => $starter->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('downgrade_scheduled', true)
            ->assertJsonPath('subscription.plan_id', $pro->id);

        $this->assertSame($starter->id, $sub->fresh()->metadata['scheduled_plan_id'] ?? null);
        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_CAREER'));

        // Trialing Specialist -> paid Starter requires payment
        $reg = app(SpecialistRegistrationService::class)->register(
            'Trial Spec',
            'trial-spec-' . Str::random(6) . '@example.com',
            'SecretPass123!'
        );
        $trialAccount = SpecialistAccount::findOrFail($reg['account_id']);

        $this->actingAs($trialAccount, 'specialist')
            ->postJson('/api/v1/specialist-portal/plans/change', [
                'plan_id' => $starter->id,
            ])
            ->assertStatus(202)
            ->assertJsonPath('payment_required', true)
            ->assertJsonPath('subscription.status', 'trialing');
    }
}
