<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\NotificationJob;
use App\Models\PaymentMethod;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformProduct;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Price;
use App\Models\PriceBook;
use App\Models\Provider;
use App\Models\ProviderCapacity;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\CapabilityResolver;
use App\Services\OrganizationService;
use Database\Seeders\PlatformProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 2 — Add-on commercial journey for the first client pilot.
 *
 * Locks the pilot-critical invariants for EXTRA_STAFF_SEAT / EXTRA_BRANCH:
 *  - the catalogue exposes only add-ons the platform fulfils end to end
 *    (unfulfilled SMS / AI / marketing / marketplace entries stay hidden
 *    and cannot be purchased)
 *  - purchase auth resolves the purchasing workspace through the caller's
 *    provider context (never by treating the user id as a provider id)
 *  - the manual-deposit channel drafts + finalizes an invoice and grants
 *    NOTHING until the Platform Owner verifies the payment
 *  - owner verification grants capacity EXACTLY once (idempotent on repeat
 *    approval), org-wide, without ever mutating the Organization subscription
 *  - gateway payment methods are scoped to the purchasing provider
 *  - quantity is validated and multiplied into the invoice and capacity
 *
 * Prices are NOT asserted beyond reading them from the price book: add-on
 * prices remain pending owner approval.
 */
class AddOnPurchaseJourneyTest extends TestCase
{
    use RefreshDatabase;

    private PlatformPaymentMethod $manualMethod;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $this->manualMethod = PlatformPaymentMethod::create([
            'name'              => 'MTN Mobile Money UGX',
            'type'              => 'mtn_momo_' . Str::random(4),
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

    // ── Catalogue integrity ───────────────────────────────────────────────────

    public function test_catalogue_exposes_only_fulfilled_add_on_products(): void
    {
        [$owner, , $provider1] = $this->createWorkspace();
        $this->seedCatalogue();

        Sanctum::actingAs($owner, ['*']);
        $response = $this->withHeader('X-Provider-Id', $provider1->id)
            ->getJson('/api/v1/add-ons')
            ->assertStatus(200);

        $rows = $response->json('data');
        $codes = array_column($rows, 'code');

        // Fulfilled add-ons are offered…
        $this->assertContains('EXTRA_STAFF_SEAT', $codes);
        $this->assertContains('EXTRA_BRANCH', $codes);

        // …unfulfilled catalogue entries are never exposed for sale.
        foreach (['SMS_500', 'SMS_1000', 'AI_500', 'AI_1000', 'MARKETING_PACK_5', 'MARKETPLACE_BOOST_MONTHLY'] as $retired) {
            $this->assertNotContains($retired, $codes, "Retired product {$retired} must not be offered.");
        }

        // Seat/branch capacity is sold as a one-time purchase (perpetual
        // capacity, no recurring charge engine) with a resolvable price.
        foreach ($rows as $row) {
            if (in_array($row['code'], ['EXTRA_STAFF_SEAT', 'EXTRA_BRANCH'], true)) {
                $this->assertSame('one_time', $row['billing_model']);
                $this->assertNotNull($row['price'], "Price missing for {$row['code']}.");
                $this->assertSame('UGX', $row['price']['currency']);
            }
        }
    }

    public function test_unfulfilled_product_cannot_be_purchased(): void
    {
        [$owner, , $provider1] = $this->createWorkspace();
        $this->seedCatalogue();

        Sanctum::actingAs($owner, ['*']);
        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/add-ons/purchase', [
                'product_code'    => 'SMS_500',
                'payment_channel' => 'manual_deposit',
            ])
            ->assertStatus(404);

        $this->assertSame(0, Invoice::where('provider_id', $provider1->id)->count());
    }

    // ── Purchase auth resolution ──────────────────────────────────────────────

    public function test_gateway_purchase_scopes_payment_methods_to_the_purchasing_provider(): void
    {
        [$owner, , $provider1] = $this->createWorkspace();
        $this->seedCatalogue();

        // A saved gateway method belonging to a DIFFERENT workspace must never
        // be chargeable by this caller (regression: the purchase endpoint used
        // to resolve providers from the raw user id).
        $otherOwner = User::factory()->create(['status' => 'active']);
        $otherOrg = app(OrganizationService::class)
            ->createForBusinessOwner($otherOwner, ['name' => 'Other Salon ' . Str::random(4)]);
        $otherProvider = Provider::create([
            'organization_id'  => $otherOrg->id,
            'provider_type_id' => ProviderType::byKey('salon')->firstOrFail()->id,
            'display_name'     => 'Other Salon',
            'slug'             => 'other-salon-' . Str::random(6),
            'status'           => 'active',
        ]);

        $foreignMethod = PaymentMethod::factory()
            ->forProvider($otherProvider)
            ->usingProvider('flutterwave')
            ->create();

        Sanctum::actingAs($owner, ['*']);
        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/add-ons/purchase', [
                'product_code'      => 'EXTRA_STAFF_SEAT',
                'payment_channel'   => 'gateway',
                'payment_method_id' => $foreignMethod->id,
            ])
            ->assertStatus(404);

        // No invoice may exist for a rejected method lookup.
        $this->assertSame(0, Invoice::where('provider_id', $provider1->id)->count());
    }

    // ── Manual deposit: invoice first, capacity only after verification ──────

    public function test_manual_deposit_purchase_finalizes_invoice_and_grants_nothing_before_verification(): void
    {
        [$owner, , $provider1, , , $subscription] = $this->createWorkspace();
        $this->seedCatalogue();

        Sanctum::actingAs($owner, ['*']);
        $response = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/add-ons/purchase', [
                'product_code'    => 'EXTRA_STAFF_SEAT',
                'payment_channel' => 'manual_deposit',
                'quantity'        => 3,
            ])
            ->assertStatus(201);

        $invoiceId = $response->json('invoice_id');
        $this->assertNotNull($invoiceId, 'Manual-deposit purchase must return the invoice id.');
        $this->assertSame(3, $response->json('quantity'));

        $invoice = Invoice::findOrFail($invoiceId);
        $unitPrice = (float) PlatformProduct::where('code', 'EXTRA_STAFF_SEAT')->firstOrFail()->priceFor()->amount;

        $this->assertSame('pending', $invoice->status);
        $this->assertSame('add_on', $invoice->metadata['kind']);
        $this->assertSame(3, (int) $invoice->metadata['quantity']);
        $this->assertSame(3, (int) $invoice->metadata['units']);
        $this->assertSame($subscription->id, $invoice->subscription_id);
        $this->assertSame($provider1->id, $invoice->provider_id);
        $this->assertEquals($unitPrice * 3, (float) $invoice->total);
        $this->assertSame(3, (int) $invoice->line_items[0]['quantity']);

        // Creating an invoice is NOT a purchase: no capacity, no purchase
        // history, no subscription mutation while funds are unverified.
        $this->assertSame(0, ProviderCapacity::count());
        $this->assertSame(0, UsageEvent::where('resource_code', 'PURCHASE_STAFF_SEAT')->count());
        $this->assertSame('trialing', $subscription->fresh()->status);

        // Input validation: quantity and channel are enforced.
        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/add-ons/purchase', [
                'product_code'    => 'EXTRA_BRANCH',
                'payment_channel' => 'manual_deposit',
                'quantity'        => 0,
            ])
            ->assertStatus(422);

        $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/add-ons/purchase', [
                'product_code'    => 'EXTRA_BRANCH',
                'payment_channel' => 'gateway',
            ])
            ->assertStatus(422);

        // The add-on invoice is visible in the Organization billing history.
        $invoices = $this->withHeader('X-Provider-Id', $provider1->id)
            ->getJson('/api/v1/membership/invoices')
            ->assertStatus(200)
            ->json('invoices');

        $listed = collect($invoices)->firstWhere('id', $invoiceId);
        $this->assertNotNull($listed, 'Add-on invoice must appear in membership invoice history.');
        $this->assertSame('add_on', $listed['billing_purpose']);
    }

    public function test_owner_verification_grants_capacity_exactly_once_org_wide_without_touching_the_subscription(): void
    {
        [$owner, , $provider1, $provider2, $plan, $subscription] = $this->createWorkspace();
        $this->seedCatalogue();

        $resolver = app(CapabilityResolver::class);

        // Base entitlements before any purchase.
        $this->assertSame(2, $resolver->limit($provider1->id, 'STAFF_SEAT'));
        $this->assertSame(2, $resolver->limit($provider2->id, 'STAFF_SEAT'));

        Sanctum::actingAs($owner, ['*']);
        $invoiceId = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson('/api/v1/add-ons/purchase', [
                'product_code'    => 'EXTRA_STAFF_SEAT',
                'payment_channel' => 'manual_deposit',
                'quantity'        => 3,
            ])
            ->assertStatus(201)
            ->json('invoice_id');

        $invoiceTotal = (float) Invoice::findOrFail($invoiceId)->total;

        // Customer submits the deposit reference against the add-on invoice.
        $paymentId = $this->withHeader('X-Provider-Id', $provider1->id)
            ->postJson("/api/v1/membership/invoices/{$invoiceId}/manual-deposit", [
                'payment_method_id'  => $this->manualMethod->id,
                'payer_name'         => 'Pilot Owner',
                'external_reference' => 'ADDON-REF-' . Str::random(6),
            ])
            ->assertStatus(201)
            ->json('payment.id');

        // Pending verification must never grant capacity early.
        $this->assertSame(0, ProviderCapacity::count());
        $this->assertSame(0, UsageEvent::where('resource_code', 'PURCHASE_STAFF_SEAT')->count());
        $this->assertSame('trialing', $subscription->fresh()->status);

        $admin = User::factory()->create(['status' => 'active']);
        $admin->platform_role = PlatformRole::PLATFORM_OWNER;

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$paymentId}/approve", [
            'verified_amount'          => $invoiceTotal,
            'confirmed_funds_received' => true,
        ])->assertStatus(200);

        // Invoice settled + payment verified.
        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(
            InvoicePayment::STATUS_VERIFIED,
            InvoicePayment::whereKey($paymentId)->firstOrFail()->status
        );

        // Capacity granted exactly once, perpetual (no silent expiry).
        $capacity = ProviderCapacity::where('provider_id', $provider1->id)
            ->where('resource_code', 'STAFF_SEAT')
            ->first();
        $this->assertNotNull($capacity, 'Verified payment must grant seat capacity.');
        $this->assertSame(3, (int) $capacity->additional_capacity);
        $this->assertTrue($capacity->is_active);
        $this->assertNull($capacity->expires_at);

        // Immutable purchase history — one event, invoice-scoped metadata.
        $events = UsageEvent::where('provider_id', $provider1->id)
            ->where('resource_code', 'PURCHASE_STAFF_SEAT')
            ->get();
        $this->assertCount(1, $events);
        $this->assertSame(3, (int) $events->first()->units);
        $this->assertSame($invoiceId, $events->first()->metadata['invoice_id'] ?? null);

        // Org-wide aggregation: BOTH providers of the Organization see the
        // purchased seats (base 2 + purchased 3 = 5).
        $this->assertSame(5, $resolver->limit($provider1->id, 'STAFF_SEAT'));
        $this->assertSame(5, $resolver->limit($provider2->id, 'STAFF_SEAT'));

        // The add-on settlement must NEVER mutate the Organization subscription.
        $subscription->refresh();
        $this->assertSame('trialing', $subscription->status);
        $this->assertSame($plan->id, $subscription->plan_id);

        // Customer notified once, with add-on wording (no subscription claims).
        $this->assertSame(
            1,
            NotificationJob::where('idempotency_key', "billing_addon_verified:organization:{$paymentId}:{$owner->email}")->count()
        );

        // Repeat approval is idempotent: no double capacity, no double event.
        $this->postJson("/api/v1/admin/platform-payments/submissions/organization/{$paymentId}/approve", [
            'verified_amount'          => $invoiceTotal,
            'confirmed_funds_received' => true,
        ])->assertStatus(200)->assertJsonPath('idempotent', true);

        $this->assertSame(
            3,
            (int) ProviderCapacity::where('provider_id', $provider1->id)
                ->where('resource_code', 'STAFF_SEAT')
                ->firstOrFail()
                ->additional_capacity
        );
        $this->assertSame(
            1,
            UsageEvent::where('provider_id', $provider1->id)
                ->where('resource_code', 'PURCHASE_STAFF_SEAT')
                ->count()
        );
        $this->assertSame(5, $resolver->limit($provider1->id, 'STAFF_SEAT'));
        $this->assertSame('trialing', $subscription->fresh()->status);
        $this->assertSame(
            1,
            NotificationJob::where('idempotency_key', "billing_addon_verified:organization:{$paymentId}:{$owner->email}")->count()
        );
    }

    // ── Test fixtures ─────────────────────────────────────────────────────────

    /**
     * Owner + Organization + two Providers (org-wide resources) + a trialing
     * Organization-owned subscription with base seat/branch entitlements.
     *
     * @return array{0: User, 1: \App\Models\Organization, 2: Provider, 3: Provider, 4: Plan, 5: Subscription}
     */
    private function createWorkspace(): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationService::class)->createForBusinessOwner($owner, [
            'name' => 'Pilot Salon ' . Str::random(4),
        ]);

        $salonType = ProviderType::byKey('salon')->firstOrFail();

        $provider1 = Provider::create([
            'organization_id'  => $organization->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Primary Pilot Salon',
            'slug'             => 'primary-pilot-' . Str::random(6),
            'status'           => 'active',
        ]);

        $provider2 = Provider::create([
            'organization_id'  => $organization->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'Branch Pilot Salon',
            'slug'             => 'branch-pilot-' . Str::random(6),
            'status'           => 'active',
        ]);

        // The owner works in provider1 only, so currentProvider() and the
        // X-Provider-Id header agree on the purchasing workspace.
        DB::table('provider_users')->insert([
            'id'              => (string) Str::uuid(),
            'provider_id'     => $provider1->id,
            'user_id'         => $owner->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $plan = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Pilot Plan',
            'slug'          => 'pilot-plan-' . Str::random(6),
            'monthly_price' => 50000,
            'yearly_price'  => 500000,
            'is_active'     => true,
        ]);

        $subscription = Subscription::create([
            'organization_id' => $organization->id,
            'plan_id'         => $plan->id,
            'status'          => 'trialing',
            'billing_cycle'   => 'monthly',
            'trial_ends_at'   => now()->addDays(14),
            'starts_at'       => now(),
        ]);

        $this->ensureQuotaEntitlement($plan, 'STAFF_SEAT', 2);
        $this->ensureQuotaEntitlement($plan, 'BRANCH', 1);

        return [$owner, $organization, $provider1, $provider2, $plan, $subscription];
    }

    private function ensureQuotaEntitlement(Plan $plan, string $code, int $limit): void
    {
        DB::table('billing_resources')->updateOrInsert(
            ['code' => $code],
            [
                'id'         => (string) Str::uuid(),
                'name'       => $code,
                'type'       => 'quota',
                'unit_label' => strtolower(str_replace('_', ' ', $code)),
                'is_active'  => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        PlanEntitlement::updateOrCreate(
            ['plan_id' => $plan->id, 'resource_code' => $code],
            ['limit' => $limit, 'reset_period' => 'never', 'is_active' => true]
        );
    }

    /**
     * Seed the pilot product catalogue + Uganda price book prices.
     */
    private function seedCatalogue(): void
    {
        $this->seed(PlatformProductSeeder::class);

        $priceBook = PriceBook::firstOrCreate(
            ['code' => 'uganda_default'],
            [
                'name'       => 'Uganda — Default Pricing',
                'currency'   => 'UGX',
                'is_default' => true,
                'is_active'  => true,
            ]
        );

        foreach (['EXTRA_STAFF_SEAT', 'EXTRA_BRANCH'] as $code) {
            $product = PlatformProduct::where('code', $code)->firstOrFail();

            Price::firstOrCreate(
                ['product_id' => $product->id, 'price_book_id' => $priceBook->id],
                ['amount' => $code === 'EXTRA_STAFF_SEAT' ? 15000 : 40000, 'currency' => 'UGX', 'is_active' => true]
            );
        }
    }
}
