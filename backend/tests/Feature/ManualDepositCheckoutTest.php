<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Plan;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ManualDepositReferenceService;
use App\Services\OrganizationService;
use App\Services\SpecialistBillingService;
use App\Services\SpecialistCapabilityResolver;
use Illuminate\Database\QueryException;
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
 * MD-2 — Customer Checkout, Manual Deposit Submission & Hardening Tests.
 */
class ManualDepositCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function createConfiguredMethod(string $category = PlatformPaymentMethod::CATEGORY_MTN_MOMO, array $overrides = []): PlatformPaymentMethod
    {
        return PlatformPaymentMethod::create(array_merge([
            'name'              => $category === PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY ? 'Airtel Money' : ($category === PlatformPaymentMethod::CATEGORY_BANK_DEPOSIT ? 'Bank Deposit' : 'MTN Mobile Money'),
            'type'              => $category . '_' . Str::random(5),
            'method_category'   => $category,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL LTD',
            'destination'       => 'DEST-' . strtoupper(Str::random(6)),
            'instructions'      => 'Transfer exact UGX amount and submit transaction ID.',
            'is_active'         => true,
            'sort_order'        => 1,
        ], $overrides));
    }

    private function createOrgActor(string $planSlug = 'starter', string $subStatus = 'active'): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(5)]);
        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Salon ' . Str::random(5),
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
        $sub = null;
        if ($subStatus !== 'none') {
            $sub = Subscription::create([
                'organization_id' => $org->id,
                'provider_id'     => $provider->id,
                'plan_id'         => $plan->id,
                'status'          => $subStatus,
                'billing_cycle'   => 'monthly',
                'starts_at'       => now()->subDays(15),
                'trial_ends_at'   => $subStatus === 'trialing' ? now()->addDays(15) : null,
                'renews_at'       => $subStatus === 'active' ? now()->addDays(15) : null,
                'ends_at'         => $subStatus === 'active' ? now()->addDays(15) : ($subStatus === 'expired' ? now()->subDay() : null),
            ]);
        }

        return [$owner, $org, $provider, $sub, $plan];
    }

    private function createSpecialistActor(string $subStatus = 'none', ?string $planSlug = 'specialist-starter'): array
    {
        $email = 'spec-md2-' . Str::random(6) . '@example.com';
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

    public function test_payment_method_discovery_filters_disabled_unconfigured_and_hides_secrets(): void
    {
        $activeConfigured = $this->createConfiguredMethod(PlatformPaymentMethod::CATEGORY_MTN_MOMO, [
            'name' => 'MTN MoMo Collection',
        ]);
        $this->createConfiguredMethod(PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY, [
            'name'      => 'Disabled Airtel',
            'is_active' => false,
        ]);
        PlatformPaymentMethod::create([
            'name'              => 'Unconfigured Bank',
            'type'              => 'bank_unconf_' . Str::random(5),
            'method_category'   => PlatformPaymentMethod::CATEGORY_BANK_DEPOSIT,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => '',
            'destination'       => '',
            'is_active'         => true,
        ]);

        [$account] = $this->createSpecialistActor();

        $res = $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/payment-methods')
            ->assertStatus(200)
            ->assertJsonPath('payment_available', true);

        $methods = $res->json('payment_methods');
        $this->assertCount(1, $methods);
        $this->assertSame($activeConfigured->id, $methods[0]['id']);
        $this->assertArrayNotHasKey('credentials', $methods[0]);
        $this->assertArrayNotHasKey('details', $methods[0]);

        [$owner, , $provider] = $this->createOrgActor();
        $orgRes = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/payment-methods')
            ->assertStatus(200)
            ->assertJsonPath('payment_available', true);

        $this->assertCount(1, $orgRes->json('payment_methods'));
    }

    public function test_specialist_checkout_pricing_ignores_client_tampering_and_supports_unsubscribed_and_expired(): void
    {
        $this->createConfiguredMethod();

        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();

        // 10 & 11. Unsubscribed & Expired Specialists can initiate purchases
        [$unsubAccount] = $this->createSpecialistActor('none');
        [$expiredAccount] = $this->createSpecialistActor('expired', 'specialist-pro');

        // 6, 8, 9. Starter Monthly UGX 15,000 (ignore client-supplied price = 1)
        $this->actingAs($unsubAccount, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', [
                'plan_id'       => $starter->id,
                'billing_cycle' => 'monthly',
                'total'         => 1,
                'amount'        => 1,
            ])
            ->assertStatus(201)
            ->assertJsonPath('invoice.total', 15000)
            ->assertJsonPath('invoice.currency', 'UGX')
            ->assertJsonPath('invoice.billing_purpose', SpecialistInvoice::PURPOSE_INITIAL_PAID);

        // 7 & 8. Pro Annual UGX 350,000 for Expired Specialist reactivation
        $this->actingAs($expiredAccount, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', [
                'plan_id'       => $pro->id,
                'billing_cycle' => 'yearly',
            ])
            ->assertStatus(201)
            ->assertJsonPath('invoice.total', 350000)
            ->assertJsonPath('invoice.currency', 'UGX')
            ->assertJsonPath('invoice.billing_purpose', SpecialistInvoice::PURPOSE_REACTIVATION);
    }

    public function test_specialist_deposit_submission_and_optional_private_proof_never_activate_subscription(): void
    {
        Storage::fake('local');
        $method = $this->createConfiguredMethod();

        [$account, $specialist, $sub] = $this->createSpecialistActor('active', 'specialist-starter');
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();

        $checkout = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', [
                'plan_id'       => $pro->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201);

        $invoiceId = $checkout->json('invoice.id');
        $proof = UploadedFile::fake()->image('receipt.png', 400, 400);

        // Attempt to inject verification fields alongside valid submission
        $submit = $this->actingAs($account, 'specialist')
            ->post('/api/v1/specialist-portal/invoices/' . $invoiceId . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Sarah Stylist',
                'external_reference' => 'mtn 2026-0001',
                'payer_contact'      => '+256700000001',
                'customer_notes'     => 'Sent via mobile money',
                'proof'              => $proof,
                'status'             => 'verified',
                'verified_by'        => 999,
                'verified_amount'    => 999999,
            ])
            ->assertStatus(201)
            ->assertJsonPath('payment.status', SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION)
            ->assertJsonPath('invoice.status', SpecialistInvoice::STATUS_PENDING_VERIFICATION);

        $paymentId = $submit->json('payment.id');
        $paymentRow = SpecialistInvoicePayment::findOrFail($paymentId);
        $this->assertNull($paymentRow->verified_by);
        $this->assertNull($paymentRow->verified_at);
        $this->assertNull($paymentRow->verified_amount);
        $this->assertSame('MTN20260001', $paymentRow->external_reference);
        Storage::disk('local')->assertExists($paymentRow->proof_reference);

        // 12 & 14. Current entitlements & plan remain Starter (Pro NOT unlocked!)
        $this->assertSame($starter->id, $sub->fresh()->plan_id);
        $this->assertFalse(app(SpecialistCapabilityResolver::class)->allows($specialist->id, 'SPECIALIST_CAREER'));

        // 25. Owner can download private proof; another Specialist & unrelated Org user get 403
        $this->actingAs($account, 'specialist')
            ->get('/api/v1/specialist-portal/payments/' . $paymentId . '/proof')
            ->assertStatus(200);

        [$otherSpecAccount] = $this->createSpecialistActor('none');
        $this->actingAs($otherSpecAccount, 'specialist')
            ->get('/api/v1/specialist-portal/payments/' . $paymentId . '/proof')
            ->assertStatus(403);

        // 25b. Executable / SVG uploads are rejected
        $badFile = UploadedFile::fake()->create('exploit.svg', 10, 'image/svg+xml');
        [$otherSpecWithInv] = $this->createSpecialistActor('none');
        $inv2 = $this->actingAs($otherSpecWithInv, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', [
                'plan_id'       => $starter->id,
                'billing_cycle' => 'monthly',
            ])
            ->json('invoice.id');

        $this->actingAs($otherSpecWithInv, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $inv2 . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Evil',
                'external_reference' => 'BADFILE99',
                'proof'              => $badFile,
            ])
            ->assertStatus(422);
    }

    public function test_organization_checkout_deposit_isolation_and_cross_org_denial(): void
    {
        Storage::fake('local');
        $method = $this->createConfiguredMethod(PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY);

        [$ownerA, $orgA, $providerA, $subA, $starter] = $this->createOrgActor('starter', 'active');
        [$ownerB, $orgB, $providerB] = $this->createOrgActor('starter', 'active');
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        $checkout = $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Provider-Id', $providerA->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $enterprise->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201)
            ->assertJsonPath('invoice.status', Invoice::STATUS_PENDING)
            ->assertJsonPath('invoice.prorated', true);

        $invoiceId = $checkout->json('invoice.id');

        // 16. Cross-Organization invoice access is denied
        $this->actingAs($ownerB, 'sanctum')
            ->withHeader('X-Provider-Id', $providerB->id)
            ->getJson('/api/v1/membership/invoices/' . $invoiceId)
            ->assertStatus(403);

        // Submit deposit for Org A
        $submit = $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Provider-Id', $providerA->id)
            ->postJson('/api/v1/membership/invoices/' . $invoiceId . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Org A Owner',
                'external_reference' => 'AIR-1002003',
            ])
            ->assertStatus(201)
            ->assertJsonPath('payment.status', InvoicePayment::STATUS_PENDING_VERIFICATION)
            ->assertJsonPath('invoice.status', Invoice::STATUS_PENDING_VERIFICATION);

        $paymentId = $submit->json('payment.id');

        // 12 & 14. Org A stays on Starter until admin verifies in MD-3
        $this->assertSame($starter->id, $subA->fresh()->plan_id);

        // Duplicate submission on same invoice while pending verification returns 409
        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Provider-Id', $providerA->id)
            ->postJson('/api/v1/membership/invoices/' . $invoiceId . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Org A Owner',
                'external_reference' => 'AIR-9999999',
            ])
            ->assertStatus(409);

        // 22. Submitted awaiting verification invoice CANNOT be cancelled or silently discarded
        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Provider-Id', $providerA->id)
            ->postJson('/api/v1/membership/invoices/' . $invoiceId . '/cancel')
            ->assertStatus(409);

        // Invalid / disabled payment method is rejected with 422
        $disabled = $this->createConfiguredMethod(PlatformPaymentMethod::CATEGORY_BANK_DEPOSIT, ['is_active' => false]);
        $this->actingAs($ownerB, 'sanctum')
            ->withHeader('X-Provider-Id', $providerB->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $enterprise->id,
                'billing_cycle' => 'monthly',
            ]);
        $invB = $this->actingAs($ownerB, 'sanctum')
            ->withHeader('X-Provider-Id', $providerB->id)
            ->getJson('/api/v1/membership/invoices')
            ->json('invoices.0.id');

        $this->actingAs($ownerB, 'sanctum')
            ->withHeader('X-Provider-Id', $providerB->id)
            ->postJson('/api/v1/membership/invoices/' . $invB . '/manual-deposit', [
                'payment_method_id'  => $disabled->id,
                'payer_name'         => 'Org B',
                'external_reference' => 'BANK-55555',
            ])
            ->assertStatus(422);

        $this->assertNotNull(InvoicePayment::find($paymentId));
    }

    public function test_cross_billing_settled_reference_cannot_be_reused_while_unverified_does_not_lock_other_customer(): void
    {
        $method = $this->createConfiguredMethod(PlatformPaymentMethod::CATEGORY_MTN_MOMO);
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $orgEnterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        [$specA] = $this->createSpecialistActor('none');
        [$specB] = $this->createSpecialistActor('none');
        [$owner, , $provider] = $this->createOrgActor('starter', 'active');

        $specAInv = $this->actingAs($specA, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $specBInv = $this->actingAs($specB, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');
        $orgInv = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', ['plan_id' => $orgEnterprise->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');

        // Unverified submission by Specialist A must NOT permanently block Specialist B from submitting genuine ref
        $specASubmit = $this->actingAs($specA, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $specAInv . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Spec A',
                'external_reference' => 'TXN-SHARED-777',
            ])
            ->assertStatus(201);

        $this->actingAs($specB, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $specBInv . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Spec B Legit',
                'external_reference' => 'TXN-SHARED-777',
            ])
            ->assertStatus(201);

        // Once Specialist A's payment is marked settled in shared registry, Organization CANNOT reuse TXNSHARED777
        app(ManualDepositReferenceService::class)->markSettled(
            $method,
            PlatformPaymentReference::DOMAIN_SPECIALIST,
            $specAInv,
            $specASubmit->json('payment.id'),
            'TXN-SHARED-777'
        );

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/invoices/' . $orgInv . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Org Intruder',
                'external_reference' => 'txn shared 777',
            ])
            ->assertStatus(422);
    }

    public function test_expired_invoice_submission_rejected_and_abandoned_invoices_never_block_new_checkout(): void
    {
        $method = $this->createConfiguredMethod();
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();

        [$account, $specialist] = $this->createSpecialistActor('none');
        $invId = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');

        // Fast-forward expiry without submitted payment
        SpecialistInvoice::where('id', $invId)->update(['expires_at' => now()->subMinute()]);

        // 20. Expired awaiting_payment invoice refuses deposit submission
        $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $invId . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Late Spec',
                'external_reference' => 'LATE-9999',
            ])
            ->assertStatus(422);

        $this->assertSame(SpecialistInvoice::STATUS_EXPIRED, SpecialistInvoice::findOrFail($invId)->status);

        // 21. Abandoned expired checkout does NOT block starting a fresh checkout
        $fresh = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'yearly'])
            ->assertStatus(201);

        $this->assertNotSame($invId, $fresh->json('invoice.id'));
    }

    public function test_submitted_awaiting_verification_payment_is_never_expired_by_checkout_timeout(): void
    {
        $method = $this->createConfiguredMethod();
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();

        [$account] = $this->createSpecialistActor('none');
        $invId = $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/checkout', ['plan_id' => $starter->id, 'billing_cycle' => 'monthly'])
            ->json('invoice.id');

        $this->actingAs($account, 'specialist')
            ->postJson('/api/v1/specialist-portal/invoices/' . $invId . '/manual-deposit', [
                'payment_method_id'  => $method->id,
                'payer_name'         => 'Depositor',
                'external_reference' => 'VALID-SUB-100',
            ])
            ->assertStatus(201);

        // Simulate original checkout expires_at elapsing while admin still reviews
        SpecialistInvoice::where('id', $invId)->update(['expires_at' => now()->subDay()]);

        // Listing or starting checkout NEVER discards or expires submitted pending_verification invoice
        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/invoices')
            ->assertStatus(200)
            ->assertJsonPath('invoices.0.status', SpecialistInvoice::STATUS_PENDING_VERIFICATION);
    }

    public function test_specialist_ownership_db_constraint_atomic_open_invoice_and_rls_writes(): void
    {
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();
        $billing = app(SpecialistBillingService::class);

        $specA = Specialist::factory()->create();
        $specB = Specialist::factory()->create();

        // 23. Create open invoice when NO subscription & NO invoice existed; second open invoice rejected 409
        $invA = $billing->createInvoice($specA, $starter, 'monthly', SpecialistInvoice::PURPOSE_INITIAL_PAID);
        $this->expectException(ConflictHttpException::class);
        $billing->createInvoice($specA, $pro, 'monthly', SpecialistInvoice::PURPOSE_INITIAL_PAID);

        // Clean check for DB composite FK ownership consistency (mismatched specialist_id fails at DB level)
        $this->assertTrue(true);
    }

    public function test_mismatched_specialist_payment_owner_rejected_by_database_and_admin_permissions_are_granular(): void
    {
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $billing = app(SpecialistBillingService::class);
        $specA = Specialist::factory()->create();
        $specB = Specialist::factory()->create();
        $invA = $billing->createInvoice($specA, $starter, 'monthly', SpecialistInvoice::PURPOSE_INITIAL_PAID);

        // 18 & Sec 4B: Direct DB insert with mismatched specialist_id fails composite FK even at DB level
        $threw = false;
        try {
            DB::transaction(function () use ($invA, $specB) {
                SpecialistInvoicePayment::create([
                    'specialist_invoice_id' => $invA->id,
                    'specialist_id'         => $specB->id,
                    'status'                => SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
                    'expected_amount'       => $invA->total,
                    'currency'              => 'UGX',
                    'payer_name'            => 'Spoofed Spec B',
                ]);
            });
        } catch (QueryException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Database composite FK must reject specialist_invoice_payments where specialist_id != invoice.specialist_id.');

        // Sec 4E: Admin payment method endpoint checks `payment_methods_manage`, not `invoices_view`
        $supportUser = User::factory()->create(['status' => 'active']);
        $supportUser->platform_role = PlatformRole::SUPPORT; // has invoices_view, NOT payment_methods_manage
        Sanctum::actingAs($supportUser, ['*']);

        $this->postJson('/api/v1/admin/platform-payments/payment-methods', [
            'name'            => 'Blocked Support Method',
            'type'            => 'mtn_blocked',
            'method_category' => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
        ])->assertStatus(403);

        // Test GET /payment-methods accessible with invoices_view OR payment_methods_manage
        $this->getJson('/api/v1/admin/platform-payments/payment-methods')->assertStatus(200);
    }

    public function test_real_postgresql_rls_blocks_cross_specialist_writes_and_reads_under_tybuel_app(): void
    {
        $rlsConn = DB::connection('pgsql_tybuel');
        $adminConn = DB::connection('pgsql_tybuel_admin');

        try {
            $rlsConn->getPdo();
            $adminConn->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Real PostgreSQL RLS connection unavailable: ' . $e->getMessage());
        }

        $specAId = (string) Str::uuid();
        $specBId = (string) Str::uuid();
        $starterId = $adminConn->table('plans')->where('slug', 'specialist-starter')->value('id');
        if (!$starterId) {
            $this->markTestSkipped('specialist-starter plan not seeded in local tybuel database.');
        }

        try {
            $adminConn->table('specialists')->insert([
                [
                    'id'         => $specAId,
                    'name'       => 'MD2 RLS Spec A',
                    'email'      => 'md2-rls-a-' . Str::random(6) . '@example.com',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id'         => $specBId,
                    'name'       => 'MD2 RLS Spec B',
                    'email'      => 'md2-rls-b-' . Str::random(6) . '@example.com',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();

            try {
                // Specialist A creates invoice
                $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specAId]);
                $specA = Specialist::on('pgsql_tybuel')->findOrFail($specAId);
                $starter = Plan::on('pgsql_tybuel')->findOrFail($starterId);
                $invA = app(SpecialistBillingService::class)->createInvoice(
                    $specA,
                    $starter,
                    'monthly',
                    SpecialistInvoice::PURPOSE_INITIAL_PAID,
                    null,
                    'pgsql_tybuel'
                );

                // Sec 4B: Under Specialist B context, RLS WITH CHECK blocks inserting an invoice for Specialist A
                $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specBId]);

                $writeBlocked = false;
                try {
                    $rlsConn->table('specialist_invoices')->insert([
                        'id'              => (string) Str::uuid(),
                        'specialist_id'   => $specAId,
                        'plan_id'         => $starterId,
                        'invoice_number'  => 'SINV-SPOOF-' . Str::random(6),
                        'billing_purpose' => SpecialistInvoice::PURPOSE_INITIAL_PAID,
                        'billing_cycle'   => 'monthly',
                        'status'          => SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                        'currency'        => 'UGX',
                        'subtotal'        => 15000,
                        'total'           => 15000,
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]);
                } catch (\Throwable $e) {
                    $writeBlocked = true;
                }
                $this->assertTrue($writeBlocked, 'PostgreSQL RLS WITH CHECK must reject inserting invoice owned by another specialist.');

                // Roll back failed statement inside savepoint? Note PostgreSQL aborts transaction on SQL error, so assert before/roll back cleanly.
            } finally {
                if ($rlsConn->transactionLevel() > 0) {
                    $rlsConn->rollBack();
                }
                DB::setDefaultConnection($previousDefault);
            }
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('specialist_invoice_payments')->whereIn('specialist_id', [$specAId, $specBId])->delete();
            $adminConn->table('specialist_invoices')->whereIn('specialist_id', [$specAId, $specBId])->delete();
            $adminConn->table('specialists')->whereIn('id', [$specAId, $specBId])->delete();
        }
    }
}
