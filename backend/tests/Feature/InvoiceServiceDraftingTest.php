<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformProduct;
use App\Models\Price;
use App\Models\PriceBook;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * InvoiceServiceDraftingTest — verification of the draft → finalize invoice
 * lifecycle used by subscription renewal (ProcessSubscriptionRenewals) and
 * add-on purchase (AddOnPurchaseController).
 *
 * Regression coverage for the three previously-missing InvoiceService methods:
 * draftRenewalInvoice(), draftAddOnInvoice(), finalizeInvoice().
 */
class InvoiceServiceDraftingTest extends TestCase
{
    use RefreshDatabase;

    private InvoiceService $invoiceService;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );

        $this->invoiceService = app(InvoiceService::class);
    }

    public function test_renewal_invoice_drafts_then_finalizes_to_pending()
    {
        [$organization, $subscription, $provider] = $this->organizationWithSubscription();

        $invoice = $this->invoiceService->draftRenewalInvoice($subscription);

        $this->assertSame('draft', $invoice->status);
        $this->assertSame($subscription->id, $invoice->subscription_id);
        // Invoices stay provider-keyed via the Organization's representative Provider.
        $this->assertSame($provider->id, $invoice->provider_id);
        $this->assertEquals(50000, (float) $invoice->total);
        $this->assertStringContainsString('renewal', $invoice->line_items[0]['description']);

        $finalized = $this->invoiceService->finalizeInvoice($invoice->id);

        $this->assertSame('pending', $finalized->status);
        $this->assertNotNull($finalized->metadata['finalized_at'] ?? null);
    }

    public function test_finalizing_an_invoice_twice_is_rejected()
    {
        [, $subscription] = $this->organizationWithSubscription();

        $invoice = $this->invoiceService->draftRenewalInvoice($subscription);
        $this->invoiceService->finalizeInvoice($invoice->id);

        $this->expectException(\Exception::class);
        $this->invoiceService->finalizeInvoice($invoice->id);
    }

    public function test_add_on_invoice_drafts_then_finalizes_against_the_org_subscription()
    {
        [$organization, $subscription, $provider] = $this->organizationWithSubscription();

        $product = PlatformProduct::create([
            'code'          => 'SMS_500',
            'name'          => '500 SMS Pack',
            'resource_code' => 'SMS',
            'type'          => 'prepaid',
            'billing_model' => 'one_time',
            'units'         => 500,
            'is_active'     => true,
        ]);

        $priceBook = PriceBook::create([
            'code'       => 'uganda_default',
            'name'       => 'Uganda — Default Pricing',
            'currency'   => 'UGX',
            'is_default' => true,
            'is_active'  => true,
        ]);

        $price = Price::create([
            'product_id'    => $product->id,
            'price_book_id' => $priceBook->id,
            'amount'        => 12000,
            'currency'      => 'UGX',
            'is_active'     => true,
        ]);

        $invoice = $this->invoiceService->draftAddOnInvoice($provider->id, $product, $price);

        $this->assertSame('draft', $invoice->status);
        // Add-ons bill against the Provider's Organization-owned subscription.
        $this->assertSame($subscription->id, $invoice->subscription_id);
        $this->assertSame($provider->id, $invoice->provider_id);
        $this->assertSame('UGX', $invoice->currency);
        $this->assertEquals(12000, (float) $invoice->total);

        $finalized = $this->invoiceService->finalizeInvoice($invoice->id);

        $this->assertSame('pending', $finalized->status);
    }

    public function test_add_on_invoice_requires_a_provider_subscription()
    {
        // Factory-created Provider gets an Organization but no subscription.
        $provider = Provider::factory()->create();

        $product = PlatformProduct::create([
            'code'          => 'SMS_100',
            'name'          => '100 SMS Pack',
            'resource_code' => 'SMS',
            'type'          => 'prepaid',
            'billing_model' => 'one_time',
            'units'         => 100,
            'is_active'     => true,
        ]);

        $price = Price::create([
            'product_id'    => $product->id,
            'price_book_id' => PriceBook::create([
                'code'       => 'uganda_default',
                'name'       => 'Uganda — Default Pricing',
                'currency'   => 'UGX',
                'is_default' => true,
                'is_active'  => true,
            ])->id,
            'amount'        => 3000,
            'currency'      => 'UGX',
            'is_active'     => true,
        ]);

        $this->expectException(\Exception::class);
        $this->invoiceService->draftAddOnInvoice($provider->id, $product, $price);
    }

    /**
     * @return array{0: Organization, 1: Subscription, 2: Provider}
     */
    private function organizationWithSubscription(): array
    {
        $plan = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Professional',
            'slug'          => 'professional-' . uniqid(),
            'monthly_price' => 50000,
            'yearly_price'  => 500000,
            'is_active'     => true,
        ]);

        $organization = Organization::factory()->create();

        $subscription = Subscription::create([
            'organization_id' => $organization->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now(),
        ]);

        $provider = Provider::factory()->forOrganization($organization)->create();

        return [$organization, $subscription, $provider];
    }
}
