<?php

namespace Tests\Feature;

use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\PlatformPaymentService;
use App\Services\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * M7 Phase 2 — abandoned-checkout sweep.
 *
 * `subscriptions:prune-abandoned-checkouts` / SubscriptionService::expireAbandonedCheckouts()
 * retires Organization-owned `pending_payment` checkouts that were started but
 * never paid within the grace window. It must be exact at the boundary,
 * idempotent under repeated runs, safe against a concurrent verified payment,
 * and must never touch paid, trialing or genuinely overdue subscriptions, delete
 * business data, or leak across Organizations.
 *
 * Checkouts are produced through the real checkout service (with the payment
 * gateway mocked) so each fixture carries a real Organization, subscription and
 * invoice — exactly what the sweep sees in production.
 */
class AbandonedCheckoutSweepTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $providerMock;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $this->providerMock = Mockery::mock(PaymentProviderInterface::class);
        $this->providerMock->shouldReceive('getProviderName')->andReturn('flutterwave');
        $this->providerMock
            ->shouldReceive('initializePayment')
            ->andReturnUsing(fn (array $data) => [
                'success'            => true,
                'reference'          => $data['reference'],
                'provider_reference' => 'FLW-CHG-0001',
                'payment_link'       => 'https://pay.example.test/checkout',
            ]);

        $this->app->instance(PaymentProviderInterface::class, $this->providerMock);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function plan(): Plan
    {
        return Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Sweep Test Plan',
            'slug'          => 'sweep-test-' . uniqid(),
            'monthly_price' => 50000,
            'yearly_price'  => 500000,
            'is_active'     => true,
        ]);
    }

    private function organization(): Organization
    {
        return Organization::factory()->create();
    }

    /** Start a real checkout and return its (unpaid) subscription. */
    private function pendingCheckout(Organization $organization): Subscription
    {
        $result = app(PlatformPaymentService::class)
            ->startSubscriptionCheckout($organization, $this->plan()->id, 'monthly', 'owner@example.test');

        return Subscription::findOrFail($result['subscription_id']);
    }

    /** Force a subscription's age so the sweep's grace window can be exercised. */
    private function age(Subscription $subscription, Carbon $createdAt): void
    {
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function sweep(int $graceHours = SubscriptionService::ABANDONED_CHECKOUT_GRACE_HOURS): int
    {
        return app(SubscriptionService::class)->expireAbandonedCheckouts($graceHours);
    }

    /** A subscription in an arbitrary (non-checkout) status, directly created. */
    private function subscriptionWithStatus(Organization $organization, string $status): Subscription
    {
        return Subscription::create([
            'organization_id' => $organization->id,
            'plan_id'         => $this->plan()->id,
            'status'          => $status,
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(30),
        ]);
    }

    // ── Boundary ──────────────────────────────────────────────────────────────

    public function test_a_checkout_older_than_the_grace_window_is_abandoned_and_history_is_preserved(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $organization = $this->organization();
        $subscription = $this->pendingCheckout($organization);
        $this->age($subscription, now()->subHours(25));

        $invoice = Invoice::where('subscription_id', $subscription->id)->sole();

        $this->assertSame(1, $this->sweep());

        $this->assertSame(Subscription::STATUS_ABANDONED, $subscription->fresh()->status);

        // History is preserved — nothing is deleted.
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id]);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]);
        $this->assertNotNull(Organization::find($organization->id));

        // The transition is recorded on the subscription timeline.
        $this->assertSame(
            1,
            BillingEvent::where('subscription_id', $subscription->id)->where('type', 'checkout_abandoned')->count()
        );
    }

    public function test_a_checkout_within_the_grace_window_is_left_untouched(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $organization = $this->organization();
        $subscription = $this->pendingCheckout($organization);
        $this->age($subscription, now()->subHours(23));

        $this->assertSame(0, $this->sweep());

        $this->assertSame(Subscription::STATUS_PENDING_PAYMENT, $subscription->fresh()->status);
    }

    public function test_the_grace_boundary_is_exact(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $atBoundary = $this->pendingCheckout($this->organization());
        $this->age($atBoundary, now()->subHours(24));            // exactly the window → retired

        $justInside = $this->pendingCheckout($this->organization());
        $this->age($justInside, now()->subHours(24)->addMinute()); // one minute younger → kept

        $this->assertSame(1, $this->sweep());

        $this->assertSame(Subscription::STATUS_ABANDONED, $atBoundary->fresh()->status);
        $this->assertSame(Subscription::STATUS_PENDING_PAYMENT, $justInside->fresh()->status);
    }

    // ── Retries / idempotency ─────────────────────────────────────────────────

    public function test_repeated_sweeps_are_idempotent(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $subscription = $this->pendingCheckout($this->organization());
        $this->age($subscription, now()->subHours(48));

        $this->assertSame(1, $this->sweep(), 'First sweep should retire the stale checkout.');
        $this->assertSame(0, $this->sweep(), 'A repeated sweep must not re-process it.');

        $this->assertSame(Subscription::STATUS_ABANDONED, $subscription->fresh()->status);
        $this->assertSame(
            1,
            BillingEvent::where('subscription_id', $subscription->id)->where('type', 'checkout_abandoned')->count(),
            'The transition must be recorded exactly once.'
        );
    }

    public function test_a_checkout_activated_by_a_verified_payment_is_not_abandoned(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $subscription = $this->pendingCheckout($this->organization());
        $this->age($subscription, now()->subHours(48));

        // A payment is verified in the meantime and activates the checkout.
        Subscription::whereKey($subscription->id)->update(['status' => 'active']);

        $this->assertSame(0, $this->sweep());

        $this->assertSame('active', $subscription->fresh()->status);
    }

    // ── Exclusions ────────────────────────────────────────────────────────────

    public function test_paid_trialing_and_past_due_subscriptions_are_never_swept(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        // Live statuses are exclusive per Organization, so use one Organization each.
        $active = $this->subscriptionWithStatus($this->organization(), 'active');
        $trialing = $this->subscriptionWithStatus($this->organization(), 'trialing');
        $pastDue = $this->subscriptionWithStatus($this->organization(), 'past_due');

        foreach ([$active, $trialing, $pastDue] as $subscription) {
            $this->age($subscription, now()->subDays(30));
        }

        $this->assertSame(0, $this->sweep());

        $this->assertSame('active', $active->fresh()->status);
        $this->assertSame('trialing', $trialing->fresh()->status);
        $this->assertSame('past_due', $pastDue->fresh()->status);
    }

    public function test_the_sweep_is_scoped_to_the_stale_organization_only(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $staleOrg = $this->organization();
        $stale = $this->pendingCheckout($staleOrg);
        $this->age($stale, now()->subHours(48));

        $freshOrg = $this->organization();
        $fresh = $this->pendingCheckout($freshOrg);
        $this->age($fresh, now()->subHours(1));

        $this->assertSame(1, $this->sweep());

        $this->assertSame(Subscription::STATUS_ABANDONED, $stale->fresh()->status);
        $this->assertSame(Subscription::STATUS_PENDING_PAYMENT, $fresh->fresh()->status);
    }

    public function test_the_command_retires_abandoned_checkouts(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $subscription = $this->pendingCheckout($this->organization());
        $this->age($subscription, now()->subHours(48));

        $this->artisan('subscriptions:prune-abandoned-checkouts')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_ABANDONED, $subscription->fresh()->status);
    }
}
