<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Plan;
use App\Models\PlatformPaymentAuditLog;
use App\Models\PlatformPaymentMethod;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 4 — Manual-deposit payment history persistence.
 *
 * Reproduces the pilot blocker: the Platform Owner verifies a manual deposit
 * and the payment must afterwards be visible on EVERY history surface that
 * claims to show it — the immutable verification/audit history, the review
 * queue's verified filter, the overview revenue counters, the admin invoice
 * list, the Organization's own invoice/payment history, and the Organization
 * billing timeline — while invoice, payment, subscription and audit records
 * stay mutually consistent.
 */
class ManualDepositPaymentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private PlatformPaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->method = PlatformPaymentMethod::create([
            'name'              => 'MTN Mobile Money',
            'type'              => 'mtn_momo_' . Str::random(5),
            'method_category'   => PlatformPaymentMethod::CATEGORY_MTN_MOMO,
            'verification_mode' => 'manual',
            'currency'          => 'UGX',
            'recipient_name'    => 'TYBUEL COLLECTIONS LTD',
            'destination'       => '0772000001',
            'instructions'      => 'Dial *165# and send the exact UGX amount.',
            'is_active'         => true,
            'sort_order'        => 1,
        ]);
    }

    public function test_verified_manual_deposit_persists_across_every_history_surface(): void
    {
        [$owner, $org, $provider, $subscription, $starter] = $this->createOrgActor('starter', 'active');
        $enterprise = Plan::where('slug', 'enterprise')->firstOrFail();

        // 1 — Owner creates a manual-deposit invoice for a package upgrade.
        $checkout = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $enterprise->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201)
            ->assertJsonPath('invoice.status', Invoice::STATUS_PENDING);

        $invoiceId = $checkout->json('invoice.id');
        $invoiceTotal = (float) $checkout->json('invoice.total');

        // 2 — Owner submits the deposit reference; nothing is verified yet.
        $paymentId = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/invoices/' . $invoiceId . '/manual-deposit', [
                'payment_method_id'  => $this->method->id,
                'payer_name'         => 'Pilot Owner',
                'external_reference' => 'HIST-' . Str::random(6),
            ])
            ->assertStatus(201)
            ->assertJsonPath('payment.status', InvoicePayment::STATUS_PENDING_VERIFICATION)
            ->json('payment.id');

        $admin = $this->platformOwner();

        // Pre-approval: pending in the queue, absent from verified history and
        // from the audit trail.
        $this->assertQueueContains($admin, $paymentId, 'pending_verification');
        $this->assertQueueDoesNotContain($admin, $paymentId, 'verified');
        $this->assertAuditLacks($admin, 'payment_verified', $paymentId);

        // 3 — Platform Owner verifies the deposit.
        Sanctum::actingAs($admin, ['*']);
        $approve = $this->postJson(
            '/api/v1/admin/platform-payments/submissions/organization/' . $paymentId . '/approve',
            [
                'verified_amount'          => $invoiceTotal,
                'confirmed_funds_received' => true,
            ]
        );
        $approve->assertStatus(200);
        $this->assertStringContainsString('verified', strtolower($approve->json('message')));

        // 4 — Authoritative records are consistent.
        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertNotNull($invoice->paid_at);

        $payment = InvoicePayment::findOrFail($paymentId);
        $this->assertSame(InvoicePayment::STATUS_VERIFIED, $payment->status);
        $this->assertSame($admin->id, $payment->verified_by);
        $this->assertNotNull($payment->verified_at);
        $this->assertNotNull($payment->processed_at);
        $this->assertEquals($invoiceTotal, (float) $payment->verified_amount);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame($enterprise->id, $subscription->plan_id);

        // 5 — Platform Owner verification & audit history persists.
        $audit = collect($this->auditItems($admin));
        $verifiedEntry = $audit->firstWhere('action', PlatformPaymentAuditLog::ACTION_PAYMENT_VERIFIED);
        $this->assertNotNull($verifiedEntry, 'Verified payment must appear in the audit history.');
        $this->assertSame($paymentId, (string) $verifiedEntry['payment_id']);
        $this->assertSame($invoiceId, (string) $verifiedEntry['invoice_id']);
        $this->assertSame('organization', $verifiedEntry['billing_domain']);
        $this->assertSame($admin->email, $verifiedEntry['actor_email']);
        $this->assertNotNull($audit->firstWhere('action', PlatformPaymentAuditLog::ACTION_INVOICE_SETTLED));
        $this->assertNotNull($audit->firstWhere('action', PlatformPaymentAuditLog::ACTION_SUBSCRIPTION_ACTIVATED));

        // 6 — The payment is findable in the review queue under the verified
        // filter (the owner's "history" of settled submissions) and is gone
        // from the pending queue.
        $this->assertQueueContains($admin, $paymentId, 'verified');
        $this->assertQueueDoesNotContain($admin, $paymentId, 'pending_verification');

        $verifiedRow = collect($this->queueItems($admin, 'verified'))->firstWhere('id', $paymentId);
        $this->assertSame('paid', $verifiedRow['invoice_status']);
        $this->assertSame('verified', $verifiedRow['verification_status']);
        $this->assertNotNull($verifiedRow['verified_at']);

        // 7 — Overview counters reflect the settled deposit.
        $overview = $this->getJson('/api/v1/admin/platform-payments/overview')
            ->assertStatus(200)
            ->json('overview');
        $this->assertSame(0, (int) $overview['organization_pending_count']);
        $ugxRevenue = collect($overview['verified_revenue_by_currency'])->firstWhere('currency', 'UGX');
        $this->assertNotNull($ugxRevenue, 'Verified revenue must be reported in UGX.');
        $this->assertGreaterThanOrEqual(
            $invoiceTotal,
            (float) $ugxRevenue['organization_total'],
            'Verified Organization revenue must include the approved manual deposit.'
        );

        // 8 — Admin invoice list marks the invoice as settled with one
        // verified payment.
        $invoiceRow = collect($this->adminInvoiceItems($admin))
            ->firstWhere('id', $invoiceId);
        $this->assertNotNull($invoiceRow, 'Settled invoice must remain in the platform invoice history.');
        $this->assertSame('paid', $invoiceRow['settlement_status']);
        $this->assertSame(1, (int) $invoiceRow['verified_payments']);
        $this->assertSame(1, (int) $invoiceRow['payment_attempts']);

        // 9 — The Organization sees the settled payment in its own history.
        $orgInvoices = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/invoices')
            ->assertStatus(200)
            ->json('invoices');
        $orgRow = collect($orgInvoices)->firstWhere('id', $invoiceId);
        $this->assertNotNull($orgRow, 'Settled invoice must remain in the Organization invoice history.');
        $this->assertSame(Invoice::STATUS_PAID, $orgRow['status']);

        $orgPayment = collect($orgRow['payments'])->firstWhere('id', $paymentId);
        $this->assertNotNull($orgPayment, 'Verified payment must persist in the Organization payment history.');
        $this->assertSame(InvoicePayment::STATUS_VERIFIED, $orgPayment['status']);
        $this->assertNotNull($orgPayment['verified_at']);
        $this->assertEquals($invoiceTotal, (float) $orgPayment['verified_amount']);

        $orgDetail = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/invoices/' . $invoiceId)
            ->assertStatus(200);
        $this->assertSame(
            InvoicePayment::STATUS_VERIFIED,
            collect($orgDetail->json('invoice.payments'))->firstWhere('id', $paymentId)['status']
        );

        // 9b — The Organization billing timeline records the verification
        // (the pilot owner's "payment history" view on the membership page).
        $timeline = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/timeline')
            ->assertStatus(200)
            ->assertJsonPath('has_subscription', true)
            ->json('timeline');

        $timelineTypes = array_column($timeline, 'type');
        $this->assertContains(
            'payment_verified',
            $timelineTypes,
            'The billing timeline must record the verified payment.'
        );
        $verifiedEvent = collect($timeline)->firstWhere('type', 'payment_verified');
        $this->assertSame($invoiceId, (string) ($verifiedEvent['payload']['invoice_id'] ?? null));
        $this->assertEquals($invoiceTotal, (float) ($verifiedEvent['payload']['verified_amount'] ?? 0));

        // Submission and settlement events bracket the verification.
        $this->assertContains('manual_deposit_submitted', $timelineTypes);

        // 10 — Repeat approval is idempotent and must not duplicate history.
        Sanctum::actingAs($admin, ['*']);
        $this->postJson(
            '/api/v1/admin/platform-payments/submissions/organization/' . $paymentId . '/approve',
            [
                'verified_amount'          => $invoiceTotal,
                'confirmed_funds_received' => true,
            ]
        )->assertStatus(200)->assertJsonPath('idempotent', true);

        $this->assertSame(
            1,
            PlatformPaymentAuditLog::on(app(\App\Services\PlatformPaymentVerificationService::class)->adminConnection())
                ->where('action', PlatformPaymentAuditLog::ACTION_PAYMENT_VERIFIED)
                ->where('payment_id', $paymentId)
                ->count(),
            'A repeated approval must not duplicate the verification audit entry.'
        );
        $this->assertSame(1, InvoicePayment::whereKey($paymentId)->count());
        $this->assertSame(
            1,
            collect($this->queueItems($admin, 'verified'))->where('id', $paymentId)->count()
        );

        // The billing timeline must not duplicate the verification event.
        $timelineAfter = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/timeline')
            ->assertStatus(200)
            ->json('timeline');
        $this->assertSame(
            1,
            collect($timelineAfter)->where('type', 'payment_verified')
                ->filter(fn (array $e) => (string) ($e['payload']['invoice_id'] ?? '') === $invoiceId)
                ->count(),
            'A repeated approval must not duplicate the billing timeline event.'
        );
    }

    public function test_rejection_history_persists_and_keeps_the_payment_findable(): void
    {
        [$owner, $org, $provider] = $this->createOrgActor('starter', 'active');
        $professional = Plan::where('slug', 'professional')->firstOrFail();

        $invoiceId = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/manual-checkout', [
                'plan_id'       => $professional->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(201)
            ->json('invoice.id');

        $paymentId = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->postJson('/api/v1/membership/invoices/' . $invoiceId . '/manual-deposit', [
                'payment_method_id'  => $this->method->id,
                'payer_name'         => 'Pilot Owner',
                'external_reference' => 'REJ-' . Str::random(6),
            ])
            ->assertStatus(201)
            ->json('payment.id');

        $admin = $this->platformOwner();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson(
            '/api/v1/admin/platform-payments/submissions/organization/' . $paymentId . '/reject',
            ['rejection_reason' => 'Reference could not be located at the collection account.']
        )->assertStatus(200);

        $this->assertSame(
            InvoicePayment::STATUS_REJECTED,
            InvoicePayment::findOrFail($paymentId)->status
        );

        // The rejection must remain visible in both the queue and the audit
        // history instead of vanishing from the owner's records.
        $this->assertQueueContains($admin, $paymentId, 'rejected');
        $rejection = collect($this->auditItems($admin))
            ->firstWhere('action', PlatformPaymentAuditLog::ACTION_PAYMENT_REJECTED);
        $this->assertNotNull($rejection, 'Rejection must persist in the audit history.');
        $this->assertSame($paymentId, (string) $rejection['payment_id']);

        // The customer's own billing timeline records the rejection too.
        $timeline = $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Provider-Id', $provider->id)
            ->getJson('/api/v1/membership/timeline')
            ->assertStatus(200)
            ->json('timeline');
        $this->assertContains(
            'manual_deposit_rejected',
            array_column($timeline, 'type'),
            'The billing timeline must record the rejected deposit.'
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function platformOwner(): User
    {
        $admin = User::factory()->create(['status' => 'active']);
        $admin->platform_role = PlatformRole::PLATFORM_OWNER;

        return $admin;
    }

    private function createOrgActor(string $planSlug, string $subStatus): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(5)]);
        $salonType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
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
        $subscription = Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => $plan->id,
            'status'          => $subStatus,
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(15),
            'trial_ends_at'   => null,
            'renews_at'       => now()->addDays(15),
            'ends_at'         => now()->addDays(15),
        ]);

        return [$owner, $org, $provider, $subscription, $plan];
    }

    private function queueItems(User $admin, string $status): array
    {
        Sanctum::actingAs($admin, ['*']);

        return $this->getJson(
            '/api/v1/admin/platform-payments/submissions?domain=all&status=' . $status . '&per_page=50'
        )->assertStatus(200)->json('items') ?? [];
    }

    private function assertQueueContains(User $admin, string $paymentId, string $status): void
    {
        $ids = array_column($this->queueItems($admin, $status), 'id');
        $this->assertContains($paymentId, $ids, "Payment {$paymentId} missing from the {$status} review queue.");
    }

    private function assertQueueDoesNotContain(User $admin, string $paymentId, string $status): void
    {
        $ids = array_column($this->queueItems($admin, $status), 'id');
        $this->assertNotContains($paymentId, $ids, "Payment {$paymentId} unexpectedly listed as {$status}.");
    }

    private function auditItems(User $admin): array
    {
        Sanctum::actingAs($admin, ['*']);

        return $this->getJson('/api/v1/admin/platform-payments/audit-logs?domain=all&per_page=50')
            ->assertStatus(200)
            ->json('items') ?? [];
    }

    private function assertAuditLacks(User $admin, string $action, string $paymentId): void
    {
        $match = collect($this->auditItems($admin))
            ->filter(fn (array $item) => $item['action'] === $action && (string) $item['payment_id'] === $paymentId);

        $this->assertCount(0, $match, "Audit action {$action} unexpectedly exists before approval.");
    }

    private function adminInvoiceItems(User $admin): array
    {
        Sanctum::actingAs($admin, ['*']);

        return $this->getJson('/api/v1/admin/platform-payments/invoices?domain=all&status=all&per_page=50')
            ->assertStatus(200)
            ->json('items') ?? [];
    }
}
