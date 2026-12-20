<?php

namespace App\Services\Finance;

use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Snapshot amounts are final booked prices. The appointment and slot expiry are not invoice deadlines. */
final class BookingObligations
{
    public const VOID = ['cancelled','canceled','void','voided','rejected','expired','no_show'];

    public function bookings(string $provider, ?string $location)
    {
        return Booking::where('provider_id', $provider)
            ->when($location, fn ($q) => $q->where('location_id', $location))
            ->whereNotIn('status', self::VOID)
            ->with(['transactions' => fn ($q) => $q->where('provider_id', $provider)]);
    }

    public function classify(Booking $booking): array
    {
        $snapshot = $booking->payment_snapshot ?? [];
        $currency = $snapshot['currency'] ?? null;
        $void = in_array($booking->status, self::VOID, true);
        $unknown = ['currency'=>$currency, 'total'=>null, 'paid'=>null, 'remaining'=>null,
            'advance'=>null, 'due'=>$void ? 0 : null, 'not_due'=>null, 'payment'=>'unknown',
            'status'=>$void ? 'void' : 'review'];
        if ($void || !preg_match('/^[A-Z]{3}$/', $currency ?? '') || !isset($snapshot['totalAmount'])) return $unknown;
        try {
            $total = FinanceAnalyticsService::cents($snapshot['totalAmount']);
            if ($total < 0) return $unknown;
            $unknown['total'] = $total / 100;
            $paid = $receipts = 0;
            foreach ($booking->transactions as $row) {
                if (!in_array($row->status, ['completed','paid'], true)) continue;
                if ($row->provider_id !== $booking->provider_id || $row->currency !== $currency ||
                    !$row->paid_at || !isset($row->gross_amount) ||
                    ($row->customer_id && $row->customer_id !== $booking->customer_id) ||
                    ($row->metadata['location_id'] ?? $booking->location_id) !== $booking->location_id) return $unknown;
                $amount = FinanceAnalyticsService::cents($row->gross_amount);
                if ($row->type === 'payment' && $amount >= 0) {
                    $paid += $amount;
                    $receipts += $amount;
                } elseif (in_array($row->type, ['refund','reversal'], true)) {
                    $paid -= abs($amount);
                } else {
                    // No signed allocation contract exists for standalone adjustments.
                    return $unknown;
                }
            }
            if ($paid < 0 || (!$receipts && ($booking->amount_paid > 0 ||
                in_array($booking->payment_status, ['paid','partially_paid','refunded'], true)))) return $unknown;
            $remaining = max(0, $total - $paid);
            $delivered = $booking->status === 'completed';
            $required = $booking->deposit_required || ($snapshot['paymentRequiredAtBooking'] ?? false)
                || ($snapshot['customerAction'] ?? null) === 'pay_now';
            $advance = 0;
            if (!$delivered && $required && $remaining) {
                $amount = $snapshot['amountDueNow'] ?? $booking->amount_due;
                if (!is_numeric($amount)) return $unknown;
                $requiredAmount = FinanceAnalyticsService::cents($amount);
                if ($requiredAmount <= 0 || $requiredAmount > $total ||
                    ($booking->amount_due > 0 && FinanceAnalyticsService::cents($booking->amount_due) !== $requiredAmount)) return $unknown;
                $advance = max(0, $requiredAmount - $paid);
                if ($advance && $booking->payment_expires_at?->isPast()) return $unknown;
            } elseif (!$delivered && !$required && ($booking->amount_due > 0 || ($snapshot['amountDueNow'] ?? 0) > 0)) {
                return $unknown;
            }
        } catch (\InvalidArgumentException|\TypeError) {
            return $unknown;
        }

        $due = $delivered ? $remaining : $advance;
        $status = !$remaining ? 'paid' : ($due ? 'due' : 'not_due');
        // Only an explicit, offset-qualified deadline can establish delinquency.
        $deadline = $snapshot[$delivered ? 'paymentDueAt' : 'advanceDueAt'] ?? null;
        if ($due && $deadline !== null) {
            if (!is_string($deadline) || !preg_match('/(Z|[+-]\d\d:\d\d)$/', $deadline) ||
                !strtotime($deadline)) return $unknown;
            $at = CarbonImmutable::parse($deadline);
            if ($at->isFuture()) {
                $due = 0;
                $status = 'not_due';
            } elseif ($at->isPast()) $status = 'overdue';
        }
        return ['currency'=>$currency, 'total'=>$total/100, 'paid'=>$paid/100, 'remaining'=>$remaining/100,
            'advance'=>$advance/100, 'due'=>$due/100, 'not_due'=>($remaining-$due)/100,
            'payment'=>!$remaining ? 'paid' : ($paid ? 'partially_paid' : ($receipts ? 'refunded' : 'unpaid')),
            'status'=>$status];
    }

    public function totals(Collection $rows): array
    {
        return $rows->whereNotNull('due')->where('due','>',0)->groupBy('currency')
            ->map(fn ($group) => $group->sum(fn ($row) => FinanceAnalyticsService::cents($row['due'])) / 100)->all();
    }

    public function assertCollectible(Booking $booking, string $currency, string $amount, bool $collection): void
    {
        $row = $this->classify($booking);
        $limit = $collection ? $row['due'] : $row['remaining'];
        abort_unless($row['currency'] === $currency && $limit !== null && $row['status'] !== 'void'
            && FinanceAnalyticsService::cents($amount) <= FinanceAnalyticsService::cents($limit),
            422, 'Amount exceeds the verified booking balance or needs review.');
        abort_if($booking->paymentRequests()->whereIn('status',['pending','processing','sent'])
            ->where(fn ($q) => $q->whereNull('idempotency_key')->orWhere('idempotency_key','not like','counter:%'))
            ->where(fn ($q) => $q->where('status','processing')->orWhereNull('expires_at')->orWhere('expires_at','>',now()))
            ->exists(), 409, 'A payment request is awaiting verification.');
    }
}
