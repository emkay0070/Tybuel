<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\ProviderCapacity;
use App\Models\UsageEvent;

/**
 * Grants purchased add-on capacity exactly once per paid add-on invoice.
 *
 * Both payment paths route through this service:
 *  - Flutterwave gateway success (AddOnPurchaseController::purchase)
 *  - Platform Owner manual-deposit verification (PlatformPaymentVerificationService)
 *
 * Invariants enforced here:
 *  - Capacity only after authoritative payment: callers invoke this only once
 *    the invoice is authoritatively paid (gateway success or owner approval).
 *  - No duplicate capacity: every ProviderCapacity row records the invoice ids
 *    that already granted capacity in metadata.activated_invoice_ids, so
 *    retries, double approvals and replays can never grant twice.
 *  - Org-scoped rows: capacity is written against the purchasing Provider;
 *    CapabilityResolver aggregates STAFF_SEAT/BRANCH across the Organization.
 *  - No silent expiry: purchased seat/branch capacity is perpetual.
 */
class AddOnActivationService
{
    /**
     * Grant capacity for a paid add-on invoice.
     *
     * @param string|null $connection Run on this connection so the grant joins
     *        the caller's transaction (manual-deposit approval runs on the
     *        administration connection inside its verification transaction).
     * @return bool true when this call granted capacity, false when it was
     *        already granted or the invoice is not an add-on invoice.
     */
    public function activateFromInvoice(Invoice $invoice, ?string $connection = null): bool
    {
        $meta = $invoice->metadata ?? [];

        if (($meta['kind'] ?? null) !== 'add_on') {
            return false;
        }

        $providerId = $invoice->provider_id;
        $resourceCode = $meta['resource_code'] ?? null;
        $productCode = $meta['product_code'] ?? null;
        $productName = $meta['product_name'] ?? $productCode;
        $units = (int) ($meta['units'] ?? 0);

        if (!$providerId || !$resourceCode || !$productCode || $units <= 0) {
            return false;
        }

        $capacity = $this->findCapacity($providerId, $resourceCode, $connection);

        $activatedIds = array_map(
            'strval',
            is_array($capacity->metadata['activated_invoice_ids'] ?? null)
                ? $capacity->metadata['activated_invoice_ids']
                : []
        );

        if (in_array((string) $invoice->id, $activatedIds, true)) {
            return false;
        }

        $activatedIds[] = (string) $invoice->id;

        if ($capacity->exists) {
            $capacity->additional_capacity = (int) $capacity->additional_capacity + $units;
            $capacity->is_active = true;
            $capacity->expires_at = null;
            $capacity->metadata = array_merge($capacity->metadata ?? [], [
                'activated_invoice_ids' => $activatedIds,
                'last_activation'       => [
                    'invoice_id'   => (string) $invoice->id,
                    'product_code' => $productCode,
                    'units'        => $units,
                    'granted_at'   => now()->toIso8601String(),
                ],
            ]);
            $capacity->save();
        } else {
            $capacity->provider_id = $providerId;
            $capacity->resource_code = $resourceCode;
            $capacity->additional_capacity = $units;
            $capacity->expires_at = null;
            $capacity->is_active = true;
            $capacity->metadata = [
                'activated_invoice_ids'     => [(string) $invoice->id],
                'first_purchase_invoice_id' => (string) $invoice->id,
                'first_purchase_date'       => now()->toIso8601String(),
                'product_code'              => $productCode,
            ];
            $capacity->save();
        }

        // Immutable purchase history — recorded only when capacity was granted,
        // which keeps it 1:1 with the idempotency guard above.
        $event = new UsageEvent([
            'provider_id'     => $providerId,
            'subscription_id' => $invoice->subscription_id,
            'resource_code'   => 'PURCHASE_' . $resourceCode,
            'units'           => $units,
            'metadata'        => [
                'product_code' => $productCode,
                'product_name' => $productName,
                'invoice_id'   => (string) $invoice->id,
                'amount_paid'  => (float) $invoice->total,
                'currency'     => $invoice->currency,
            ],
            'occurred_at'     => now(),
        ]);

        if ($connection) {
            $event->setConnection($connection);
        }

        $event->save();

        return true;
    }

    private function findCapacity(string $providerId, string $resourceCode, ?string $connection): ProviderCapacity
    {
        $query = $connection
            ? ProviderCapacity::on($connection)
            : ProviderCapacity::query();

        $capacity = $query
            ->where('provider_id', $providerId)
            ->where('resource_code', $resourceCode)
            ->lockForUpdate()
            ->first();

        // Unsaved placeholder when no capacity row exists yet for this resource.
        return $capacity ?: new ProviderCapacity();
    }
}
