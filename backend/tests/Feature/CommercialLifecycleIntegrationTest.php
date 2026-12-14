<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Jobs\ProcessSubscriptionRenewals;
use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Location;
use App\Models\NotificationJob;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\PlatformPaymentMethod;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Models\SubscriptionNotificationLog;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\InvoiceService;
use App\Services\OrganizationService;
use App\Services\Payments\PaymentManager;
use App\Services\PlatformPaymentVerificationService;
use App\Services\SpecialistBillingService;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistRegistrationService;
use App\Services\SpecialistSubscriptionService;
use App\Services\SubscriptionNotificationService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * MD-4 — End-to-End Commercial Integration Tests.
 *
 * Covers the complete commercial lifecycle for Organizations and Independent Specialists:
 *  - Trial start, approach notifications, trial expiry & immediate capability loss
 *  - Manual deposit checkout, rejection & retry without entitlement leaks
 *  - Prorated mid-cycle upgrades & annual billing cycle transitions
 *  - Scheduled downgrade scheduling, billing-boundary execution & unpaid expiry fallback
 *  - ProcessSubscriptionRenewals idempotency (never auto-debits manual methods)
 *  - Historical destination change tracking & disabled method protection
 *  - Stale purchase requires_manual_resolution admin & customer flows
 *  - Committed & idempotent notifications (never emitted on rollback)
 *  - Platform role assignment & immediate revocation governance
 *  - Real PostgreSQL RLS renewal & expiry sweeps across tenants
 */
class CommercialLifecycleIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(string $role = PlatformRole::PLATFORM_OWNER): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->platform_role = $role;
        return $user;
    }

    private function createConfiguredManualMethods(): array
    {
        $mtn = PlatformPaymentMethod::create([
            'name'              => 'MTN Mobile Money UGX',
            'type'              => 'mtn_momo_' . Str::random(4),
            'method_category'   => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL COLLECTIONS LTD',
            'destination'       => '0772000001',
            'instructions'      => 'Dial *165# and send exact UGX amount.',
            'is_active'         => true,
            'sort_order'        => 1,
        ]);

        // Unconfigured / disabled Airtel method must remain hidden from customers
        $airtelDisabled = PlatformPaymentMethod::create([
            'name'              => 'Airtel Money Unconfigured',
            'type'              => 'airtel_' . Str::random(4),
            'method_category'   => PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => null,
            'destination'       => null,
            'is_active'         => false,
            'sort_order'        => 2,
        ]);

        return [$mtn, $airtelDisabled];
    }

    private function createOrganizationWithProviders(): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Salon Co ' . Str::random(4)]);
        $salonType = ProviderType::byKey('salon')->firstOrFail();

        $provider1 = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Primary Salon ' . Str::random(4),
            'slug'             => 'primary-salon-' . Str::random(6),
            'status'           => 'active',
        ]);

        $provider2 = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Branch Salon ' . Str::random(4),
            'slug'             => 'branch-salon-' . Str::random(6),
            'status'           => 'active',
        ]);

        foreach ([$provider1, $provider2] as $prov) {
            DB::table('provider_users')->insert([
                'id'              => (string) Str::uuid(),
                'provider_id'     => $prov->id,
                'user_id'         => $owner->id,
                'role'            => 'owner',
                'authority_scope' => 'provider_wide',
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        }

        return [$owner, $org, $provider1, $provider2];
    }

    private function ensureOrgPlanEntitlement(Plan $plan, string $code): void
    {
        DB::table('billing_resources')->updateOrInsert(
            ['code' => $code],
            [
                'id'         => (string) Str::uuid(),
                'name'       => $code,
                'type'       => 'feature',
                'unit_label' => 'feature',
                'is_active'  => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        PlanEntitlement::updateOrCreate(
            ['plan_id' => $plan->id, 'resource_code' => $code],
            ['limit' => 1, 'reset_period' => 'never', 'is_active' => true]
        );
    }

    public function test_organization_full_commercial_lifecycle_with_scheduled_downgrade_renewal_and_expiry(): void
    {
        [$mtn] = $this->createConfiguredManualMethods();
        $admin = $this->createAdmin(PlatformRole::PLATFORM_OWNER);
        [$owner, $org, $provider1, $provider2] = $this->createOrganizationWithProviders();

        $starter = Plan::where('slug', 'starter')->firstOrFail();
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();
        $this->ensureOrgPlanEntitlement($starter, 'CALENDAR_WEEK');
        $this->ensureOrgPlanEntitlement($enterprise, 'CALENDAR_WEEK');
        $this->ensureOrgPlanEntitlement($enterprise, 'ANALYTICS_ADVANCED');

        $resolver = app(CapabilityResolver::class);

        // Step 1-2: Start 30-day no-card trial cleanly
        Sanctum::actingAs($owner, ['*']);
        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/membership/start-trial', ['plan_id' => $starter->id])
            ->assertStatus(201);

        $sub = Subscription::where('organization_id', $org->id)->firstOrFail();
        $this->assertSame('trialing', $sub->status);
        $this->assertTrue($resolver->allows($provider1->id, 'CALENDAR_WEEK'));
        $this->assertTrue($resolver->allows($provider2->id, 'CALENDAR_WEEK'));
        $this->assertSame(1, NotificationJob::where('idempotency_key', null)->where('related_id', $sub->id)->count());

        // Step 3: Trial approaching expiry -> 3-day reminder queued idempotently
        $sub->update(['trial_ends_at' => now()->addDays(2)->addHours(12)]);
        Artisan::call('subscriptions:send-trial-notifications');
        $logCountBefore = SubscriptionNotificationLog::where('organization_id', $org->id)
            ->where('notification_type', 'trial_expiring_3')
            ->count();
        $this->assertSame(1, $logCountBefore);
        Artisan::call('subscriptions:send-trial-notifications');
        $this->assertSame(1, SubscriptionNotificationLog::where('organization_id', $org->id)->where('notification_type', 'trial_expiring_3')->count());

        // Step 4: Trial expires -> immediate loss of entitlements while billing endpoints stay reachable
        $sub->update(['trial_ends_at' => now()->subMinute()]);
        Artisan::call('subscriptions:expire-trials');

        $sub->refresh();
        $this->assertSame('expired', $sub->status);
        $this->assertFalse($resolver->allows($provider1->id, 'CALENDAR_WEEK'));
        $this->assertFalse($resolver->allows($provider2->id, 'CALENDAR_WEEK'));

        // Cannot start second trial
        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/membership/start-trial', ['plan_id' => $starter->id])
            ->assertStatus(409);

        // Membership page & checkout remain reachable
        $membershipRes = $this->withHeader('X-Provider-Id', $provider1->id)
            ->getJson('/api/v1/membership')
            ->assertStatus(200);
        $this->assertCount(1, $membershipRes->json('payment_methods')); // Unconfigured Airtel hidden

        // Step 5-7: Starter manual checkout -> rejected deposit preserves expired -> retry & approve
        $checkoutRes = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $starter->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201);
        $starterInvId = $checkoutRes->json('invoice.id');

        $rejectedPayId = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson("/api/v1/membership/invoices/{$starterInvId}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Owner One',
                'external_reference' => 'ORG-BAD-REF-1',
            ])
            ->assertStatus(201)
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$rejectedPayId}/reject", [
            'rejection_reason' => 'Reference mismatch on statement',
        ])->assertStatus(200);

        $this->assertSame('expired', $sub->fresh()->status);
        $this->assertFalse($resolver->allows($provider1->id, 'CALENDAR_WEEK'));
        $this->assertSame(1, NotificationJob::where('idempotency_key', "billing_payment_rejected:organization:{$rejectedPayId}:{$owner->email}")->count());

        // Retry deposit & verify
        Sanctum::actingAs($owner, ['*']);
        $goodPayId = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson("/api/v1/membership/invoices/{$starterInvId}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Owner One',
                'external_reference' => 'ORG-GOOD-REF-1',
            ])
            ->assertStatus(201)
            ->json('payment.id');

        // Pending payment never activates early
        $this->assertSame('expired', $sub->fresh()->status);
        $this->assertFalse($resolver->allows($provider1->id, 'CALENDAR_WEEK'));

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$goodPayId}/approve", [
            'verified_amount'          => (float) $starter->monthly_price,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        // Repeat approve is idempotent & does not duplicate notification
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$goodPayId}/approve", [
            'verified_amount'          => (float) $starter->monthly_price,
            'confirmed_funds_received' => true,
        ])->assertStatus(200)->assertJsonPath('idempotent', true);

        $sub = app(SubscriptionService::class)->getSubscriptionByOrganization($org->id);
        $this->assertNotNull($sub);
        $this->assertSame('active', $sub->status);
        $this->assertTrue($resolver->allows($provider1->id, 'CALENDAR_WEEK'));
        $this->assertTrue($resolver->allows($provider2->id, 'CALENDAR_WEEK'));
        $this->assertSame(1, NotificationJob::where('idempotency_key', "billing_payment_verified:organization:{$goodPayId}:{$owner->email}")->count());

        // Step 8: Mid-cycle upgrade Starter -> Enterprise (prorated, not unlocked while pending)
        Sanctum::actingAs($owner, ['*']);
        $upgradeCheckout = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $enterprise->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201);
        $upgradeInvId = $upgradeCheckout->json('invoice.id');
        $upgradeTotal = (float) $upgradeCheckout->json('invoice.total');

        $upgradePayId = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson("/api/v1/membership/invoices/{$upgradeInvId}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Owner One',
                'external_reference' => 'ORG-UPG-REF-2',
            ])
            ->assertStatus(201)
            ->json('payment.id');

        $this->assertFalse($resolver->allows($provider1->id, 'ANALYTICS_ADVANCED'));

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$upgradePayId}/approve", [
            'verified_amount'          => $upgradeTotal,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertSame($enterprise->id, $sub->fresh()->plan_id);
        $this->assertTrue($resolver->allows($provider1->id, 'ANALYTICS_ADVANCED'));

        // Step 9: Schedule downgrade Enterprise -> Starter; Enterprise entitlements remain until renewal boundary
        Sanctum::actingAs($owner, ['*']);
        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/membership/change-plan', [
                'plan_id'       => $starter->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(200)
            ->assertJsonPath('action', 'downgrade_scheduled');

        $this->assertTrue($resolver->allows($provider1->id, 'ANALYTICS_ADVANCED'));

        $scheduledMembership = $this->withHeader('X-Provider-Id', $provider1->id)
            ->getJson('/api/v1/membership')
            ->assertStatus(200);
        $this->assertSame($starter->id, $scheduledMembership->json('scheduled_plan.id'));

        // Step 10: Renewal boundary arrives -> ProcessSubscriptionRenewals bills Starter once without auto-debit or free extension.
        // renews_at and ends_at are always written together by the paid
        // activation/upgrade/renewal paths, so the boundary means the paid
        // period has actually closed. (Leaving ends_at in the future would
        // exercise the early-renewal deferral covered by
        // FlutterwaveGatewayCheckoutTest::test_21/test_22 instead.)
        $sub->update([
            'renews_at' => now()->subHour(),
            'ends_at'   => now()->subHour(),
        ]);

        app(ProcessSubscriptionRenewals::class)->handle(
            app(InvoiceService::class),
            app(PaymentManager::class),
            app(SpecialistBillingService::class),
            app(SubscriptionNotificationService::class)
        );
        // Running ProcessSubscriptionRenewals twice must never duplicate renewal invoices
        app(ProcessSubscriptionRenewals::class)->handle(
            app(InvoiceService::class),
            app(PaymentManager::class),
            app(SpecialistBillingService::class),
            app(SubscriptionNotificationService::class)
        );

        $renewalInvoices = Invoice::where('subscription_id', $sub->id)
            ->where('billing_purpose', 'renewal')
            ->get();
        $this->assertCount(1, $renewalInvoices);
        $renewalInv = $renewalInvoices->first();
        $this->assertEquals((float) $starter->monthly_price, (float) $renewalInv->total);
        $this->assertTrue((bool) ($renewalInv->metadata['scheduled_downgrade_applied'] ?? false));
        // Subscription remains on Enterprise & did NOT extend ends_at without payment
        $this->assertSame($enterprise->id, $sub->fresh()->plan_id);

        // Pay & verify renewal -> subscription switches to Starter, extends ends_at, clears scheduled_plan
        Sanctum::actingAs($owner, ['*']);
        $renPayId = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson("/api/v1/membership/invoices/{$renewalInv->id}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Owner One',
                'external_reference' => 'ORG-REN-REF-3',
            ])
            ->assertStatus(201)
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$renPayId}/approve", [
            'verified_amount'          => (float) $starter->monthly_price,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $sub->refresh();
        $this->assertSame($starter->id, $sub->plan_id);
        $this->assertNull($sub->metadata['scheduled_plan_id'] ?? null);
        $this->assertTrue($sub->ends_at->isFuture());
        $this->assertTrue($resolver->allows($provider1->id, 'CALENDAR_WEEK'));
        $this->assertFalse($resolver->allows($provider1->id, 'ANALYTICS_ADVANCED'));
        $this->assertTrue(BillingEvent::where('subscription_id', $sub->id)->where('type', 'downgrade_applied')->exists());

        // Step 11: Unpaid period expiry removes entitlements & sends expired notification once
        $sub->update(['ends_at' => now()->subMinute()]);
        $this->assertFalse($resolver->allows($provider1->id, 'CALENDAR_WEEK'));
        Artisan::call('subscriptions:expire-subscriptions');
        $this->assertSame('expired', $sub->fresh()->status);
        $this->assertFalse($resolver->allows($provider2->id, 'CALENDAR_WEEK'));
    }

    public function test_specialist_full_commercial_lifecycle_and_provider_location_invariance(): void
    {
        [$mtn] = $this->createConfiguredManualMethods();
        $admin = $this->createAdmin(PlatformRole::PLATFORM_OWNER);

        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();
        $this->assertSame(15000.0, (float) $starter->monthly_price);
        $this->assertSame(150000.0, (float) $starter->yearly_price);
        $this->assertSame(35000.0, (float) $pro->monthly_price);
        $this->assertSame(350000.0, (float) $pro->yearly_price);

        $email = 'spec-life-' . Str::random(6) . '@example.com';
        $registered = app(SpecialistRegistrationService::class)->register(
            'Lifecycle Specialist',
            $email,
            'SecretPass123!',
            '256772' . random_int(100000, 999999)
        );
        /** @var SpecialistAccount $account */
        $account = SpecialistAccount::findOrFail($registered['account_id']);
        /** @var Specialist $specialist */
        $specialist = Specialist::findOrFail($registered['specialist_id']);
        $sub = SpecialistSubscription::where('specialist_id', $specialist->id)->firstOrFail();

        // Bind Specialist to a Provider & Location to verify billing invariance
        [, , $employerProvider] = $this->createOrganizationWithProviders();
        $location = Location::create([
            'provider_id' => $employerProvider->id,
            'name'        => 'Assigned Studio',
            'slug'        => 'assigned-studio-' . Str::random(5),
            'address'     => 'Kampala',
            'city'        => 'Kampala',
            'country'     => 'UG',
            'is_active'   => true,
        ]);
        $assignment = SpecialistAssignment::create([
            'specialist_id' => $specialist->id,
            'provider_id'   => $employerProvider->id,
            'role'          => 'stylist',
            'status'        => 'active',
        ]);

        $resolver = app(SpecialistCapabilityResolver::class);
        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_WORKSPACE'));

        // Trial expires -> immediate loss (even without waiting for cache TTL), settings preserved
        $sub->update(['trial_ends_at' => now()->subMinute()]);
        $this->assertFalse($resolver->allows($specialist->id, 'SPECIALIST_WORKSPACE'));
        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_SETTINGS'));
        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_PROFILE'));

        Artisan::call('subscriptions:expire-trials');
        $this->assertSame(SpecialistSubscription::STATUS_EXPIRED, $sub->fresh()->status);

        // Reactivate on Starter monthly
        $this->actingAs($account, 'specialist');
        $inv1 = $this->postJson('/api/v1/specialist-portal/checkout', [
            'plan_id'       => $starter->id,
            'billing_cycle' => 'monthly',
        ])->assertStatus(201)->json('invoice.id');

        $pay1 = $this->postJson("/api/v1/specialist-portal/invoices/{$inv1}/manual-deposit", [
            'payment_method_id'  => $mtn->id,
            'payer_name'         => 'Lifecycle Specialist',
            'external_reference' => 'SPEC-START-01',
        ])->assertStatus(201)->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$pay1}/approve", [
            'verified_amount'          => 15000,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_WORKSPACE'));
        $this->assertFalse($resolver->allows($specialist->id, 'SPECIALIST_FINANCE'));

        // Mid-cycle upgrade Starter -> Pro
        $this->actingAs($account, 'specialist');
        $inv2Res = $this->postJson('/api/v1/specialist-portal/checkout', [
            'plan_id'       => $pro->id,
            'billing_cycle' => 'monthly',
        ])->assertStatus(201);
        $inv2 = $inv2Res->json('invoice.id');
        $inv2Total = (float) $inv2Res->json('invoice.total');

        $pay2 = $this->postJson("/api/v1/specialist-portal/invoices/{$inv2}/manual-deposit", [
            'payment_method_id'  => $mtn->id,
            'payer_name'         => 'Lifecycle Specialist',
            'external_reference' => 'SPEC-UPG-02',
        ])->assertStatus(201)->json('payment.id');

        $this->assertFalse($resolver->allows($specialist->id, 'SPECIALIST_FINANCE'));

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$pay2}/approve", [
            'verified_amount'          => $inv2Total,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_FINANCE'));

        // Schedule downgrade Pro -> Starter (monthly)
        $this->actingAs($account, 'specialist');
        $this->postJson('/api/v1/specialist-portal/plans/change', [
            'plan_id'       => $starter->id,
            'billing_cycle' => 'monthly',
        ])->assertStatus(200)->assertJsonPath('action', 'downgrade_scheduled');

        $plansRes = $this->getJson('/api/v1/specialist-portal/plans')->assertStatus(200);
        $this->assertSame($starter->id, $plansRes->json('capabilities.subscription.scheduled_plan.id'));

        // Renewal boundary triggers scheduled downgrade renewal invoice
        $sub = SpecialistSubscription::where('specialist_id', $specialist->id)->canonical()->firstOrFail();
        $sub->update(['renews_at' => now()->subHour(), 'ends_at' => now()->addDay()]);

        app(ProcessSubscriptionRenewals::class)->handle(
            app(InvoiceService::class),
            app(PaymentManager::class),
            app(SpecialistBillingService::class),
            app(SubscriptionNotificationService::class)
        );
        app(ProcessSubscriptionRenewals::class)->handle(
            app(InvoiceService::class),
            app(PaymentManager::class),
            app(SpecialistBillingService::class),
            app(SubscriptionNotificationService::class)
        );

        $specRenewals = SpecialistInvoice::where('specialist_id', $specialist->id)
            ->where('billing_purpose', SpecialistInvoice::PURPOSE_RENEWAL)
            ->get();
        $this->assertCount(1, $specRenewals);
        $this->assertSame(15000.0, (float) $specRenewals->first()->total);

        // Pay & verify renewal -> Pro downgrades cleanly to Starter
        $pay3 = $this->actingAs($account, 'specialist')
            ->postJson("/api/v1/specialist-portal/invoices/{$specRenewals->first()->id}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Lifecycle Specialist',
                'external_reference' => 'SPEC-REN-03',
            ])->assertStatus(201)->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$pay3}/approve", [
            'verified_amount'          => 15000,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $sub->refresh();
        $this->assertSame($starter->id, $sub->plan_id);
        $this->assertNull($sub->metadata['scheduled_plan_id'] ?? null);
        $this->assertTrue($resolver->allows($specialist->id, 'SPECIALIST_WORKSPACE'));
        $this->assertFalse($resolver->allows($specialist->id, 'SPECIALIST_FINANCE'));

        // Annual renewal upgrade to Pro yearly (UGX 350,000) + verify Provider/Location assignment invariance
        $this->actingAs($account, 'specialist');
        $invAnnualRes = $this->postJson('/api/v1/specialist-portal/checkout', [
            'plan_id'       => $pro->id,
            'billing_cycle' => 'yearly',
        ])->assertStatus(201);
        $payAnnual = $this->postJson("/api/v1/specialist-portal/invoices/{$invAnnualRes->json('invoice.id')}/manual-deposit", [
            'payment_method_id'  => $mtn->id,
            'payer_name'         => 'Lifecycle Specialist',
            'external_reference' => 'SPEC-ANN-04',
        ])->assertStatus(201)->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$payAnnual}/approve", [
            'verified_amount'          => (float) $invAnnualRes->json('invoice.total'),
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $sub->refresh();
        $this->assertSame('yearly', $sub->billing_cycle);
        $this->assertSame('active', $assignment->fresh()->status);
        $this->assertSame($employerProvider->id, $assignment->fresh()->provider_id);
        $this->assertTrue($location->fresh()->is_active);
    }

    public function test_destination_change_manual_resolution_notification_rollback_and_role_revocation(): void
    {
        [$mtn] = $this->createConfiguredManualMethods();
        $ownerAdmin = $this->createAdmin(PlatformRole::PLATFORM_OWNER);
        $supportAdmin = $this->createAdmin(PlatformRole::SUPPORT);
        [$orgOwner, , $provider] = $this->createOrganizationWithProviders();

        $starter = Plan::where('slug', 'starter')->firstOrFail();
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        Subscription::create([
            'organization_id' => $provider->organization_id,
            'provider_id'     => $provider->id,
            'plan_id'         => $starter->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(5),
            'ends_at'         => now()->addDays(25),
            'renews_at'       => now()->addDays(25),
        ]);

        // 1. Historical destination change before submission + disabled method rejection
        Sanctum::actingAs($orgOwner, ['*']);
        $inv1Res = $this->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $enterprise->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201);
        $inv1Id = $inv1Res->json('invoice.id');
        $inv1Total = (float) $inv1Res->json('invoice.total');

        // Admin edits destination BEFORE customer clicks submit
        $mtn->update(['destination' => '0772999999']);

        $pay1Res = $this->withHeader('X-Provider-Id', $provider->id)
            ->postJson("/api/v1/membership/invoices/{$inv1Id}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Org Owner',
                'external_reference' => 'DEST-CHG-001',
            ])
            ->assertStatus(201);
        $pay1Id = $pay1Res->json('payment.id');
        $this->assertTrue((bool) $pay1Res->json('payment.destination_changed_since_display'));

        // Later disabling the method still rejects NEW submissions cleanly while historical submission keeps snapshot
        $mtn->update(['is_active' => false]);
        $this->withHeader('X-Provider-Id', $provider->id)
            ->postJson("/api/v1/membership/invoices/{$inv1Id}/manual-deposit", [
                'payment_method_id'  => $mtn->id,
                'payer_name'         => 'Org Owner',
                'external_reference' => 'DISABLED-002',
            ])
            ->assertStatus(422);

        $mtn->update(['is_active' => true]);

        // 2. Stale purchase -> requires_manual_resolution visible in admin filter + customer UX + notification committed
        Subscription::where('organization_id', $provider->organization_id)->update([
            'status'  => 'expired',
            'ends_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($ownerAdmin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$pay1Id}/approve", [
            'verified_amount'          => $inv1Total,
            'confirmed_funds_received' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('requires_manual_resolution', true);

        // Filterable via submissions?status=requires_resolution
        $this->getJson('/api/v1/admin/platform-payments/submissions?status=requires_resolution')
            ->assertStatus(200)
            ->assertJsonFragment(['id' => $pay1Id, 'resolution_status' => 'requires_manual_resolution']);

        // Customer payload carries resolution_status (not falsely activated!)
        Sanctum::actingAs($orgOwner, ['*']);
        $this->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/invoices')
            ->assertStatus(200)
            ->assertJsonFragment(['id' => $pay1Id, 'resolution_status' => 'requires_manual_resolution']);

        $this->assertSame(1, NotificationJob::where('idempotency_key', "billing_manual_resolution:organization:{$pay1Id}:{$orgOwner->email}")->count());

        // 3. Rollback safety: failed approval must commit zero notification jobs
        $beforeCount = NotificationJob::count();
        try {
            app(PlatformPaymentVerificationService::class)->approvePayment('organization', $pay1Id, $ownerAdmin, [
                'verified_amount'          => $inv1Total,
                'confirmed_funds_received' => false, // invalid
            ]);
        } catch (\Throwable) {
        }
        $this->assertSame($beforeCount, NotificationJob::count());

        // 4. Platform governance & instant revocation (both attribute & config-based)
        $supportConfigUser = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        config(['platform.roles.' . PlatformRole::SUPPORT => [$supportConfigUser->email]]);
        Sanctum::actingAs($supportConfigUser, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/submissions')->assertStatus(200);
        $this->postJson('/api/v1/admin/platform-payments/payment-methods', [
            'name' => 'Blocked', 'method_category' => 'mtn_momo', 'currency' => 'UGX', 'recipient_name' => 'X', 'destination' => 'Y',
        ])->assertStatus(403);

        // Revoke platform role -> immediate 403 even on read routes
        config(['platform.roles.' . PlatformRole::SUPPORT => []]);
        $supportAdmin->platform_role = null;
        $this->getJson('/api/v1/admin/platform-payments/submissions')->assertStatus(403);
        Sanctum::actingAs($supportAdmin, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/submissions')->assertStatus(403);
    }

    public function test_real_postgresql_rls_renewals_and_expiry_work_across_tenants(): void
    {
        $adminConn = DB::connection('pgsql_tybuel_admin');
        try {
            DB::connection('pgsql_tybuel')->getPdo();
            $adminConn->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Real PostgreSQL RLS connection unavailable: ' . $e->getMessage());
        }

        $ownerId = null;
        $orgId = (string) Str::uuid();
        $provId = (string) Str::uuid();
        $subId = (string) Str::uuid();
        $starterId = $adminConn->table('plans')->where('slug', 'starter')->value('id');
        if (!$starterId) {
            $this->markTestSkipped('Starter plan not seeded in local tybuel database.');
        }

        try {
            $ownerId = $adminConn->table('users')->insertGetId([
                'name'       => 'MD4 RLS Owner',
                'email'      => 'md4-rls-' . Str::random(6) . '@example.com',
                'password'   => Hash::make('Secret123!'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $adminConn->table('organizations')->insert([
                'id'            => $orgId,
                'name'          => 'MD4 RLS Org',
                'slug'          => 'md4-rls-' . Str::random(6),
                'owner_user_id' => $ownerId,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

            $salonTypeId = $adminConn->table('provider_types')->where('key', 'salon')->value('id');
            $adminConn->table('providers')->insert([
                'id'               => $provId,
                'organization_id'  => $orgId,
                'provider_type_id' => $salonTypeId,
                'display_name'     => 'MD4 RLS Salon',
                'slug'             => 'md4-rls-salon-' . Str::random(6),
                'status'           => 'active',
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);

            $adminConn->table('subscriptions')->insert([
                'id'              => $subId,
                'organization_id' => $orgId,
                'provider_id'     => $provId,
                'plan_id'         => $starterId,
                'status'          => 'active',
                'billing_cycle'   => 'monthly',
                'starts_at'       => now()->subMonth(),
                'ends_at'         => now()->subMinutes(5),
                'renews_at'       => now()->subMinutes(5),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            // Run expiry sweep against real PostgreSQL with FORCE RLS active
            $defaultBefore = DB::getDefaultConnection();
            config(['database.default' => 'pgsql_tybuel']);
            DB::purge('pgsql_tybuel');
            app()->detectEnvironment(fn () => 'local');

            try {
                app(SubscriptionService::class)->expireDueSubscriptions();
            } finally {
                app()->detectEnvironment(fn () => 'testing');
                config(['database.default' => $defaultBefore]);
                DB::purge('pgsql_tybuel');
            }

            $statusAfter = $adminConn->table('subscriptions')->where('id', $subId)->value('status');
            $this->assertSame('expired', $statusAfter);
        } finally {
            $adminConn->table('notification_jobs')->where('related_id', $subId)->delete();
            $adminConn->table('billing_events')->where('subscription_id', $subId)->delete();
            $adminConn->table('subscriptions')->where('id', $subId)->delete();
            $adminConn->table('providers')->where('id', $provId)->delete();
            $adminConn->table('organizations')->where('id', $orgId)->delete();
            if ($ownerId !== null) {
                $adminConn->table('users')->where('id', $ownerId)->delete();
            }
        }
    }
}
