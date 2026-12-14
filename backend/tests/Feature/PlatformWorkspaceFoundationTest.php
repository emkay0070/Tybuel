<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\PlatformPaymentMethod;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\ProviderUser;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformWorkspaceFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_owner_without_organization_or_provider_lands_at_platform(): void
    {
        config(['platform.roles.' . PlatformRole::PLATFORM_OWNER => ['owner@tybuel.io']]);

        $owner = User::factory()->create([
            'name'              => 'TYBUEL Owner',
            'email'             => 'owner@tybuel.io',
            'password'          => Hash::make('Secret123!'),
            'email_verified_at' => now(),
            'status'            => 'registered',
        ]);

        $this->assertSame(0, $owner->providers()->count());
        $this->assertSame(0, $owner->organizations()->count());

        $login = $this->postJson('/api/v1/auth/login', [
            'email'    => 'owner@tybuel.io',
            'password' => 'Secret123!',
        ])->assertStatus(200);

        $login->assertJsonPath('account_type', 'user');
        $login->assertJsonPath('next_route', '/platform');

        $token = $login->json('token');

        $me = $this->withToken($token)
            ->getJson('/api/v1/auth/user')
            ->assertStatus(200);

        $me->assertJsonPath('next_route', '/platform');
        $me->assertJsonPath('platform_capabilities.role', PlatformRole::PLATFORM_OWNER);
        $me->assertJsonPath('platform_capabilities.can_view_invoices', true);
        $me->assertJsonPath('platform_capabilities.can_verify_reject', true);
        $me->assertJsonPath('platform_capabilities.can_manage_payment_methods', true);
        $me->assertJsonPath('platform_capabilities.can_view_seeders', true);

        $this->withToken($token)
            ->getJson('/api/v1/admin/platform-payments/overview')
            ->assertStatus(200)
            ->assertJsonStructure([
                'overview' => [
                    'pending_count',
                    'organization_pending_count',
                    'specialist_pending_count',
                    'rejected_count',
                    'resolution_required_count',
                    'pending_gateway_count',
                    'is_sandbox_gateway',
                    'gateway_environment',
                    'pending_expected_by_currency',
                    'verified_revenue_by_currency',
                    'sandbox_verified_revenue_by_currency',
                ],
                'permissions',
            ]);
    }

    public function test_unverified_email_does_not_receive_platform_route_or_capabilities(): void
    {
        config(['platform.roles.' . PlatformRole::PLATFORM_OWNER => ['unverified@tybuel.io']]);

        $user = User::factory()->create([
            'email'             => 'unverified@tybuel.io',
            'password'          => Hash::make('Secret123!'),
            'email_verified_at' => null,
            'status'            => 'registered',
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email'    => 'unverified@tybuel.io',
            'password' => 'Secret123!',
        ])->assertStatus(200);

        $this->assertNotSame('/platform', $login->json('next_route'));

        $me = $this->withToken($login->json('token'))
            ->getJson('/api/v1/auth/user')
            ->assertStatus(200);

        $this->assertNull($me->json('platform_capabilities'));
        $this->assertNotSame('/platform', $me->json('next_route'));

        $this->withToken($login->json('token'))
            ->getJson('/api/v1/admin/platform-payments/overview')
            ->assertStatus(403);
    }

    public function test_ordinary_business_and_specialist_login_journeys_remain_intact(): void
    {
        // 1. Ordinary business owner
        $salonType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $bizUser = User::factory()->create([
            'email'             => 'biz.owner@example.com',
            'password'          => Hash::make('Secret123!'),
            'email_verified_at' => now(),
            'status'            => 'active',
        ]);

        $org = Organization::create([
            'name'          => 'Ordinary Salon Org',
            'slug'          => 'ordinary-salon-org-' . Str::random(5),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => Organization::STATUS_ACTIVE,
            'owner_user_id' => $bizUser->id,
        ]);

        OrganizationMembership::create([
            'organization_id' => $org->id,
            'user_id'         => $bizUser->id,
            'role'            => OrganizationMembership::ROLE_OWNER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
            'accepted_at'     => now(),
        ]);

        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Ordinary Salon',
            'slug'             => 'ordinary-salon-' . Str::random(5),
            'status'           => 'active',
        ]);

        ProviderUser::factory()->owner()->create([
            'user_id'     => $bizUser->id,
            'provider_id' => $provider->id,
        ]);

        $bizLogin = $this->postJson('/api/v1/auth/login', [
            'email'    => 'biz.owner@example.com',
            'password' => 'Secret123!',
        ])->assertStatus(200);

        $bizLogin->assertJsonPath('account_type', 'user');
        $bizLogin->assertJsonPath('next_route', "/{$provider->slug}/dashboard");

        $bizMe = $this->withToken($bizLogin->json('token'))
            ->getJson('/api/v1/auth/user')
            ->assertStatus(200);
        $this->assertNull($bizMe->json('platform_capabilities'));

        // Ordinary business owner cannot access platform admin APIs
        $this->withToken($bizLogin->json('token'))
            ->getJson('/api/v1/admin/platform-payments/overview')
            ->assertStatus(403);

        // 2. Specialist login
        $specEmail = 'spec.journey@example.com';
        $specialist = Specialist::factory()->create(['email' => $specEmail]);
        SpecialistAccount::create([
            'id'                      => (string) Str::uuid(),
            'specialist_id'           => $specialist->id,
            'email'                   => $specEmail,
            'password'                => Hash::make('Secret123!'),
            'is_active'               => true,
            'onboarding_completed_at' => now(),
        ]);

        $specLogin = $this->postJson('/api/v1/auth/login', [
            'email'    => $specEmail,
            'password' => 'Secret123!',
        ])->assertStatus(200);

        $specLogin->assertJsonPath('account_type', 'specialist');
        $specLogin->assertJsonPath('next_route', '/specialist-portal');

        // Specialist cannot access platform admin APIs
        $this->withToken($specLogin->json('token'))
            ->getJson('/api/v1/admin/platform-payments/overview')
            ->assertStatus(403);
    }

    public function test_sandbox_gateway_settlements_are_segregated_from_verified_revenue(): void
    {
        config(['services.flutterwave.base_url' => 'https://developersandbox-api.flutterwave.com']);

        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'status'            => 'active',
        ]);
        $admin->platform_role = PlatformRole::PLATFORM_OWNER;

        $owner = User::factory()->create(['status' => 'active']);
        $org = Organization::create([
            'name'          => 'Sandbox Test Org',
            'slug'          => 'sbx-org-' . Str::random(5),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => Organization::STATUS_ACTIVE,
            'owner_user_id' => $owner->id,
        ]);

        $plan = Plan::where('slug', 'starter')->firstOrFail();
        $sub = Subscription::create([
            'organization_id' => $org->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now(),
            'renews_at'       => now()->addMonth(),
            'ends_at'         => now()->addMonth(),
        ]);

        $method = PlatformPaymentMethod::create([
            'name'              => 'MTN Manual',
            'type'              => 'mtn_manual_' . Str::random(4),
            'method_category'   => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL',
            'destination'       => '0770000099',
            'is_active'         => true,
        ]);

        $manualInvoice = Invoice::create([
            'subscription_id' => $sub->id,
            'invoice_number'  => 'INV-MAN-' . Str::random(5),
            'status'          => 'paid',
            'currency'        => 'UGX',
            'subtotal'        => 50000,
            'total'           => 50000,
            'paid_at'         => now(),
        ]);

        InvoicePayment::create([
            'invoice_id'                 => $manualInvoice->id,
            'platform_payment_method_id' => $method->id,
            'status'                     => InvoicePayment::STATUS_VERIFIED,
            'currency'                   => 'UGX',
            'amount'                     => 50000,
            'verified_amount'            => 50000,
            'payment_method'             => 'mtn_momo',
            'payment_gateway'            => null,
            'verified_at'                => now(),
        ]);

        $sandboxInvoice = Invoice::create([
            'subscription_id' => $sub->id,
            'invoice_number'  => 'INV-SBX-' . Str::random(5),
            'status'          => 'paid',
            'currency'        => 'UGX',
            'subtotal'        => 150000,
            'total'           => 150000,
            'paid_at'         => now(),
        ]);

        InvoicePayment::create([
            'invoice_id'      => $sandboxInvoice->id,
            'status'          => InvoicePayment::STATUS_VERIFIED,
            'currency'        => 'UGX',
            'amount'          => 150000,
            'verified_amount' => 150000,
            'payment_method'  => 'mobile_money',
            'payment_gateway' => 'flutterwave',
            'verified_at'     => now(),
        ]);

        Sanctum::actingAs($admin, ['*']);

        $res = $this->getJson('/api/v1/admin/platform-payments/overview')->assertStatus(200);

        $res->assertJsonPath('overview.is_sandbox_gateway', true);
        $res->assertJsonPath('overview.gateway_environment', 'sandbox');

        // Verified revenue excludes the 150,000 Sandbox gateway settlement
        $res->assertJsonPath('overview.verified_revenue_by_currency.0.currency', 'UGX');
        $res->assertJsonPath('overview.verified_revenue_by_currency.0.total', 50000);

        // Sandbox settlements are tracked in their own segregated array
        $res->assertJsonPath('overview.sandbox_verified_revenue_by_currency.0.currency', 'UGX');
        $res->assertJsonPath('overview.sandbox_verified_revenue_by_currency.0.total', 150000);
    }
}
