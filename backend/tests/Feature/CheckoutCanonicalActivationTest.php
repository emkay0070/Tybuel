<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Services\InvoiceService;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\PlatformPaymentService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * M7 Phase 3 — canonical selection and paid-activation for checkout subscriptions.
 *
 * 1. A `pending_payment` or `abandoned` checkout must never be the Organization's
 *    canonical subscription, nor influence its reported plan/state — while
 *    legitimate historical (cancelled/expired) rows keep their existing ranking.
 * 2. A checkout subscription (`pending_payment`) activates on the cash-confirmation
 *    and manual-verification gates, exactly as `trialing`/`past_due` already do.
 * 3. Duplicate confirmation cannot activate or record a second payment.
 */
class CheckoutCanonicalActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $providerMock = Mockery::mock(PaymentProviderInterface::class);
        $providerMock->shouldReceive('getProviderName')->andReturn('flutterwave');
        $providerMock->shouldReceive('initializePayment')->andReturnUsing(fn (array $data) => [
            'success'            => true,
            'reference'          => $data['reference'],
            'provider_reference' => 'FLW-CHG-0001',
            'payment_link'       => 'https://pay.example.test/checkout',
        ]);

        $this->app->instance(PaymentProviderInterface::class, $providerMock);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function plan(): Plan
    {
        return Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Phase 3 Plan',
            'slug'          => 'phase3-' . uniqid(),
            'monthly_price' => 50000,
            'yearly_price'  => 500000,
            'is_active'     => true,
        ]);
    }

    private function organization(): Organization
    {
        return Organization::factory()->create();
    }

    private function subscriptionWithStatus(Organization $organization, string $status): Subscription
    {
        return Subscription::create([
            'organization_id' => $organization->id,
            'plan_id'         => $this->plan()->id,
            'status'          => $status,
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDay(),
        ]);
    }

    /** Start a real checkout (gateway mocked); returns [subscription, invoice]. */
    private function checkout(Organization $organization): array
    {
        $result = app(PlatformPaymentService::class)
            ->startSubscriptionCheckout($organization, $this->plan()->id, 'monthly', 'owner@example.test');

        return [
            Subscription::findOrFail($result['subscription_id']),
            Invoice::where('subscription_id', $result['subscription_id'])->sole(),
        ];
    }

    private function canonical(Organization $organization): ?Subscription
    {
        return app(SubscriptionService::class)->getSubscriptionByOrganization($organization->id);
    }

    // ── 1. Canonical selection ────────────────────────────────────────────────

    public function test_canonical_ignores_a_pending_payment_checkout(): void
    {
        $organization = $this->organization();
        $this->checkout($organization); // leaves a pending_payment subscription

        $this->assertNull($this->canonical($organization), 'An unpaid checkout must not be the canonical subscription.');
    }

    public function test_canonical_ignores_an_abandoned_checkout(): void
    {
        $organization = $this->organization();
        $subscription = $this->checkout($organization)[0];
        $subscription->update(['status' => Subscription::STATUS_ABANDONED]);

        $this->assertNull($this->canonical($organization));
    }

    public function test_canonical_prefers_a_live_subscription_over_a_newer_checkout(): void
    {
        $organization = $this->organization();
        $active = $this->subscriptionWithStatus($organization, 'active');

        // A newer checkout row (created directly, as when a checkout lingers after
        // the Organization subscribes by another path) must not shadow the live one.
        $pending = $this->subscriptionWithStatus($organization, Subscription::STATUS_PENDING_PAYMENT);
        $this->assertTrue($pending->created_at->greaterThanOrEqualTo($active->created_at));

        $this->assertTrue($active->is($this->canonical($organization)));
    }

    public function test_canonical_still_returns_a_legitimate_historical_subscription(): void
    {
        $organization = $this->organization();
        $expired = $this->subscriptionWithStatus($organization, 'expired');

        // A checkout row created afterwards must not hide the legitimate history.
        $this->checkout($organization);

        $this->assertTrue($expired->is($this->canonical($organization)));
    }

    public function test_canonical_ranking_keeps_live_before_historical(): void
    {
        $organization = $this->organization();
        $active = $this->subscriptionWithStatus($organization, 'active');
        $cancelled = $this->subscriptionWithStatus($organization, 'cancelled');

        // The historical row is the newer of the two, yet the live subscription
        // must still win the canonical ranking.
        $this->assertTrue($cancelled->created_at->greaterThanOrEqualTo($active->created_at));

        $this->assertTrue($active->is($this->canonical($organization)));
    }

    // ── 2. Cash confirmation activates a checkout ─────────────────────────────

    public function test_cash_confirmation_activates_a_pending_checkout(): void
    {
        $organization = $this->organization();
        [$subscription, $invoice] = $this->checkout($organization);
        $this->assertSame(Subscription::STATUS_PENDING_PAYMENT, $subscription->status);

        app(InvoiceService::class)->confirmCashPayment($invoice->id, [
            'confirmed_by' => 'admin@example.test',
        ]);

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_cash_confirmation_cannot_activate_or_record_twice(): void
    {
        $organization = $this->organization();
        [$subscription, $invoice] = $this->checkout($organization);

        app(InvoiceService::class)->confirmCashPayment($invoice->id, []);

        $threw = false;
        try {
            app(InvoiceService::class)->confirmCashPayment($invoice->id, []);
        } catch (\Exception $e) {
            $threw = true;
        }

        $this->assertTrue($threw, 'A second confirmation must be rejected.');
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(1, InvoicePayment::where('invoice_id', $invoice->id)->count());
    }

    // ── 3. Manual verification activates a checkout ───────────────────────────

    public function test_manual_verification_activates_a_pending_checkout(): void
    {
        $organization = $this->organization();
        [$subscription, $invoice] = $this->checkout($organization);

        app(InvoiceService::class)->verifyManualPayment($invoice->id, [
            'verified_by' => 'admin@example.test',
            'reference'   => 'BANK-REF-1',
        ]);

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_manual_verification_cannot_activate_or_record_twice(): void
    {
        $organization = $this->organization();
        [$subscription, $invoice] = $this->checkout($organization);

        app(InvoiceService::class)->verifyManualPayment($invoice->id, []);

        $threw = false;
        try {
            app(InvoiceService::class)->verifyManualPayment($invoice->id, []);
        } catch (\Exception $e) {
            $threw = true;
        }

        $this->assertTrue($threw, 'A second verification must be rejected.');
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(1, InvoicePayment::where('invoice_id', $invoice->id)->count());
    }
}
