<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\PlatformEcosystemAuditLog;
use App\Models\PortalAccount;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PO-3 — Ecosystem & Commercial Management tests.
 *
 * Covers the three administrative controllers registered under
 * admin/platform-ecosystem, admin/platform-plans and
 * admin/platform-subscriptions:
 *
 *  1. Capability gating (view vs manage separation, forbidden principals).
 *  2. Directory list/detail shapes and 404 semantics.
 *  3. Non-destructive mutations validated (reason required) and audited.
 *  4. No hard-delete surface for plans; strictly read-only subscriptions.
 *  5. Privacy masking of customer contact details.
 */
class PlatformEcosystemAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(string $role = PlatformRole::PLATFORM_OWNER): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->platform_role = $role;
        return $user;
    }

    private function createOrganization(): Organization
    {
        $owner = User::factory()->create(['status' => 'active']);
        return app(OrganizationService::class)->createForBusinessOwner($owner, [
            'name' => 'PO3 Org ' . Str::random(5),
        ]);
    }

    private function createOrgWithActiveSubscription(): array
    {
        $org = $this->createOrganization();
        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'PO3 Salon ' . Str::random(4),
            'slug'             => 'po3-salon-' . Str::random(6),
            'status'           => 'active',
        ]);

        $plan = \App\Models\Plan::where('slug', 'starter')->firstOrFail();
        $sub = Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(10),
            'renews_at'       => now()->addDays(20),
            'ends_at'         => now()->addDays(20),
        ]);

        return [$org, $provider, $sub, $plan];
    }

    private function createSpecialistWithAccount(): array
    {
        $email = 'po3-spec-' . Str::random(6) . '@example.com';
        $specialist = Specialist::factory()->create(['email' => $email, 'active' => true]);
        $account = SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('Secret123!'),
            'is_active'     => true,
        ]);

        return [$specialist, $account];
    }

    private function createSpecialistSubscription(): \App\Models\SpecialistSubscription
    {
        $email = 'po3-sub-' . Str::random(6) . '@example.com';
        $specialist = Specialist::factory()->create(['email' => $email]);
        $plan = \App\Models\Plan::where('slug', 'specialist-starter')->firstOrFail();

        return \App\Models\SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $plan->id,
            'status'        => 'active',
            'billing_cycle' => 'monthly',
            'starts_at'     => now()->subDays(10),
            'renews_at'     => now()->addDays(20),
            'ends_at'       => now()->addDays(20),
        ]);
    }

    // =========================================================================
    // 1. Capability gating
    // =========================================================================

    public function test_unauthenticated_and_plain_users_are_rejected_on_po3_routes(): void
    {
        $this->json('GET', '/api/v1/admin/platform-ecosystem/overview')->assertStatus(401);
        $this->json('GET', '/api/v1/admin/platform-plans/plans')->assertStatus(401);
        $this->json('GET', '/api/v1/admin/platform-subscriptions')->assertStatus(401);

        $plain = User::factory()->create(['status' => 'active']);
        Sanctum::actingAs($plain, ['*']);

        $this->json('GET', '/api/v1/admin/platform-ecosystem/organizations')->assertStatus(403);
        $this->json('GET', '/api/v1/admin/platform-ecosystem/customers')->assertStatus(403);
        $this->json('GET', '/api/v1/admin/platform-plans/plans')->assertStatus(403);
        $this->json('GET', '/api/v1/admin/platform-subscriptions')->assertStatus(403);
        $this->json('POST', '/api/v1/admin/platform-plans/plans', ['name' => 'x', 'provider_type' => 'salon', 'monthly_price' => 1, 'reason' => 'x'])->assertStatus(403);
    }

    public function test_support_role_reads_every_directory_but_cannot_mutate(): void
    {
        $support = $this->makeAdmin(PlatformRole::SUPPORT);
        Sanctum::actingAs($support, ['*']);

        $this->json('GET', '/api/v1/admin/platform-ecosystem/overview')->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-ecosystem/organizations')->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-ecosystem/specialists')->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-ecosystem/customers')->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-plans/catalogues')->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-plans/plans')->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-subscriptions')->assertStatus(200);

        $org = $this->createOrganization();
        $specialist = Specialist::factory()->create();

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/organizations/{$org->id}/status", [
            'status' => 'suspended',
            'reason' => 'support escalation',
        ])->assertStatus(403);

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/verification", [
            'status' => 'under_review',
            'reason' => 'support review',
        ])->assertStatus(403);

        $this->json('POST', '/api/v1/admin/platform-plans/plans', [
            'name'          => 'Support Forbidden Package',
            'provider_type' => 'salon',
            'monthly_price' => 1000,
            'reason'        => 'should never be allowed',
        ])->assertStatus(403);
    }

    public function test_specialist_and_portal_accounts_are_forbidden_from_po3_surfaces(): void
    {
        [$specialist, $specialistAccount] = $this->createSpecialistWithAccount();
        Sanctum::actingAs($specialistAccount, ['*']);

        $this->json('GET', '/api/v1/admin/platform-ecosystem/overview')
            ->assertStatus(403)
            ->assertJson(['message' => 'Unauthorized: Specialist and customer portal accounts are forbidden from platform administration.']);
        $this->json('GET', '/api/v1/admin/platform-subscriptions')->assertStatus(403);

        $customer = Customer::factory()->create();
        $portalAccount = PortalAccount::create([
            'id'          => (string) Str::uuid(),
            'customer_id' => $customer->id,
            'email'       => 'po3-portal-' . Str::random(5) . '@example.com',
            'password'    => Hash::make('Secret123!'),
        ]);
        Sanctum::actingAs($portalAccount, ['*']);

        $this->json('GET', '/api/v1/admin/platform-ecosystem/customers')->assertStatus(403);
        $this->json('GET', '/api/v1/admin/platform-plans/plans')->assertStatus(403);
    }

    // =========================================================================
    // 2. Overview statistics
    // =========================================================================

    public function test_overview_exposes_ecosystem_totals_and_subscription_posture(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        $response = $this->json('GET', '/api/v1/admin/platform-ecosystem/overview')->assertStatus(200);

        $response->assertJsonStructure([
            'data' => [
                'totals' => ['organizations', 'providers', 'locations', 'independent_specialists', 'customers'],
                'subscriptions' => ['organization', 'specialist'],
                'active_trials',
                'package_distribution',
                'definitions',
            ],
        ]);

        $this->assertIsInt($response->json('data.totals.organizations'));
        $this->assertIsInt($response->json('data.subscriptions.organization.active'));
        $this->assertIsInt($response->json('data.subscriptions.specialist.active'));
    }

    // =========================================================================
    // 3. Organizations directory + lifecycle mutation
    // =========================================================================

    public function test_organization_directory_list_detail_and_status_mutation_write_audit(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        $org = $this->createOrganization();

        $list = $this->json('GET', '/api/v1/admin/platform-ecosystem/organizations')->assertStatus(200);
        $list->assertJsonStructure(['items', 'meta']);
        $this->assertNotNull(collect($list->json('items'))->firstWhere('id', $org->id));

        $detail = $this->json('GET', "/api/v1/admin/platform-ecosystem/organizations/{$org->id}")
            ->assertStatus(200);
        $this->assertSame($org->id, $detail->json('data.organization.id'));

        $this->json('GET', '/api/v1/admin/platform-ecosystem/organizations/' . Str::uuid())
            ->assertStatus(404);

        // Validation: reason required, status whitelist, no-op refused.
        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/organizations/{$org->id}/status", [
            'status' => 'suspended',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/organizations/{$org->id}/status", [
            'status' => 'exploded',
            'reason' => 'not a status',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/organizations/{$org->id}/status", [
            'status' => 'active',
            'reason' => 'already active',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->json('PATCH', '/api/v1/admin/platform-ecosystem/organizations/' . Str::uuid() . '/status', [
            'status' => 'suspended',
            'reason' => 'missing subject',
        ])->assertStatus(404);

        // Successful non-destructive lifecycle change.
        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/organizations/{$org->id}/status", [
            'status' => 'suspended',
            'reason' => 'PO-3 governance suspension test',
        ])->assertStatus(200)->assertJsonPath('message', 'Organization status updated.');

        $this->assertSame(
            'suspended',
            DB::table('organizations')->where('id', $org->id)->value('status')
        );

        $audit = PlatformEcosystemAuditLog::query()
            ->where('action', PlatformEcosystemAuditLog::ACTION_ORGANIZATION_STATUS_CHANGED)
            ->where('subject_id', $org->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('suspended', $audit->new_values['status']);
        $this->assertSame('active', $audit->previous_values['status']);
        $this->assertSame('PO-3 governance suspension test', $audit->reason);
        $this->assertSame($admin->email, $audit->actor_email);
    }

    // =========================================================================
    // 4. Independent Specialists directory + mutations
    // =========================================================================

    public function test_specialist_verification_and_account_lifecycle_mutations_write_audit(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        [$specialist, $account] = $this->createSpecialistWithAccount();

        $list = $this->json('GET', '/api/v1/admin/platform-ecosystem/specialists')->assertStatus(200);
        $list->assertJsonStructure(['items', 'meta']);
        $this->assertNotNull(collect($list->json('items'))->firstWhere('id', $specialist->id));

        $detail = $this->json('GET', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}")
            ->assertStatus(200);
        $this->assertSame($specialist->id, $detail->json('data.specialist.id'));

        $this->json('GET', '/api/v1/admin/platform-ecosystem/specialists/' . Str::uuid())
            ->assertStatus(404);

        // Verification review.
        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/verification", [
            'status' => 'nonsense',
            'reason' => 'invalid state',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/verification", [
            'status' => 'submitted',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/verification", [
            'status' => 'submitted',
            'reason' => 'documents received',
        ])->assertStatus(200)->assertJsonPath('message', 'Specialist verification updated.');

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/verification", [
            'status' => 'submitted',
            'reason' => 'repeat of the same state',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        $verificationAudit = PlatformEcosystemAuditLog::query()
            ->where('action', PlatformEcosystemAuditLog::ACTION_SPECIALIST_VERIFICATION_UPDATED)
            ->where('subject_id', $specialist->id)
            ->first();
        $this->assertNotNull($verificationAudit);
        $this->assertSame('submitted', $verificationAudit->new_values['verification_status']);
        $this->assertSame('documents received', $verificationAudit->reason);

        // Login-account lifecycle (flag only, never a delete).
        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/account-status", [
            'is_active' => false,
            'reason'    => 'PO-3 login suspension test',
        ])->assertStatus(200)->assertJsonPath('message', 'Specialist account status updated.');

        $this->assertSame(
            0,
            (int) DB::table('specialist_accounts')->where('id', $account->id)->value('is_active')
        );

        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$specialist->id}/account-status", [
            'is_active' => false,
            'reason'    => 'already inactive',
        ])->assertStatus(422)->assertJsonValidationErrors(['is_active']);

        $accountAudit = PlatformEcosystemAuditLog::query()
            ->where('action', PlatformEcosystemAuditLog::ACTION_SPECIALIST_ACCOUNT_STATUS_CHANGED)
            ->where('subject_id', $specialist->id)
            ->first();
        $this->assertNotNull($accountAudit);
        $this->assertFalse($accountAudit->new_values['is_active']);

        // Specialist without a linked account -> 404, not a create.
        $lonely = Specialist::factory()->create();
        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/specialists/{$lonely->id}/account-status", [
            'is_active' => false,
            'reason'    => 'no account exists',
        ])->assertStatus(404);

        $this->json('PATCH', '/api/v1/admin/platform-ecosystem/specialists/' . Str::uuid() . '/verification', [
            'status' => 'rejected',
            'reason' => 'missing subject',
        ])->assertStatus(404);
    }

    // =========================================================================
    // 5. Customers directory — privacy-conscious and read-only
    // =========================================================================

    public function test_customer_directory_is_masked_and_has_no_mutation_surface(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        $rawEmail = 'po3.customer.' . Str::random(5) . '@example.com';
        $customer = Customer::factory()->create([
            'name'  => 'PO3 Customer',
            'email' => $rawEmail,
            'phone' => '+256700111222',
        ]);

        $list = $this->json('GET', '/api/v1/admin/platform-ecosystem/customers')->assertStatus(200);
        $list->assertJsonStructure(['items', 'meta']);
        $row = collect($list->json('items'))->firstWhere('id', $customer->id);
        $this->assertNotNull($row);
        $this->assertNotSame($rawEmail, $row['email_masked'] ?? null);
        $this->assertStringNotContainsString($rawEmail, $list->getContent());

        $detail = $this->json('GET', "/api/v1/admin/platform-ecosystem/customers/{$customer->id}")
            ->assertStatus(200);
        $this->assertSame($customer->id, $detail->json('data.customer.id'));
        $this->assertNotSame($rawEmail, $detail->json('data.customer.email_masked') ?? null);
        $this->assertStringNotContainsString($rawEmail, $detail->getContent());

        $this->json('GET', '/api/v1/admin/platform-ecosystem/customers/' . Str::uuid())
            ->assertStatus(404);

        // No mutation verbs are registered for customers.
        $this->json('POST', '/api/v1/admin/platform-ecosystem/customers', ['name' => 'x'])->assertStatus(405);
        $this->json('PATCH', "/api/v1/admin/platform-ecosystem/customers/{$customer->id}", ['name' => 'x'])->assertStatus(405);
        $this->json('DELETE', "/api/v1/admin/platform-ecosystem/customers/{$customer->id}")->assertStatus(405);
    }

    // =========================================================================
    // 6. Plans & Packages catalogue
    // =========================================================================

    public function test_plan_catalogue_mutations_require_reason_and_write_audit(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        $name = 'PO3 Test Package ' . Str::random(4);

        // Create validation.
        $this->json('POST', '/api/v1/admin/platform-plans/plans', [
            'name'          => $name,
            'provider_type' => 'salon',
            'monthly_price' => 120000,
            'reason'        => '',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->json('POST', '/api/v1/admin/platform-plans/plans', [
            'name'          => $name,
            'provider_type' => 'not-a-provider-type',
            'monthly_price' => 120000,
            'reason'        => 'PO-3 catalogue test',
        ])->assertStatus(422)->assertJsonValidationErrors(['provider_type']);

        // Successful creation.
        $created = $this->json('POST', '/api/v1/admin/platform-plans/plans', [
            'name'          => $name,
            'provider_type' => 'salon',
            'monthly_price' => 120000,
            'yearly_price'  => 1200000,
            'currency'      => 'UGX',
            'reason'        => 'PO-3 catalogue creation test',
        ])->assertStatus(201)->assertJsonPath('message', 'Package created.');

        $planId = $created->json('data.plan.id');
        $this->assertNotEmpty($planId);

        $createAudit = PlatformEcosystemAuditLog::query()
            ->where('action', PlatformEcosystemAuditLog::ACTION_PLAN_CREATED)
            ->where('subject_id', $planId)
            ->first();
        $this->assertNotNull($createAudit);
        $this->assertSame('PO-3 catalogue creation test', $createAudit->reason);

        // Duplicate slug refused.
        $this->json('POST', '/api/v1/admin/platform-plans/plans', [
            'name'          => $name,
            'provider_type' => 'salon',
            'monthly_price' => 120000,
            'reason'        => 'duplicate',
        ])->assertStatus(422)->assertJsonValidationErrors(['slug']);

        // List + detail.
        $list = $this->json('GET', '/api/v1/admin/platform-plans/plans?search=' . urlencode($name))
            ->assertStatus(200);
        $list->assertJsonStructure(['items', 'meta']);
        $this->assertNotNull(collect($list->json('items'))->firstWhere('id', $planId));

        $this->json('GET', "/api/v1/admin/platform-plans/plans/{$planId}")->assertStatus(200);
        $this->json('GET', '/api/v1/admin/platform-plans/plans/' . Str::uuid())->assertStatus(404);

        // Update without a reason is refused.
        $this->json('PATCH', "/api/v1/admin/platform-plans/plans/{$planId}", [
            'monthly_price' => 130000,
        ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->json('PATCH', "/api/v1/admin/platform-plans/plans/{$planId}", [
            'monthly_price' => 130000,
            'reason'        => 'PO-3 price correction test',
        ])->assertStatus(200)->assertJsonPath('message', 'Package updated.');

        $updateAudit = PlatformEcosystemAuditLog::query()
            ->where('action', PlatformEcosystemAuditLog::ACTION_PLAN_UPDATED)
            ->where('subject_id', $planId)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($updateAudit);
        $this->assertSame('PO-3 price correction test', $updateAudit->reason);
        $this->assertEquals(130000, (float) ($updateAudit->new_values['monthly_price'] ?? 0));

        // Availability toggle without reason refused, with reason applied.
        $this->json('PATCH', "/api/v1/admin/platform-plans/plans/{$planId}/availability", [
            'is_active' => false,
        ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->json('PATCH', "/api/v1/admin/platform-plans/plans/{$planId}/availability", [
            'is_active' => false,
            'reason'    => 'PO-3 availability test',
        ])->assertStatus(200)->assertJsonPath('message', 'Package availability updated.');

        $detail = $this->json('GET', "/api/v1/admin/platform-plans/plans/{$planId}")->assertStatus(200);
        $this->assertFalse($detail->json('data.plan.is_active'));

        // No hard-delete surface exists for referenced plans.
        $this->json('DELETE', "/api/v1/admin/platform-plans/plans/{$planId}")->assertStatus(405);

        // The plan row still exists.
        $this->assertNotNull(DB::table('plans')->where('id', $planId)->first());
    }

    public function test_plan_price_change_with_live_subscribers_requires_acknowledgement(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        [, , , $plan] = $this->createOrgWithActiveSubscription();

        $this->json('PATCH', "/api/v1/admin/platform-plans/plans/{$plan->id}", [
            'monthly_price' => 99999,
            'reason'        => 'live subscriber impact',
        ])->assertStatus(422)->assertJsonValidationErrors(['acknowledge_existing_subscribers']);

        $this->json('PATCH', "/api/v1/admin/platform-plans/plans/{$plan->id}", [
            'monthly_price'       => 99999,
            'reason'              => 'live subscriber impact',
            'acknowledge_existing_subscribers' => true,
        ])->assertStatus(200)->assertJsonPath('message', 'Package updated.');

        $this->assertEquals(
            99999,
            (float) DB::table('plans')->where('id', $plan->id)->value('monthly_price')
        );

        $audit = PlatformEcosystemAuditLog::query()
            ->where('action', PlatformEcosystemAuditLog::ACTION_PLAN_UPDATED)
            ->where('subject_id', $plan->id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('acknowledged impact on', $audit->reason);
    }

    // =========================================================================
    // 7. Subscriptions — strictly read-only, both billing domains
    // =========================================================================

    public function test_subscriptions_are_read_only_and_union_both_billing_domains(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        [, , $orgSub] = $this->createOrgWithActiveSubscription();
        $specSub = $this->createSpecialistSubscription();

        $list = $this->json('GET', '/api/v1/admin/platform-subscriptions')->assertStatus(200);
        $list->assertJsonStructure(['items', 'meta']);

        $domains = collect($list->json('items'))->pluck('domain')->unique()->sort()->values()->all();
        $this->assertSame(['organization', 'specialist'], $domains);
        $this->assertNotNull(collect($list->json('items'))->firstWhere('id', $orgSub->id));
        $this->assertNotNull(collect($list->json('items'))->firstWhere('id', $specSub->id));

        // Domain filter narrows the union.
        $orgOnly = $this->json('GET', '/api/v1/admin/platform-subscriptions?domain=organization')
            ->assertStatus(200);
        $this->assertSame(
            ['organization'],
            collect($orgOnly->json('items'))->pluck('domain')->unique()->values()->all()
        );

        // Detail resolution is domain-scoped.
        $this->json('GET', "/api/v1/admin/platform-subscriptions/organization/{$orgSub->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.subscription.id', $orgSub->id);

        $this->json('GET', "/api/v1/admin/platform-subscriptions/specialist/{$specSub->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.subscription.id', $specSub->id);

        // Cross-domain resolution fails rather than leaking another tenant's row.
        $this->json('GET', "/api/v1/admin/platform-subscriptions/organization/{$specSub->id}")
            ->assertStatus(404);

        $this->json('GET', '/api/v1/admin/platform-subscriptions/billing/' . Str::uuid())
            ->assertStatus(422);

        $this->json('GET', '/api/v1/admin/platform-subscriptions/organization/' . Str::uuid())
            ->assertStatus(404);

        // No mutation surface whatsoever.
        $this->json('POST', '/api/v1/admin/platform-subscriptions', ['status' => 'cancelled'])->assertStatus(405);
        $this->json('PATCH', "/api/v1/admin/platform-subscriptions/organization/{$orgSub->id}", [
            'status' => 'cancelled',
        ])->assertStatus(405);
        $this->json('DELETE', "/api/v1/admin/platform-subscriptions/organization/{$orgSub->id}")->assertStatus(405);

        // The subscription is untouched by every attempt above.
        $this->assertSame(
            'active',
            DB::table('subscriptions')->where('id', $orgSub->id)->value('status')
        );
    }
}
