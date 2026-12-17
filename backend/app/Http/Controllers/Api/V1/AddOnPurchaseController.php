<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\PlatformProduct;
use App\Services\AddOnActivationService;
use App\Services\CapabilityResolver;
use App\Services\InvoiceService;
use App\Services\Payments\PaymentManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AddOnPurchaseController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly PaymentManager $paymentManager,
        private readonly CapabilityResolver $capabilityResolver,
        private readonly AddOnActivationService $addOnActivation
    ) {}

    /**
     * List all available add-on products the salon can purchase.
     * Prices are resolved from the default price book (UGX for Uganda).
     *
     * Inactive products (retired/unfulfilled catalogue entries such as SMS or
     * marketing packs) are never returned — incomplete add-ons must not be
     * exposed for sale.
     *
     * GET /api/v1/billing/add-ons
     */
    public function index(Request $request): JsonResponse
    {
        $products = PlatformProduct::active()
            ->where(function ($query) {
                $query->where('type', 'prepaid')
                      ->orWhere('type', 'add_on');
            })
            ->ordered()
            ->with(['prices' => function ($q) {
                $q->active()
                  ->whereHas('priceBook', fn ($pb) => $pb->where('is_default', true)->active());
            }])
            ->get()
            ->map(function ($product) {
                $price = $product->prices->first();
                return [
                    'code'          => $product->code,
                    'name'          => $product->name,
                    'description'   => $product->description,
                    'resource_code' => $product->resource_code,
                    'units'         => $product->units,
                    'type'          => $product->type,
                    'billing_model' => $product->billing_model,
                    'price'         => $price ? [
                        'amount'   => (float) $price->amount,
                        'currency' => $price->currency,
                        'formatted' => $price->formatted(),
                    ] : null,
                ];
            });

        return response()->json(['data' => $products]);
    }

    /**
     * Purchase an add-on product.
     *
     * Two payment channels:
     *  - gateway:        charge a saved payment method through Flutterwave;
     *                    capacity is granted in the same transaction as the
     *                    successful charge.
     *  - manual_deposit: draft + finalize the invoice and return it so the
     *                    customer can submit a deposit reference; capacity is
     *                    granted only after the Platform Owner verifies the
     *                    payment (PlatformPaymentVerificationService).
     *
     * POST /api/v1/billing/add-ons/purchase
     */
    public function purchase(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_code'      => 'required|string|exists:platform_products,code',
            'payment_channel'   => 'sometimes|nullable|in:gateway,manual_deposit',
            'payment_method_id' => 'nullable|exists:payment_methods,id',
            'quantity'          => 'nullable|integer|min:1|max:50',
        ]);

        // The authenticated principal is a User; the purchasing workspace comes
        // from the provider.context middleware (X-Provider-Id validated against
        // the caller's own provider relationships), falling back to the most
        // recently established provider relationship. Never treat the user id
        // as a provider id.
        $provider = $request->attributes->get('provider')
            ?? auth()->user()?->currentProvider();

        if (!$provider) {
            return response()->json([
                'success' => false,
                'message' => 'No business workspace is available for this account.',
            ], 409);
        }

        $channel = $validated['payment_channel']
            ?? (!empty($validated['payment_method_id']) ? 'gateway' : 'manual_deposit');

        if ($channel === 'gateway' && empty($validated['payment_method_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'A saved payment method is required for gateway payment.',
            ], 422);
        }

        $product = PlatformProduct::where('code', $validated['product_code'])
            ->where('is_active', true)
            ->firstOrFail();

        $quantity = (int) ($validated['quantity'] ?? 1);

        // Resolve per-unit price from the default price book.
        $price = $product->priceFor('uganda_default');

        if (!$price) {
            return response()->json([
                'success' => false,
                'message' => 'No pricing available for this product in your region.',
            ], 422);
        }

        if ($channel === 'manual_deposit') {
            return $this->createManualDepositInvoice($provider->id, $product, $price, $quantity);
        }

        return $this->chargeGateway($request, $provider, $product, $price, $quantity, (string) $validated['payment_method_id']);
    }

    /**
     * Draft + finalize the add-on invoice and hand it back for manual deposit
     * submission. No capacity is granted here — only after the Platform Owner
     * verifies the deposited funds.
     */
    private function createManualDepositInvoice(
        string $providerId,
        PlatformProduct $product,
        $price,
        int $quantity
    ): JsonResponse {
        DB::beginTransaction();

        try {
            $invoice = $this->invoiceService->draftAddOnInvoice($providerId, $product, $price, $quantity);
            $invoice = $this->invoiceService->finalizeInvoice($invoice->id);

            DB::commit();

            Log::info('AddOnPurchase: manual deposit invoice created', [
                'provider_id'  => $providerId,
                'product_code' => $product->code,
                'quantity'     => $quantity,
                'invoice_id'   => $invoice->id,
            ]);

            return response()->json([
                'success'         => true,
                'payment_channel' => 'manual_deposit',
                'message'         => "Invoice {$invoice->invoice_number} created. Submit your deposit with this invoice reference to complete payment.",
                'invoice_id'      => $invoice->id,
                'invoice_number'  => $invoice->invoice_number,
                'amount_due'      => (float) $invoice->total,
                'currency'        => $invoice->currency,
                'quantity'        => $quantity,
                'units'           => $product->units * $quantity,
                'resource'        => $product->resource_code,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('AddOnPurchase: manual deposit invoice failed', [
                'provider_id'  => $providerId,
                'product_code' => $product->code,
                'error'        => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not create the add-on invoice. Please try again.',
            ], 500);
        }
    }

    /**
     * Charge a saved payment method through the configured gateway and grant
     * capacity atomically with the successful charge.
     */
    private function chargeGateway(
        Request $request,
        $provider,
        PlatformProduct $product,
        $price,
        int $quantity,
        string $paymentMethodId
    ): JsonResponse {
        $paymentMethod = PaymentMethod::where('id', $paymentMethodId)
            ->where('provider_id', $provider->id)
            ->where('is_active', true)
            ->firstOrFail();

        DB::beginTransaction();

        try {
            // ── Step 1: Draft invoice ─────────────────────────────────
            $invoice = $this->invoiceService->draftAddOnInvoice(
                providerId: $provider->id,
                product: $product,
                price: $price,
                quantity: $quantity
            );

            // ── Step 2: Freeze invoice ────────────────────────────────
            $invoice = $this->invoiceService->finalizeInvoice($invoice->id);

            // ── Step 3: Attempt payment ───────────────────────────────
            $gateway = $this->paymentManager->getProvider($paymentMethod->provider);

            if (!$gateway) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => "Payment provider '{$paymentMethod->provider}' is not available.",
                ], 422);
            }

            $result = $gateway->attemptInvoiceCollection($invoice, $paymentMethod);

            if (!$result->success) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $result->message ?? 'Payment failed. Please try again.',
                    'reference' => $result->providerReference,
                ], 402);
            }

            // ── Step 4: Mark invoice paid ─────────────────────────────
            $this->invoiceService->markAsPaid($invoice->id, $result->transactionId, $paymentMethod->provider);

            // ── Step 5: Grant capacity (idempotent, invoice-scoped) ───
            $invoice->refresh();
            $granted = $this->addOnActivation->activateFromInvoice($invoice);

            // Clear capability cache so new capacity is reflected immediately
            $this->capabilityResolver->clearCache($provider->id);

            DB::commit();

            Log::info('AddOnPurchase: completed', [
                'provider_id'  => $provider->id,
                'product_code' => $product->code,
                'quantity'     => $quantity,
                'units'        => $product->units * $quantity,
                'invoice_id'   => $invoice->id,
                'capacity_granted' => $granted,
            ]);

            return response()->json([
                'success'     => true,
                'message'     => "{$product->name} purchased successfully. " . ($product->units * $quantity) . ' ' . (isset($product->resource->unit_label) ? $product->resource->unit_label : 'units') . ' have been added to your account.',
                'invoice_id'  => $invoice->id,
                'units_added' => $product->units * $quantity,
                'resource'    => $product->resource_code,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('AddOnPurchase: failed', [
                'provider_id'  => $provider->id,
                'product_code' => $product->code,
                'error'        => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Purchase failed. Please try again.',
            ], 500);
        }
    }
}
