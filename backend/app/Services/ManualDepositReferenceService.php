<?php

namespace App\Services;

use App\Models\PlatformPaymentMethod;
use App\Models\PlatformPaymentReference;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Shared settlement-reference registry across Organization and Specialist
 * subscription payments into TYBUEL's configured collection accounts.
 *
 * - Settled deposits are globally unique per payment channel + destination +
 *   normalized reference across BOTH billing systems.
 * - Unverified customer submissions prevent duplicate spam on the same invoice,
 *   without permanently consuming a reference belonging to another customer.
 */
class ManualDepositReferenceService
{
    public function normalizeReference(PlatformPaymentMethod $method, string $rawReference): string
    {
        $trimmed = trim(preg_replace('/\s+/', ' ', $rawReference) ?? '');
        $upper = strtoupper($trimmed);

        $category = $method->method_category ?: $method->type;
        if (in_array($category, [PlatformPaymentMethod::CATEGORY_MTN_MOMO, PlatformPaymentMethod::CATEGORY_AIRTEL_MONEY], true)) {
            $normalized = preg_replace('/[\s\-\.]+/', '', $upper) ?? '';
        } else {
            $normalized = $upper;
        }

        if (strlen($normalized) < 4) {
            throw ValidationException::withMessages([
                'external_reference' => ['Please enter a valid transaction reference (at least 4 characters).'],
            ]);
        }

        return $normalized;
    }

    public function normalizeDestination(PlatformPaymentMethod $method): string
    {
        return strtoupper(trim(preg_replace('/\s+/', ' ', (string) $method->destination) ?? ''));
    }

    /**
     * Atomically register an unverified deposit reference claim inside the caller's DB transaction.
     *
     * @return array{normalized_reference: string, destination_snapshot: string, competing_unverified_claim: bool}
     *
     * @throws ValidationException
     * @throws ConflictHttpException
     */
    public function registerPendingSubmission(
        PlatformPaymentMethod $method,
        string $domain,
        string $invoiceId,
        string $paymentId,
        string $rawReference,
        ?string $connection = null
    ): array {
        $conn = $connection ?? DB::getDefaultConnection();
        $normalized = $this->normalizeReference($method, $rawReference);
        $destination = $this->normalizeDestination($method);
        $category = $method->method_category ?: $method->type;

        $alreadySettled = PlatformPaymentReference::on($conn)
            ->where('claim_state', PlatformPaymentReference::STATE_SETTLED)
            ->where('normalized_reference', $normalized)
            ->where(function ($q) use ($method, $category, $destination) {
                $q->where('platform_payment_method_id', $method->id);
                if ($destination !== '') {
                    $q->orWhere(function ($destQ) use ($category, $destination) {
                        $destQ->where('destination_snapshot', $destination);
                        if ($category) {
                            $destQ->where('method_category', $category);
                        }
                    });
                }
            })
            ->exists();

        if ($alreadySettled) {
            throw ValidationException::withMessages([
                'external_reference' => ['This transaction reference has already been verified for another invoice.'],
            ]);
        }

        $competingPending = PlatformPaymentReference::on($conn)
            ->where('claim_state', PlatformPaymentReference::STATE_PENDING_VERIFICATION)
            ->where('normalized_reference', $normalized)
            ->where('invoice_id', '!=', $invoiceId)
            ->where(function ($q) use ($method, $category, $destination) {
                $q->where('platform_payment_method_id', $method->id);
                if ($destination !== '') {
                    $q->orWhere(function ($destQ) use ($category, $destination) {
                        $destQ->where('destination_snapshot', $destination);
                        if ($category) {
                            $destQ->where('method_category', $category);
                        }
                    });
                }
            })
            ->exists();

        try {
            PlatformPaymentReference::on($conn)->create([
                'platform_payment_method_id' => $method->id,
                'method_category'            => $category,
                'destination_snapshot'       => $destination !== '' ? $destination : null,
                'normalized_reference'       => $normalized,
                'billing_domain'             => $domain,
                'invoice_id'                 => $invoiceId,
                'payment_id'                 => $paymentId,
                'claim_state'                => PlatformPaymentReference::STATE_PENDING_VERIFICATION,
            ]);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new ConflictHttpException(
                    'This transaction reference has already been submitted for this invoice and is awaiting verification.'
                );
            }
            throw $e;
        }

        return [
            'normalized_reference'       => $normalized,
            'destination_snapshot'       => $destination,
            'competing_unverified_claim' => $competingPending,
        ];
    }

    /**
     * Release an unverified claim (used on rejection or cancellation).
     */
    public function releasePendingForPayment(string $domain, string $paymentId, ?string $connection = null): void
    {
        $conn = $connection ?? DB::getDefaultConnection();

        PlatformPaymentReference::on($conn)
            ->where('billing_domain', $domain)
            ->where('payment_id', $paymentId)
            ->where('claim_state', PlatformPaymentReference::STATE_PENDING_VERIFICATION)
            ->update([
                'claim_state' => PlatformPaymentReference::STATE_RELEASED,
                'updated_at'  => Carbon::now(),
            ]);
    }

    /**
     * Read-only check for an existing settled claim that would collide with the
     * given reference. Used to detect conflicting transaction references BEFORE
     * attempting settlement, so a genuine received payment can be recorded for
     * reconciliation instead of being rejected inside an aborted transaction.
     */
    public function hasSettledConflict(
        PlatformPaymentMethod $method,
        string $rawReference,
        ?string $connection = null
    ): bool {
        $conn = $connection ?? DB::getDefaultConnection();
        $normalized = $this->normalizeReference($method, $rawReference);
        $destination = $this->normalizeDestination($method);
        $category = $method->method_category ?: $method->type;

        return PlatformPaymentReference::on($conn)
            ->where('claim_state', PlatformPaymentReference::STATE_SETTLED)
            ->where('normalized_reference', $normalized)
            ->where(function ($q) use ($method, $category, $destination) {
                $q->where('platform_payment_method_id', $method->id);
                if ($destination !== '') {
                    $q->orWhere(function ($destQ) use ($category, $destination) {
                        $destQ->where('destination_snapshot', $destination);
                        if ($category) {
                            $destQ->where('method_category', $category);
                        }
                    });
                }
            })
            ->exists();
    }

    /**
     * Atomically acquire settled ownership for a verified deposit across both billing systems.
     *
     * @throws ConflictHttpException
     */
    public function markSettled(
        PlatformPaymentMethod $method,
        string $domain,
        string $invoiceId,
        string $paymentId,
        string $rawReference,
        ?string $connection = null
    ): void {
        $conn = $connection ?? DB::getDefaultConnection();
        $normalized = $this->normalizeReference($method, $rawReference);
        $destination = $this->normalizeDestination($method);
        $category = $method->method_category ?: $method->type;
        $now = Carbon::now();

        try {
            $existing = PlatformPaymentReference::on($conn)
                ->where('billing_domain', $domain)
                ->where('payment_id', $paymentId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $existing->update([
                    'claim_state' => PlatformPaymentReference::STATE_SETTLED,
                    'settled_at'  => $now,
                ]);
            } else {
                PlatformPaymentReference::on($conn)->create([
                    'platform_payment_method_id' => $method->id,
                    'method_category'            => $category,
                    'destination_snapshot'       => $destination !== '' ? $destination : null,
                    'normalized_reference'       => $normalized,
                    'billing_domain'             => $domain,
                    'invoice_id'                 => $invoiceId,
                    'payment_id'                 => $paymentId,
                    'claim_state'                => PlatformPaymentReference::STATE_SETTLED,
                    'settled_at'                 => $now,
                ]);
            }
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new ConflictHttpException(
                    'This transaction reference has already been used to settle another subscription invoice.'
                );
            }
            throw $e;
        }
    }

    /**
     * Atomically acquire settled ownership for a verified payment gateway
     * transaction (using a gateway-specific namespace so it cannot collide
     * with manual deposit references or settle two invoices across domains).
     *
     * @throws ConflictHttpException
     */
    public function markGatewaySettled(
        string $gateway,
        string $domain,
        string $invoiceId,
        string $paymentId,
        string $rawTransactionId,
        ?string $connection = null
    ): void {
        $conn = $connection ?? DB::getDefaultConnection();
        $gatewayKey = strtolower(trim($gateway));
        $trimmed = strtoupper(trim($rawTransactionId));
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'transaction_id' => ['Gateway transaction identifier is required for settlement.'],
            ]);
        }

        $category = 'gateway_' . $gatewayKey;
        $destination = 'GATEWAY:' . strtoupper($gatewayKey);
        $normalized = strtoupper($gatewayKey) . ':' . $trimmed;
        $now = Carbon::now();

        try {
            PlatformPaymentReference::on($conn)->create([
                'platform_payment_method_id' => null,
                'method_category'            => $category,
                'destination_snapshot'       => $destination,
                'normalized_reference'       => $normalized,
                'billing_domain'             => $domain,
                'invoice_id'                 => $invoiceId,
                'payment_id'                 => $paymentId,
                'claim_state'                => PlatformPaymentReference::STATE_SETTLED,
                'settled_at'                 => $now,
            ]);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new ConflictHttpException(
                    'This gateway transaction has already been used to settle another invoice.'
                );
            }
            throw $e;
        }
    }
}
