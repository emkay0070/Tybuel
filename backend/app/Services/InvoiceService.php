<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Subscription;
use App\Models\Plan;
use App\Models\PlatformPaymentMethod;
use App\Models\PlatformProduct;
use App\Models\Price;
use App\Models\ProviderCapacity;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * InvoiceService - Invoice generation and payment management
 * 
 * This service handles invoice generation, payment recording, and cash confirmation.
 * Invoices are the source of truth for subscription billing.
 */
class InvoiceService
{
    public function generateInvoice(array $data): Invoice
    {
        return DB::transaction(function () use ($data) {
            // Generate invoice number
            $invoiceNumber = $this->generateInvoiceNumber();

            $invoice = Invoice::create([
                'provider_id' => $data['provider_id'] ?? null,
                'subscription_id' => $data['subscription_id'] ?? null,
                'invoice_number' => $invoiceNumber,
                'status' => $data['status'] ?? 'pending',
                'currency' => $data['currency'] ?? 'UGX',
                'subtotal' => $data['subtotal'] ?? 0,
                'tax' => $data['tax'] ?? 0,
                'discount' => $data['discount'] ?? 0,
                'total' => $data['total'] ?? 0,
                'due_date' => $data['due_date'] ?? Carbon::now()->addDays(7),
                'line_items' => $data['line_items'] ?? [],
                'metadata' => $data['metadata'] ?? [],
            ]);

            return $invoice;
        });
    }

    public function generateSubscriptionInvoice(Subscription $subscription): Invoice
    {
        return DB::transaction(function () use ($subscription) {
            $plan = $subscription->plan;

            // Calculate amount based on billing cycle
            $amount = $subscription->billing_cycle === 'yearly'
                ? $plan->yearly_price
                : $plan->monthly_price;

            // Generate line items
            $lineItems = [
                [
                    'description' => "{$plan->name} Plan ({$subscription->billing_cycle})",
                    'quantity' => 1,
                    'unit_price' => $amount,
                    'total' => $amount,
                ],
            ];

            return $this->generateInvoice([
                // Invoices remain provider-keyed; resolve the Organization's
                // representative Provider to satisfy the legacy column.
                'provider_id' => $subscription->representativeProviderId(),
                'subscription_id' => $subscription->id,
                'subtotal' => $amount,
                'tax' => 0,
                'discount' => 0,
                'total' => $amount,
                'due_date' => Carbon::now()->addDays(7),
                'line_items' => $lineItems,
                'metadata' => [
                    'subscription_id' => $subscription->id,
                    'plan_id' => $plan->id,
                    'billing_cycle' => $subscription->billing_cycle,
                ],
            ]);
        });
    }

    /**
     * Draft a renewal invoice for a subscription.
     *
     * The invoice is created in the 'draft' state and remains mutable until
     * finalizeInvoice() freezes it, before any payment attempt. Billing is the
     * plan's base fee for the subscription's billing cycle: capacity overages
     * are sold as add-ons at purchase time (see draftAddOnInvoice), so they are
     * not re-priced on renewal.
     */
    public function draftRenewalInvoice(Subscription $subscription): Invoice
    {
        $plan = $subscription->plan;

        $amount = $subscription->billing_cycle === 'yearly'
            ? $plan->yearly_price
            : $plan->monthly_price;

        return $this->generateInvoice([
            // Invoices remain provider-keyed; resolve the Organization's
            // representative Provider to satisfy the legacy column.
            'provider_id'     => $subscription->representativeProviderId(),
            'subscription_id' => $subscription->id,
            'status'          => 'draft',
            'subtotal'        => $amount,
            'tax'             => 0,
            'discount'        => 0,
            'total'           => $amount,
            'due_date'        => Carbon::now()->addDays(7),
            'line_items'      => [
                [
                    'description' => "{$plan->name} Plan renewal ({$subscription->billing_cycle})",
                    'quantity'    => 1,
                    'unit_price'  => $amount,
                    'total'       => $amount,
                ],
            ],
            'metadata' => [
                'kind'            => 'renewal',
                'subscription_id' => $subscription->id,
                'plan_id'         => $plan->id,
                'billing_cycle'   => $subscription->billing_cycle,
            ],
        ]);
    }

    /**
     * Draft an add-on purchase invoice.
     *
     * Created in the 'draft' state; finalizeInvoice() freezes it before payment
     * is attempted. The add-on bills against the Provider's Organization-owned
     * subscription (invoices require a subscription), resolved through the
     * Provider's Organization.
     */
    public function draftAddOnInvoice(string $providerId, PlatformProduct $product, Price $price): Invoice
    {
        $provider = Provider::find($providerId);

        if (!$provider) {
            throw new \Exception("Cannot draft add-on invoice: provider {$providerId} not found.");
        }

        $subscription = $provider->subscription;

        if (!$subscription) {
            throw new \Exception("Cannot draft add-on invoice: no subscription found for provider {$providerId}'s organization.");
        }

        $amount = (float) $price->amount;
        $unitLabel = $product->resource?->unit_label ?? 'units';

        return $this->generateInvoice([
            'provider_id'     => $providerId,
            'subscription_id' => $subscription->id,
            'status'          => 'draft',
            'currency'        => $price->currency,
            'subtotal'        => $amount,
            'tax'             => 0,
            'discount'        => 0,
            'total'           => $amount,
            'due_date'        => Carbon::now()->addDay(),
            'line_items'      => [
                [
                    'description' => "{$product->name} ({$product->units} {$unitLabel})",
                    'quantity'    => 1,
                    'unit_price'  => $amount,
                    'total'       => $amount,
                ],
            ],
            'metadata' => [
                'kind'            => 'add_on',
                'product_code'    => $product->code,
                'resource_code'   => $product->resource_code,
                'units'           => $product->units,
                'subscription_id' => $subscription->id,
            ],
        ]);
    }

    /**
     * Finalize (freeze) a draft invoice: its amounts become immutable and it is
     * eligible for payment collection. Payment providers must NEVER be called on
     * a draft invoice, and a non-draft invoice must never be re-finalized.
     */
    public function finalizeInvoice(string $invoiceId): Invoice
    {
        return DB::transaction(function () use ($invoiceId) {
            $invoice = Invoice::findOrFail($invoiceId);

            if ($invoice->status !== 'draft') {
                throw new \Exception("Invoice {$invoice->invoice_number} has already been finalized.");
            }

            $invoice->update([
                'status'   => 'pending',
                'metadata' => array_merge($invoice->metadata ?? [], [
                    'finalized_at' => Carbon::now()->toIso8601String(),
                ]),
            ]);

            return $invoice->fresh();
        });
    }

    public function markAsPaid(string $invoiceId, string $paymentMethod, array $paymentData = []): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $paymentMethod, $paymentData) {
            $invoice = Invoice::findOrFail($invoiceId);

            // Create payment record
            $payment = InvoicePayment::create([
                'invoice_id' => $invoice->id,
                'status' => 'completed',
                'currency' => $invoice->currency,
                'amount' => $invoice->total,
                'payment_method' => $paymentMethod,
                'payment_gateway' => $paymentData['payment_gateway'] ?? null,
                'transaction_id' => $paymentData['transaction_id'] ?? null,
                'processed_at' => Carbon::now(),
                'gateway_response' => $paymentData['gateway_response'] ?? null,
                'metadata' => $paymentData['metadata'] ?? [],
            ]);

            // Update invoice status
            $invoice->update([
                'status' => 'paid',
                'paid_at' => Carbon::now(),
                'payment_method' => $paymentMethod,
            ]);

            // Activate subscription if exists
            if ($invoice->subscription_id) {
                $subscription = $invoice->subscription;
                if (in_array($subscription->status, ['trialing', 'past_due', Subscription::STATUS_PENDING_PAYMENT], true)) {
                    app(SubscriptionService::class)->activateSubscription($subscription->id);
                }
            }

            return $invoice->fresh();
        });
    }

    public function markAsPending(string $invoiceId, string $paymentMethod): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $paymentMethod) {
            $invoice = Invoice::findOrFail($invoiceId);

            // Create pending payment record
            $payment = InvoicePayment::create([
                'invoice_id' => $invoice->id,
                'status' => 'pending',
                'currency' => $invoice->currency,
                'amount' => $invoice->total,
                'payment_method' => $paymentMethod,
                'metadata' => [
                    'awaiting_confirmation' => true,
                ],
            ]);

            // Update invoice to pending (already pending by default)
            $invoice->update([
                'payment_method' => $paymentMethod,
            ]);

            return $invoice->fresh();
        });
    }

    public function confirmCashPayment(string $invoiceId, array $confirmationData): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $confirmationData) {
            $invoice = Invoice::findOrFail($invoiceId);

            if ($invoice->status === 'paid') {
                throw new \Exception('Invoice is already paid');
            }

            // Find or create pending payment
            $payment = InvoicePayment::where('invoice_id', $invoiceId)
                ->where('payment_method', 'cash')
                ->first();

            if (!$payment) {
                // Create new payment record for cash
                $payment = InvoicePayment::create([
                    'invoice_id' => $invoice->id,
                    'status' => 'pending',
                    'currency' => $invoice->currency,
                    'amount' => $invoice->total,
                    'payment_method' => 'cash',
                    'metadata' => [
                        'awaiting_confirmation' => true,
                    ],
                ]);
            }

            // Update payment to completed
            $payment->update([
                'status' => 'completed',
                'processed_at' => Carbon::now(),
                'metadata' => array_merge($payment->metadata ?? [], [
                    'confirmed_by' => $confirmationData['confirmed_by'] ?? null,
                    'confirmation_date' => Carbon::now()->toIso8601String(),
                    'reference' => $confirmationData['reference'] ?? null,
                    'notes' => $confirmationData['notes'] ?? null,
                ]),
            ]);

            // Mark invoice as paid
            $invoice->update([
                'status' => 'paid',
                'paid_at' => Carbon::now(),
                'payment_method' => 'cash',
            ]);

            // Activate subscription if exists
            if ($invoice->subscription_id) {
                $subscription = $invoice->subscription;
                if (in_array($subscription->status, ['trialing', 'past_due', Subscription::STATUS_PENDING_PAYMENT], true)) {
                    app(SubscriptionService::class)->activateSubscription($subscription->id);
                }
            }

            return $invoice->fresh();
        });
    }

    public function markAsFailed(string $invoiceId, string $reason): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $reason) {
            $invoice = Invoice::findOrFail($invoiceId);

            // Update pending payment to failed
            $payment = InvoicePayment::where('invoice_id', $invoiceId)
                ->where('status', 'pending')
                ->first();

            if ($payment) {
                $payment->update([
                    'status' => 'failed',
                    'metadata' => array_merge($payment->metadata ?? [], [
                        'failure_reason' => $reason,
                        'failed_at' => Carbon::now()->toIso8601String(),
                    ]),
                ]);
            }

            // Update invoice status
            $invoice->update([
                'status' => 'failed',
            ]);

            // Deactivate associated capacity records for add-on purchases
            $this->deactivateCapacityForInvoice($invoiceId);

            // Suspend subscription if exists
            if ($invoice->subscription_id) {
                $subscription = $invoice->subscription;
                if ($subscription->isActive()) {
                    app(SubscriptionService::class)->suspendSubscription($subscription->id, $reason);
                }
            }

            return $invoice->fresh();
        });
    }

    public function getInvoiceByNumber(string $invoiceNumber): ?Invoice
    {
        return Invoice::where('invoice_number', $invoiceNumber)->first();
    }

    public function getInvoicesByProvider(string $providerId): \Illuminate\Database\Eloquent\Collection
    {
        return Invoice::where('provider_id', $providerId)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function getPendingInvoices(): \Illuminate\Database\Eloquent\Collection
    {
        return Invoice::where('status', 'pending')
            ->where('due_date', '<=', Carbon::now())
            ->orderBy('due_date')
            ->get();
    }

    /**
     * Get active platform payment methods
     */
    public function getActivePaymentMethods(): \Illuminate\Database\Eloquent\Collection
    {
        return PlatformPaymentMethod::active()
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Get platform payment method by type
     */
    public function getPaymentMethodByType(string $type): ?PlatformPaymentMethod
    {
        return PlatformPaymentMethod::byType($type)->first();
    }

    /**
     * Initialize payment for invoice based on payment method type
     */
    public function initializePayment(string $invoiceId, string $paymentMethodType): array
    {
        $paymentMethod = $this->getPaymentMethodByType($paymentMethodType);

        if (!$paymentMethod || !$paymentMethod->is_active) {
            throw new \Exception('Payment method not available');
        }

        $invoice = Invoice::findOrFail($invoiceId);

        // Check verification mode and route accordingly
        switch ($paymentMethod->verification_mode) {
            case 'manual':
                // Mark as pending, awaiting admin verification
                $updatedInvoice = $this->markAsPending($invoiceId, $paymentMethod->type);
                return [
                    'status' => 'pending_verification',
                    'message' => 'Payment pending manual verification',
                    'invoice' => $updatedInvoice,
                    'payment_method' => $paymentMethod,
                    'details' => $paymentMethod->details,
                ];

            case 'automatic':
                // Would integrate with payment gateway API
                return [
                    'status' => 'requires_gateway',
                    'message' => 'Payment gateway integration required',
                    'invoice' => $invoice,
                    'payment_method' => $paymentMethod,
                ];

            case 'webhook':
                // Would integrate with webhook-based payment
                return [
                    'status' => 'requires_webhook',
                    'message' => 'Webhook-based payment integration required',
                    'invoice' => $invoice,
                    'payment_method' => $paymentMethod,
                ];

            default:
                throw new \Exception('Unknown verification mode');
        }
    }

    /**
     * Verify manual payment (admin action)
     */
    public function verifyManualPayment(string $invoiceId, array $verificationData): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $verificationData) {
            $invoice = Invoice::findOrFail($invoiceId);

            if ($invoice->status === 'paid') {
                throw new \Exception('Invoice is already paid');
            }

            // Find pending payment
            $payment = InvoicePayment::where('invoice_id', $invoiceId)
                ->where('status', 'pending')
                ->first();

            if (!$payment) {
                // Create payment record
                $payment = InvoicePayment::create([
                    'invoice_id' => $invoice->id,
                    'status' => 'pending',
                    'currency' => $invoice->currency,
                    'amount' => $invoice->total,
                    'payment_method' => $invoice->payment_method,
                    'metadata' => [
                        'awaiting_confirmation' => true,
                    ],
                ]);
            }

            // Update payment to completed
            $payment->update([
                'status' => 'completed',
                'processed_at' => Carbon::now(),
                'metadata' => array_merge($payment->metadata ?? [], [
                    'verified_by' => $verificationData['verified_by'] ?? null,
                    'verification_date' => Carbon::now()->toIso8601String(),
                    'reference' => $verificationData['reference'] ?? null,
                    'notes' => $verificationData['notes'] ?? null,
                ]),
            ]);

            // Mark invoice as paid
            $invoice->update([
                'status' => 'paid',
                'paid_at' => Carbon::now(),
            ]);

            // Activate subscription if exists
            if ($invoice->subscription_id) {
                $subscription = $invoice->subscription;
                if (in_array($subscription->status, ['trialing', 'past_due', Subscription::STATUS_PENDING_PAYMENT], true)) {
                    app(SubscriptionService::class)->activateSubscription($subscription->id);
                }
            }

            return $invoice->fresh();
        });
    }

    private function generateInvoiceNumber(): string
    {
        $prefix = 'INV';
        $date = Carbon::now()->format('Ymd');
        $sequence = Invoice::whereDate('created_at', Carbon::today())->count() + 1;

        return sprintf('%s-%s-%04d', $prefix, $date, $sequence);
    }

    /**
     * Deactivate capacity records associated with a failed invoice.
     * This ensures that failed add-on purchases don't contribute to capacity.
     */
    private function deactivateCapacityForInvoice(string $invoiceId): void
    {
        $invoice = Invoice::find($invoiceId);
        if (!$invoice || !$invoice->provider_id) {
            return;
        }

        // Find capacity records linked to this invoice
        $capacities = ProviderCapacity::forProvider($invoice->provider_id)
            ->whereJsonContains('metadata', ['first_purchase_invoice_id' => $invoiceId])
            ->orWhereJsonContains('metadata', ['last_purchase_invoice_id' => $invoiceId])
            ->get();

        foreach ($capacities as $capacity) {
            // If this was the first purchase, deactivate the entire record
            if (($capacity->metadata['first_purchase_invoice_id'] ?? null) === $invoiceId) {
                $capacity->update(['is_active' => false]);
            } else {
                // If this was a subsequent purchase, decrement the capacity
                $capacity->decrement('additional_capacity', $capacity->metadata['last_purchase_units'] ?? 0);
            }
        }
    }
}
