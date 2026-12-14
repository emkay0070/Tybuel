<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use App\Models\SpecialistTrial;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\InvoiceService;
use App\Services\OrganizationService;
use App\Services\PlatformPaymentVerificationService;
use App\Services\SpecialistBillingService;
use App\Services\SpecialistCapabilityResolver;
use App\Services\SpecialistRegistrationService;
use App\Services\SpecialistSubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * MD-3 — Platform Payment Administration, Unified Queue, Atomic Settlement & Governance Tests.
 */
class PlatformPaymentAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(string $role = PlatformRole::PLATFORM_OWNER): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->platform_role = $role;
        return $user;
    }

    private function createMethod(string $category = PlatformPaymentMethod::CATEGORY_MTN_MOMO, array $overrides = []): PlatformPaymentMethod
    {
        return PlatformPaymentMethod::create(array_merge([
            'name'              => $category === PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY ? 'Airtel Money' : 'MTN Mobile Money',
            'type'              => $category . '_' . Str::random(5),
            'method_category'   => $category,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL COLLECTIONS LTD',
            'destination'       => 'DEST-' . strtoupper(Str::random(6)),
            'instructions'      => 'Deposit exact amount and keep receipt ID.',
            'is_active'         => true,
            'sort_order'        => 1,
        ], $overrides));
    }

    private function createOrgWithSub(string $planSlug = 'starter', string $status = 'active'): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(4)]);
        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Salon ' . Str::random(4),
            'slug'             => 'salon-' . Str::random(6),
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

        $plan = Plan::where('slug', $planSlug)->firstOrFail();
        $sub = Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'status'          => $status,
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(15),
            'trial_ends_at'   => $status === 'trialing' ? now()->addDays(15) : null,
            'renews_at'       => $status === 'active' ? now()->addDays(15) : null,
            'ends_at'         => $status === 'active' ? now()->addDays(15) : ($status === 'expired' ? now()->subDay() : null),
        ]);

        return [$owner, $org, $provider, $sub, $plan];
    }

    private function createSpecialist(string $subStatus = 'none', ?string $planSlug = 'specialist-starter'): array
    {
        $email = 'spec-md3-' . Str::random(6) . '@example.com';
        $specialist = Specialist::factory()->create(['email' => $email]);
        $account = SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('Secret123!'),
            'is_active'     => true,
        ]);

        $sub = null;
        if ($subStatus !== 'none') {
            $plan = Plan::where('slug', $planSlug)->firstOrFail();
            $sub = SpecialistSubscription::factory()->create([
                'specialist_id' => $specialist->id,
                'plan_id'       => $plan->id,
                'status'        => $subStatus,
                'billing_cycle' => 'monthly',
                'starts_at'     => now()->subDays(15),
                'trial_ends_at' => $subStatus === 'trialing' ? now()->addDays(15) : ($subStatus === 'expired' ? now()->subDays(2) : null),
                'renews_at'     => $subStatus === 'active' ? now()->addDays(15) : null,
                'ends_at'       => $subStatus === 'active' ? now()->addDays(15) : ($subStatus === 'expired' ? now()->subDay() : null),
            ]);
        }

        return [$account, $specialist, $sub];
    }

    public function test_governance_permissions_enforce_review_vs_verify_and_block_customers(): void
    {
        Storage::fake('local');
        $method = $this->createMethod();
        [$account] = $this->createSpecialist('none');
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();

        $checkout = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->assertStatus(201);
        $invId = $checkout->json('invoice.id');

        $submit = $this->actingAs($account, 'specialist')
            ->post('/api/v1/specialist-portal/invoices/' . $invId . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Spec Self',
                'external_reference' => 'SELF-AUTH-01',
                'proof'              => UploadedFile::fake()->image('slip.jpg'),
            ])
            ->assertStatus(201);
        $paymentId = $submit->json('payment.id');

        // Specialist & ordinary Org owner CANNOT view admin queue, proof, approve, or manage methods
        Sanctum::actingAs($account, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/submissions')
            ->assertStatus(403);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$paymentId}/approve", [
                'verified_amount' => 15000, 'confirmed_funds_received' => true,
            ])
            ->assertStatus(403);

        [$orgOwner] = $this->createOrgWithSub();
        Sanctum::actingAs($orgOwner, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/overview')->assertStatus(403);
        $this->get("/api/v1/admin/platform-payments/proofs/specialist/{$paymentId}")->assertStatus(403);

        // SUPPORT has invoices_view ONLY: can inspect queue, detail & proof, CANNOT approve/reject or manage methods
        $support = $this->makeAdmin(PlatformRole::SUPPORT);
        Sanctum::actingAs($support, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/overview')->assertStatus(200);
        $this->getJson('/api/v1/admin/platform-payments/submissions')->assertStatus(200);
        $this->getJson("/api/v1/admin/platform-payments/submissions/specialist/{$paymentId}")->assertStatus(200);
        $this->get("/api/v1/admin/platform-payments/proofs/specialist/{$paymentId}")->assertStatus(200);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$paymentId}/approve", [
            'verified_amount' => 15000, 'confirmed_funds_received' => true,
        ])->assertStatus(403);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$paymentId}/reject", [
            'rejection_reason' => 'Not authorized',
        ])->assertStatus(403);
        $this->postJson('/api/v1/admin/platform-payments/payment-methods', [
            'name' => 'Blocked', 'type' => 'blocked_1', 'method_category' => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
        ])->assertStatus(403);

        // PLATFORM_OWNER can create/update methods + verify
        $ownerAdmin = $this->makeAdmin(PlatformRole::PLATFORM_OWNER);
        Sanctum::actingAs($ownerAdmin, ['*']);
        $created = $this->postJson('/api/v1/admin/platform-payments/payment-methods', [
            'name'            => 'Bank Deposit Method',
            'type'            => 'bank_std_' . Str::random(4),
            'method_category' => PlatformPaymentMethod::CATEGORY_BANK_DEPOSIT,
            'recipient_name'  => 'TYBUEL LTD',
            'destination'     => 'ACC-9001',
            'is_active'       => true,
        ])->assertStatus(201);
        $methodId = $created->json('payment_method.id');
        $this->putJson("/api/v1/admin/platform-payments/payment-methods/{$methodId}", [
            'is_active' => false,
        ])->assertStatus(200);

        $this->assertTrue(PlatformPaymentAuditLog::where('action', PlatformPaymentAuditLog::ACTION_METHOD_CREATED)->exists());
        $this->assertTrue(PlatformPaymentAuditLog::where('action', PlatformPaymentAuditLog::ACTION_METHOD_STATUS_CHANGED)->exists());
    }

    public function test_organization_prorated_upgrade_trial_conversion_reactivation_and_rejection(): void
    {
        $method = $this->createMethod();
        $starter = Plan::where('slug', 'starter')->firstOrFail();
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();
        PlanEntitlement::firstOrCreate(
            ['plan_id' => $enterprise->id, 'resource_code' => 'INTELLIGENCE_AI'],
            ['limit' => 1, 'is_active' => true]
        );

        // 1. Prorated upgrade preserves period end date & only activates on verified approval
        [$owner, $org, $provider, $sub] = $this->createOrgWithSub('starter', 'active');
        $originalEndsAt = $sub->ends_at->toIso8601String();

        $checkout = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $enterprise->id, 'billing_cycle' => 'monthly'])
            ->assertStatus(201);
        $invId = $checkout->json('invoice.id');
        $payable = (float) $checkout->json('invoice.total');

        $deposit = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson("/api/v1/membership/invoices/{$invId}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Org Finance',
                'external_reference' => 'ORG-UPG-101',
            ])
            ->assertStatus(201);
        $paymentId = $deposit->json('payment.id');

        $this->assertFalse(app(CapabilityResolver::class)->allows($provider->id, 'INTELLIGENCE_AI'));

        $admin = $this->makeAdmin(PlatformRole::PLATFORM_OWNER);
        Sanctum::actingAs($admin, ['*']);

        // Rejecting an unrelated submission first verifies rejection preserves entitlements
        [$owner2, , $provider2, $sub2] = $this->createOrgWithSub('starter', 'active');
        $inv2 = $this->actingAs($owner2, 'sanctum')
            ->withHeader('X-Provider-Id', $provider2->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $enterprise->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $pay2 = $this->actingAs($owner2, 'sanctum')
            ->withHeader('X-Provider-Id', $provider2->id)
            ->postJson("/api/v1/membership/invoices/{$inv2}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Org 2',
                'external_reference' => 'ORG-REJ-102',
            ])
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$pay2}/reject", [
            'rejection_reason' => 'Reference not present on statement',
        ])->assertStatus(200);

        $this->assertSame('active', $sub2->fresh()->status);
        $this->assertSame($starter->id, $sub2->fresh()->plan_id);

        // Released reference from rejection is usable later
        $this->assertFalse(
            PlatformPaymentReference::where('normalized_reference', 'ORGREJ102')
                ->where('claim_state', PlatformPaymentReference::STATE_SETTLED)
                ->exists()
        );

        // Approve Org 1 prorated upgrade
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$paymentId}/approve", [
            'verified_amount'          => $payable,
            'confirmed_funds_received' => true,
            'verification_notes'       => 'Matched MTN statement',
        ])
            ->assertStatus(200)
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('requires_manual_resolution', false);

        $freshSub = $sub->fresh();
        $this->assertSame($enterprise->id, $freshSub->plan_id);
        $this->assertSame('active', $freshSub->status);
        $this->assertSame($originalEndsAt, $freshSub->ends_at->toIso8601String());
        $this->assertTrue(app(CapabilityResolver::class)->allows($provider->id, 'INTELLIGENCE_AI'));

        // Duplicate approval is idempotent and does not double-extend
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$paymentId}/approve", [
            'verified_amount'          => $payable,
            'confirmed_funds_received' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('idempotent', true);
        $this->assertSame($originalEndsAt, $sub->fresh()->ends_at->toIso8601String());

        // Rejecting an already verified payment is blocked (409)
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$paymentId}/reject", [
            'rejection_reason' => 'Attempt reverse',
        ])->assertStatus(409);

        // 2. Trial conversion & Expired Organization reactivation
        [$trialOwner, , $trialProvider, $trialSub] = $this->createOrgWithSub('starter', 'trialing');
        $trialInv = $this->actingAs($trialOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $trialProvider->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $enterprise->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $trialPay = $this->actingAs($trialOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $trialProvider->id)
            ->postJson("/api/v1/membership/invoices/{$trialInv}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Trial Owner',
                'external_reference' => 'ORG-TRIAL-103',
            ])
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$trialPay}/approve", [
            'verified_amount'          => (float) Invoice::findOrFail($trialInv)->total,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);
        $this->assertSame('active', $trialSub->fresh()->status);
        $this->assertSame($enterprise->id, $trialSub->fresh()->plan_id);

        // Expired Organization reactivation
        [$expOwner, $expOrg, $expProvider] = $this->createOrgWithSub('starter', 'expired');
        $expInv = $this->actingAs($expOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $expProvider->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $expPay = $this->actingAs($expOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $expProvider->id)
            ->postJson("/api/v1/membership/invoices/{$expInv}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Expired Owner',
                'external_reference' => 'ORG-EXP-104',
            ])
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$expPay}/approve", [
            'verified_amount'          => (float) $starter->monthly_price,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertTrue(Subscription::where('organization_id', $expOrg->id)->where('status', 'active')->exists());
    }

    public function test_specialist_starter_pro_upgrade_rejection_expired_and_destination_snapshot_preservation(): void
    {
        $method = $this->createMethod(PlatformPaymentMethod::CATEGORY_MTN_MOMO, [
            'recipient_name' => 'ORIGINAL RECIPIENT',
            'destination'    => '0770000001',
        ]);
        $admin = $this->makeAdmin(PlatformRole::PLATFORM_OWNER);
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();
        $resolver = app(SpecialistCapabilityResolver::class);

        // 1. Registered (consumed trial + expired) Specialist purchases Starter UGX 15,000
        $reg = app(SpecialistRegistrationService::class)->register('Spec Reactivate', 'spec-re-' . Str::random(5) . '@example.com', 'Secret123!');
        $specId = $reg['specialist_id'];
        $account = SpecialistAccount::findOrFail($reg['account_id']);
        SpecialistSubscription::where('specialist_id', $specId)->update([
            'status'        => SpecialistSubscription::STATUS_EXPIRED,
            'trial_ends_at' => now()->subDay(),
            'ends_at'       => now()->subDay(),
        ]);
        $resolver->clearCache($specId);

        $invStarter = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->assertStatus(201);
        $payStarter = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $invStarter->json('invoice.id') . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Spec One',
                'external_reference' => 'SPEC-START-01',
            ])
            ->assertStatus(201);

        // Edit & disable the collection method AFTER submission: snapshot must stay preserved & review still succeeds
        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/v1/admin/platform-payments/payment-methods/{$method->id}", [
            'recipient_name' => 'NEW RECIPIENT',
            'destination'    => '0789999999',
            'is_active'      => false,
        ])->assertStatus(200);

        $detail = $this->getJson('/api/v1/admin/platform-payments/submissions/specialist/' . $payStarter->json('payment.id'))
            ->assertStatus(200);
        $this->assertSame('ORIGINAL RECIPIENT', $detail->json('payment.recipient_name_snapshot'));
        $this->assertSame('0770000001', $detail->json('payment.destination_snapshot'));

        $this->postJson('/api/v1/admin/platform-payments/submissions/specialist/' . $payStarter->json('payment.id') . '/approve', [
            'verified_amount'          => 15000,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertTrue($resolver->allows($specId, 'SPECIALIST_WORKSPACE'));
        $this->assertFalse($resolver->allows($specId, 'SPECIALIST_CAREER'));
        $this->assertSame(1, SpecialistTrial::where('specialist_id', $specId)->count());

        // Re-enable another method for Pro upgrade
        $method2 = $this->createMethod(PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY);
        $invPro = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $pro->id, 'billing_cycle' => 'monthly'])
            ->assertStatus(201);
        $payPro = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $invPro->json('invoice.id') . '/manual-deposit', [
                'payment_method_id'  => $method2->id,
                'payer_name'         => 'Spec One',
                'external_reference' => 'SPEC-PRO-02',
            ])
            ->assertStatus(201);

        // Pro capabilities STILL locked before approval
        $this->assertFalse($resolver->allows($specId, 'SPECIALIST_CAREER'));

        // Approve Pro upgrade -> Pro capabilities unlock immediately
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/v1/admin/platform-payments/submissions/specialist/' . $payPro->json('payment.id') . '/approve', [
            'verified_amount'          => (float) $invPro->json('invoice.total'),
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertTrue($resolver->allows($specId, 'SPECIALIST_CAREER'));
        $this->assertSame(1, SpecialistTrial::where('specialist_id', $specId)->count());
    }

    public function test_financial_integrity_amount_mismatch_cross_domain_reuse_rollback_stale_and_legacy_checks(): void
    {
        $method = $this->createMethod();
        $admin = $this->makeAdmin(PlatformRole::PLATFORM_OWNER);
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();

        [$specAccount, $spec] = $this->createSpecialist('active', 'specialist-starter');
        $inv = $this->actingAs($specAccount, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $pro->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $payable = (float) SpecialistInvoice::findOrFail($inv)->total;

        $pay = $this->actingAs($specAccount, 'specialist')
            ->postJson("/api/v1/specialist-portal/invoices/{$inv}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Spec Integrity',
                'external_reference' => 'INT-UNIQUE-001',
            ])
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);

        // 1. Incorrect verified amount rejected (422)
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$pay}/approve", [
            'verified_amount'          => $payable - 100,
            'confirmed_funds_received' => true,
        ])->assertStatus(422);

        // 2. Rollback test: force SpecialistSubscriptionService::activatePaidPlan to throw during approval
        $failingSubService = new class(app(SpecialistCapabilityResolver::class)) extends SpecialistSubscriptionService {
            public function activatePaidPlan(
                Specialist $specialist,
                Plan $plan,
                string $billingCycle = 'monthly',
                string $billingPurpose = 'initial_paid',
                bool $isProratedSameCycle = false,
                ?string $connection = null
            ): SpecialistSubscription {
                throw new \RuntimeException('Simulated activation failure');
            }
        };
        $this->app->instance(SpecialistSubscriptionService::class, $failingSubService);

        $threw = false;
        try {
            app(PlatformPaymentVerificationService::class)->approvePayment('specialist', $pay, $admin, [
                'verified_amount'          => $payable,
                'confirmed_funds_received' => true,
            ]);
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        // Payment, invoice, AND shared reference must ALL remain unsettled (rolled back atomically!)
        $this->assertSame(SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION, SpecialistInvoicePayment::findOrFail($pay)->status);
        $this->assertSame(SpecialistInvoice::STATUS_PENDING_VERIFICATION, SpecialistInvoice::findOrFail($inv)->status);
        $this->assertSame(
            PlatformPaymentReference::STATE_PENDING_VERIFICATION,
            PlatformPaymentReference::where('payment_id', $pay)->firstOrFail()->claim_state
        );

        // Restore real SpecialistSubscriptionService and approve
        $this->app->forgetInstance(SpecialistSubscriptionService::class);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$pay}/approve", [
            'verified_amount'          => $payable,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        // 3. Legacy verification path (confirmCashPayment) CANNOT reuse settled reference INT-UNIQUE-001
        [$orgOwner, , $provider] = $this->createOrgWithSub('starter', 'active');
        $ent = Plan::where('slug', 'enterprise')->firstOrFail();
        $orgInv = $this->actingAs($orgOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $ent->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        InvoicePayment::create([
            'invoice_id'                 => $orgInv,
            'platform_payment_method_id' => $method->id,
            'status'                     => 'pending',
            'currency'                   => 'UGX',
            'amount'                     => Invoice::findOrFail($orgInv)->total,
            'payment_method'             => 'cash',
        ]);

        $conflictThrew = false;
        try {
            app(InvoiceService::class)->confirmCashPayment($orgInv, [
                'confirmed_by' => $admin->id,
                'reference'    => 'int-unique-001',
            ]);
        } catch (ConflictHttpException) {
            $conflictThrew = true;
        }
        $this->assertTrue($conflictThrew, 'Legacy confirmCashPayment must not bypass shared settlement reference registry.');

        // 4. Stale purchase protection: prorated upgrade whose base sub expired before verification moves cleanly to manual resolution
        [$staleSpecAcc, $staleSpec, $staleSub] = $this->createSpecialist('active', 'specialist-starter');
        $staleInv = $this->actingAs($staleSpecAcc, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $pro->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $stalePayTotal = (float) SpecialistInvoice::findOrFail($staleInv)->total;
        $stalePayId = $this->actingAs($staleSpecAcc, 'specialist')
            ->postJson("/api/v1/specialist-portal/invoices/{$staleInv}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Stale Spec',
                'external_reference' => 'STALE-SPEC-002',
            ])
            ->json('payment.id');

        // Expire the underlying Starter subscription while payment sits pending
        $staleSub->update(['status' => SpecialistSubscription::STATUS_EXPIRED, 'ends_at' => now()->subDay()]);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/specialist/{$stalePayId}/approve", [
            'verified_amount'          => $stalePayTotal,
            'confirmed_funds_received' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('requires_manual_resolution', true);

        // Funds confirmed received & audit logged, but expired subscription was NOT blindly turned into prorated Pro
        $this->assertSame(SpecialistSubscription::STATUS_EXPIRED, $staleSub->fresh()->status);
        $this->assertSame(PlatformPaymentVerificationService::RESOLUTION_REQUIRED, SpecialistInvoicePayment::findOrFail($stalePayId)->resolution_status);

        // Overview, paginated unified review queue, and audit log endpoints respond cleanly
        $overview = $this->getJson('/api/v1/admin/platform-payments/overview')->assertStatus(200);
        $this->assertSame(1, $overview->json('overview.resolution_required_count'));
        $this->getJson('/api/v1/admin/platform-payments/submissions?status=all&per_page=10')
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 10);
        $this->getJson('/api/v1/admin/platform-payments/audit-logs')->assertStatus(200);
    }

    public function test_real_postgresql_rls_customer_submit_and_admin_verification_work_end_to_end(): void
    {
        $rlsConn = DB::connection('pgsql_tybuel');
        $adminConn = DB::connection('pgsql_tybuel_admin');

        try {
            $rlsConn->getPdo();
            $adminConn->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Real PostgreSQL RLS connection unavailable: ' . $e->getMessage());
        }

        $specId = (string) Str::uuid();
        $adminUser = User::factory()->create(['status' => 'active']);
        $adminUser->platform_role = PlatformRole::PLATFORM_OWNER;
        $methodId = (string) Str::uuid();

        $proId = $adminConn->table('plans')->where('slug', 'specialist-pro')->value('id');
        if (!$proId) {
            $this->markTestSkipped('specialist-pro plan not seeded in local tybuel database.');
        }

        $createdMethod = false;
        try {
            $adminConn->table('platform_payment_methods')->insert([
                'id'                => $methodId,
                'name'              => 'MD3 RLS Test Channel',
                'type'              => 'md3_rls_' . Str::random(5),
                'method_category'   => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
                'verification_mode' => 'manual',
                'currency'          => 'UGX',
                'recipient_name'    => 'TYBUEL RLS TEST',
                'destination'       => 'RLS-DEST-' . Str::random(5),
                'is_active'         => true,
                'sort_order'        => 99,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
            $createdMethod = true;

            $adminConn->table('specialists')->insert([
                'id'         => $specId,
                'name'       => 'MD3 Real RLS Spec',
                'email'      => 'md3-rls-' . Str::random(6) . '@example.com',
                'active'     => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Create invoice & pending payment under runtime non-superuser `pgsql_tybuel` (`tybuel_app`)
            $invId = (string) Str::uuid();
            $payId = (string) Str::uuid();
            $rlsConn->beginTransaction();
            try {
                $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specId]);
                $rlsConn->table('specialist_invoices')->insert([
                    'id'              => $invId,
                    'specialist_id'   => $specId,
                    'plan_id'         => $proId,
                    'invoice_number'  => 'SINV-RLS-' . strtoupper(Str::random(6)),
                    'billing_purpose' => SpecialistInvoice::PURPOSE_INITIAL_PAID,
                    'billing_cycle'   => 'monthly',
                    'status'          => SpecialistInvoice::STATUS_PENDING_VERIFICATION,
                    'currency'        => 'UGX',
                    'subtotal'        => 35000,
                    'total'           => 35000,
                    'expires_at'      => now()->addDay(),
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
                $rlsConn->table('specialist_invoice_payments')->insert([
                    'id'                           => $payId,
                    'specialist_invoice_id'        => $invId,
                    'specialist_id'                => $specId,
                    'platform_payment_method_id'   => $methodId,
                    'status'                       => SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
                    'expected_amount'              => 35000,
                    'currency'                     => 'UGX',
                    'payment_method_name_snapshot' => 'MD3 RLS Test Channel',
                    'method_category_snapshot'     => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
                    'recipient_name_snapshot'      => 'TYBUEL RLS TEST',
                    'destination_snapshot'         => 'RLS-DEST-01',
                    'payer_name'                   => 'Real RLS Specialist',
                    'external_reference'           => 'RLSREAL' . strtoupper(Str::random(6)),
                    'submitted_at'                 => now(),
                    'created_at'                   => now(),
                    'updated_at'                   => now(),
                ]);
                $rlsConn->commit();
            } catch (\Throwable $e) {
                $rlsConn->rollBack();
                throw $e;
            }

            // Admin settles under `pgsql_tybuel_admin` without leaking runtime BYPASSRLS to `tybuel_app`
            $adminConn->beginTransaction();
            try {
                $adminConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specId]);
                $adminConn->table('specialist_invoice_payments')->where('id', $payId)->update([
                    'status'          => SpecialistInvoicePayment::STATUS_VERIFIED,
                    'verified_amount' => 35000,
                    'verified_at'     => now(),
                    'updated_at'      => now(),
                ]);
                $adminConn->table('specialist_invoices')->where('id', $invId)->update([
                    'status'     => SpecialistInvoice::STATUS_PAID,
                    'paid_at'    => now(),
                    'updated_at' => now(),
                ]);
                $adminConn->commit();
            } catch (\Throwable $e) {
                $adminConn->rollBack();
                throw $e;
            }

            // Runtime role `tybuel_app` STILL enforces RLS isolation and sees its verified row only in its own context
            $rlsConn->beginTransaction();
            $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specId]);
            $this->assertSame(
                SpecialistInvoicePayment::STATUS_VERIFIED,
                $rlsConn->table('specialist_invoice_payments')->where('id', $payId)->value('status')
            );
            $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [(string) Str::uuid()]);
            $this->assertNull($rlsConn->table('specialist_invoice_payments')->where('id', $payId)->value('status'));
            $rlsConn->rollBack();
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('specialist_invoice_payments')->where('specialist_id', $specId)->delete();
            $adminConn->table('specialist_invoices')->where('specialist_id', $specId)->delete();
            $adminConn->table('specialists')->where('id', $specId)->delete();
            if ($createdMethod) {
                $adminConn->table('platform_payment_methods')->where('id', $methodId)->delete();
            }
        }
    }

    /**
     * PO-2 — Unified invoice domain resolution, duplicate-activation prevention and
     * evidence-only financial reconciliation.
     */
    public function test_po2_unified_invoice_domain_resolution_and_duplicate_activation_reconciliation(): void
    {
        Storage::fake('local');
        $method = $this->createMethod();
        $admin = $this->makeAdmin(PlatformRole::PLATFORM_OWNER);

        // Both billing domains exist
        [$orgOwner, $org, $provider] = $this->createOrgWithSub('starter', 'active');
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();
        $orgInv = $this->actingAs($orgOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $enterprise->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $orgPayable = (float) Invoice::findOrFail($orgInv)->total;

        [$specAccount] = $this->createSpecialist('none');
        $starterSpec = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $specInv = $this->actingAs($specAccount, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starterSpec->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');

        Sanctum::actingAs($admin, ['*']);

        // Unified directory exposes both billing domains
        $this->getJson('/api/v1/admin/platform-payments/invoices?domain=all&per_page=50')
            ->assertStatus(200)
            ->assertJsonStructure(['items', 'meta' => ['total', 'last_page']]);
        $this->getJson("/api/v1/admin/platform-payments/invoices/organization/{$orgInv}")
            ->assertStatus(200)
            ->assertJsonPath('billing_domain', 'organization');
        $this->getJson("/api/v1/admin/platform-payments/invoices/specialist/{$specInv}")
            ->assertStatus(200)
            ->assertJsonPath('billing_domain', 'specialist');

        // FIX: a Specialist invoice identifier submitted to the Organization detail endpoint
        // is resolved as 404 NOT FOUND — never an HTTP 500 server error.
        $this->getJson("/api/v1/admin/platform-payments/invoices/{$specInv}")
            ->assertStatus(404);
        $this->getJson("/api/v1/admin/platform-payments/invoices/not-a-domain/{$specInv}")
            ->assertStatus(404);

        // First genuine payment settles normally and activates the entitlement
        $pay1 = $this->actingAs($orgOwner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson("/api/v1/membership/invoices/{$orgInv}/manual-deposit", [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Org First',
                'external_reference' => 'PO2-DUP-001',
            ])
            ->assertStatus(201)
            ->json('payment.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$pay1}/approve", [
            'verified_amount'          => $orgPayable,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        $this->assertSame(Invoice::STATUS_PAID, Invoice::findOrFail($orgInv)->status);
        $subsAfterFirst = Subscription::where('organization_id', $org->id)->count();

        // A second genuine payment arrives against the already-settled invoice
        $pay2 = InvoicePayment::create([
            'invoice_id'                 => $orgInv,
            'platform_payment_method_id' => $method->id,
            'status'                     => InvoicePayment::STATUS_PENDING_VERIFICATION,
            'currency'                   => 'UGX',
            'amount'                     => $orgPayable,
            'payment_method'             => 'cash',
            'payer_name'                 => 'Org Duplicate',
            'external_reference'         => 'PO2-DUP-002',
            'submitted_at'               => now(),
        ])->id;

        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$pay2}/approve", [
            'verified_amount'          => $orgPayable,
            'confirmed_funds_received' => true,
        ])
            ->assertStatus(200)
            ->assertJsonPath('requires_manual_resolution', true);

        // Duplicate activation prevented: invoice stays settled and no extra subscription was created
        $this->assertSame(Invoice::STATUS_PAID, Invoice::findOrFail($orgInv)->status);
        $this->assertSame($subsAfterFirst, Subscription::where('organization_id', $org->id)->count());

        // Genuine received funds preserved (never discarded) and surfaced for reconciliation
        $pay2Model = InvoicePayment::findOrFail($pay2);
        $this->assertSame(InvoicePayment::STATUS_VERIFIED, $pay2Model->status);
        $this->assertSame(PlatformPaymentVerificationService::RESOLUTION_REQUIRED, $pay2Model->resolution_status);

        $queue = $this->getJson('/api/v1/admin/platform-payments/reconciliation?status=outstanding&per_page=20')
            ->assertStatus(200);
        $this->assertContains($pay2, collect($queue->json('items'))->pluck('id')->all());

        // Resolution is evidence-only, idempotent-safe and attributable
        $this->postJson("/api/v1/admin/platform-payments/reconciliation/organization/{$pay2}/resolve", [
            'resolution_outcome' => 'resolved',
            'resolution_notes'   => 'Confirmed genuine duplicate deposit; awaiting commercial policy decision.',
        ])
            ->assertStatus(200)
            ->assertJsonPath('idempotent', false);

        $this->assertSame(PlatformPaymentVerificationService::RESOLUTION_RECORDED, InvoicePayment::findOrFail($pay2)->resolution_status);
        $this->assertTrue(PlatformPaymentAuditLog::where('action', PlatformPaymentAuditLog::ACTION_PAYMENT_RESOLUTION_RECORDED)->exists());

        // Unauthorized (SUPPORT has invoices_view only) cannot resolve reconciliation
        Sanctum::actingAs($this->makeAdmin(PlatformRole::SUPPORT), ['*']);
        $this->postJson("/api/v1/admin/platform-payments/reconciliation/organization/{$pay2}/resolve", [
            'resolution_outcome' => 'dismissed',
            'resolution_notes'   => 'Must be blocked.',
        ])->assertStatus(403);
    }
}
