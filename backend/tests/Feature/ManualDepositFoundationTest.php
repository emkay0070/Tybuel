<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Plan;
use App\Models\PlatformPaymentMethod;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Specialist;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OrganizationService;
use App\Services\SpecialistBillingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * MD-1 — Payment Configuration & Billing Foundation Tests.
 */
class ManualDepositFoundationTest extends TestCase
{
    use RefreshDatabase;

    private SpecialistBillingService $specialistBilling;

    protected function setUp(): void
    {
        parent::setUp();
        $this->specialistBilling = app(SpecialistBillingService::class);
    }

    public function test_unsubscribed_specialist_can_create_authoritative_invoice_and_expired_invoices_do_not_block(): void
    {
        $specialist = Specialist::factory()->create();
        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();

        // Create an expired awaiting_payment invoice
        $expired = SpecialistInvoice::create([
            'specialist_id'   => $specialist->id,
            'plan_id'         => $pro->id,
            'invoice_number'  => 'SINV-EXPIRED-' . strtoupper(Str::random(6)),
            'billing_purpose' => SpecialistInvoice::PURPOSE_INITIAL_PAID,
            'billing_cycle'   => 'monthly',
            'status'          => SpecialistInvoice::STATUS_AWAITING_PAYMENT,
            'currency'        => 'UGX',
            'subtotal'        => 35000,
            'total'           => 35000,
            'expires_at'      => now()->subHour(),
        ]);

        // Creating a new invoice expires the stale one and succeeds with authoritative UGX 35,000
        $invoice = $this->specialistBilling->createInvoice(
            $specialist,
            $pro,
            'monthly',
            SpecialistInvoice::PURPOSE_INITIAL_PAID
        );

        $this->assertSame(SpecialistInvoice::STATUS_EXPIRED, $expired->fresh()->status);
        $this->assertSame($specialist->id, $invoice->specialist_id);
        $this->assertSame('UGX', $invoice->currency);
        $this->assertSame('35000.00', (string) $invoice->total);
        $this->assertSame(SpecialistInvoice::STATUS_AWAITING_PAYMENT, $invoice->status);
    }

    public function test_specialist_payment_associations_and_unique_external_reference_are_enforced(): void
    {
        $specA = Specialist::factory()->create();
        $specB = Specialist::factory()->create();
        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();

        $method = PlatformPaymentMethod::create([
            'name'              => 'MTN MoMo Test',
            'type'              => 'mtn_momo_test_' . Str::random(5),
            'method_category'   => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL LTD',
            'destination'       => 'DEST-' . Str::random(6),
            'instructions'      => 'Send UGX and enter reference.',
            'is_active'         => true,
        ]);

        $invA = $this->specialistBilling->createInvoice(
            $specA,
            $starter,
            'monthly',
            SpecialistInvoice::PURPOSE_INITIAL_PAID
        );

        $payA = SpecialistInvoicePayment::create([
            'specialist_invoice_id'      => $invA->id,
            'specialist_id'              => $specA->id,
            'platform_payment_method_id' => $method->id,
            'status'                     => SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
            'expected_amount'            => $invA->total,
            'currency'                   => 'UGX',
            'payer_name'                 => 'Jane Doe',
            'external_reference'         => 'MOMO-REF-999',
            'submitted_at'               => now(),
        ]);

        $this->assertSame($invA->id, $payA->invoice->id);
        $this->assertSame($method->id, $payA->paymentMethod->id);

        // Reusing a VERIFIED external reference on another invoice for the same method must fail at DB level.
        // First settle $payA, then attempt to settle $invB with the exact same reference.
        $payA->update(['status' => SpecialistInvoicePayment::STATUS_VERIFIED, 'verified_at' => now()]);

        $invB = $this->specialistBilling->createInvoice(
            $specB,
            $starter,
            'monthly',
            SpecialistInvoice::PURPOSE_INITIAL_PAID
        );

        $this->expectException(QueryException::class);
        SpecialistInvoicePayment::create([
            'specialist_invoice_id'      => $invB->id,
            'specialist_id'              => $specB->id,
            'platform_payment_method_id' => $method->id,
            'status'                     => SpecialistInvoicePayment::STATUS_VERIFIED,
            'expected_amount'            => $invB->total,
            'currency'                   => 'UGX',
            'payer_name'                 => 'John Doe',
            'external_reference'         => 'MOMO-REF-999',
            'submitted_at'               => now(),
            'verified_at'                => now(),
        ]);
    }

    public function test_payment_method_configuration_authorization_and_destination_validation(): void
    {
        $ordinaryUser = User::factory()->create(['status' => 'active']);
        $platformOwner = User::factory()->create(['status' => 'active']);
        $platformOwner->platform_role = PlatformRole::PLATFORM_OWNER;

        $payload = [
            'name'            => 'Airtel Money Test',
            'type'            => 'airtel_test_' . Str::random(5),
            'method_category' => PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY,
            'currency'        => 'UGX',
            'recipient_name'  => 'TYBUEL LTD',
            'destination'     => 'AIRTEL-DEST-01',
            'instructions'    => 'Deposit and submit reference.',
            'is_active'       => true,
        ];

        // Non-platform-admin receives 403
        Sanctum::actingAs($ordinaryUser, ['*']);
        $this->postJson('/api/v1/admin/platform-payments/payment-methods', $payload)
            ->assertStatus(403);

        // Cannot enable a manual method without recipient_name and destination
        Sanctum::actingAs($platformOwner, ['*']);
        $this->postJson('/api/v1/admin/platform-payments/payment-methods', [
                'name'            => 'Unconfigured Bank',
                'type'            => 'bank_unconfigured_' . Str::random(5),
                'method_category' => PlatformPaymentMethod::CATEGORY_BANK_DEPOSIT,
                'is_active'       => true,
            ])
            ->assertStatus(422);

        // Platform owner can create disabled unconfigured method, or enabled configured method
        $this->postJson('/api/v1/admin/platform-payments/payment-methods', [
                'name'            => 'Bank Draft',
                'type'            => 'bank_draft_' . Str::random(5),
                'method_category' => PlatformPaymentMethod::CATEGORY_BANK_DEPOSIT,
                'is_active'       => false,
            ])
            ->assertStatus(201);

        $created = $this->postJson('/api/v1/admin/platform-payments/payment-methods', $payload)
            ->assertStatus(201)
            ->json('payment_method.id');

        $configured = PlatformPaymentMethod::configuredManual()->pluck('id')->all();
        $this->assertContains($created, $configured);
    }

    public function test_organization_billing_remains_isolated_from_specialist_billing(): void
    {
        $owner = User::factory()->create();
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Org Billing Isolation']);
        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Org Salon',
            'slug'             => 'org-salon-' . Str::random(5),
            'status'           => 'active',
        ]);
        $starter = Plan::where('slug', 'starter')->firstOrFail();
        $orgSub = Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $starter->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now(),
        ]);

        $orgInvoice = Invoice::create([
            'provider_id'     => $provider->id,
            'subscription_id' => $orgSub->id,
            'invoice_number'  => 'INV-ORG-' . strtoupper(Str::random(6)),
            'status'          => 'pending',
            'currency'        => 'UGX',
            'subtotal'        => 50000,
            'total'           => 50000,
        ]);

        $orgPayment = InvoicePayment::create([
            'invoice_id'         => $orgInvoice->id,
            'status'             => InvoicePayment::STATUS_PENDING_VERIFICATION,
            'currency'           => 'UGX',
            'amount'             => 50000,
            'payment_method'     => 'manual_deposit',
            'payer_name'         => 'Org Payer',
            'external_reference' => 'ORG-REF-123',
            'submitted_at'       => now(),
        ]);

        $this->assertSame($orgInvoice->id, $orgPayment->invoice_id);
        $this->assertSame(0, SpecialistInvoice::count());
        $this->assertSame(0, SpecialistInvoicePayment::count());
    }

    public function test_specialist_invoices_and_payments_enforce_real_postgresql_rls_under_tybuel_app(): void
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
                    'name'       => 'RLS Billing Spec A',
                    'email'      => 'rls-bill-a-' . Str::random(6) . '@example.com',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id'         => $specBId,
                    'name'       => 'RLS Billing Spec B',
                    'email'      => 'rls-bill-b-' . Str::random(6) . '@example.com',
                    'active'     => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();

            try {
                // Set Specialist A context before reading Specialist A
                $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specAId]);
                $specA = Specialist::on('pgsql_tybuel')->findOrFail($specAId);
                $proPlan = Plan::on('pgsql_tybuel')->findOrFail($proPlanId);

                $invA = $this->specialistBilling->createInvoice(
                    $specA,
                    $proPlan,
                    'monthly',
                    SpecialistInvoice::PURPOSE_INITIAL_PAID,
                    null,
                    'pgsql_tybuel'
                );

                SpecialistInvoicePayment::on('pgsql_tybuel')->create([
                    'specialist_invoice_id' => $invA->id,
                    'specialist_id'         => $specAId,
                    'status'                => SpecialistInvoicePayment::STATUS_PENDING_VERIFICATION,
                    'expected_amount'       => $invA->total,
                    'currency'              => 'UGX',
                    'payer_name'            => 'RLS Spec A',
                    'submitted_at'          => now(),
                ]);

                // Under Specialist A context, Specialist A sees 1 invoice & 1 payment
                $this->assertSame(1, $rlsConn->table('specialist_invoices')->count());
                $this->assertSame(1, $rlsConn->table('specialist_invoice_payments')->count());

                // Switch to Specialist B context: Specialist A's invoice & payment are completely invisible
                $rlsConn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$specBId]);
                $this->assertSame(0, $rlsConn->table('specialist_invoices')->where('id', $invA->id)->count());
                $this->assertSame(0, $rlsConn->table('specialist_invoice_payments')->where('specialist_invoice_id', $invA->id)->count());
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
