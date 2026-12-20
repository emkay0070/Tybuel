<?php

namespace App\Domain\Finance;

use App\Domain\Finance\Journal\JournalEntry;
use App\Domain\Finance\Journal\JournalPostingService;
use App\Domain\Finance\Ledger\LedgerAccount;
use App\Domain\Finance\Ledger\LedgerEntry;
use App\Models\Location;
use App\Models\Provider;
use App\Models\Transaction;

final class HistoricalPaymentReview
{
    public const EVENTS = ['walk_in_sale', 'completed_service', 'advance', 'unallocated'];

    public function __construct(private JournalPostingService $posting) {}

    /** Read-only, including account resolution. Called again under the source lock on execution. */
    public function inspect(Transaction $source, ?string $classification = null): array
    {
        $id = (string) $source->id;
        $wrappers = FinancialTransaction::forReference(Transaction::class, $id)->get();
        $journals = JournalEntry::forReference(Transaction::class, $id)
            ->orWhereIn('financial_transaction_id', $wrappers->modelKeys())->get();
        $entries = LedgerEntry::with('ledgerAccount')->forReference(Transaction::class, $id)
            ->orWhereIn('journal_entry_id', $journals->modelKeys())
            ->orWhereRaw("metadata->>'transaction_id' = ?", [$id])->get();
        $linked = $wrappers->isNotEmpty() || $journals->isNotEmpty() || $entries->isNotEmpty();
        $problem = fn (string $why) => ['state' => $linked ? 'inconsistent' : 'ambiguous', 'reason' => $why];
        if (!in_array($source->status, ['paid', 'completed'], true) || !in_array($source->type, ['payment','refund'], true)) {
            return ['state' => $linked ? 'inconsistent' : 'skipped', 'reason' => $source->type.' / '.$source->status];
        }
        if ($linked && ($wrappers->count() !== 1 || $journals->count() !== 1 || $entries->count() < 2)) {
            return $problem('Incomplete or duplicate accounting links');
        }
        $journal = $journals->first();
        $wrapper = $wrappers->first();
        $booking = $source->booking_id ? $source->booking()->where('provider_id', $source->provider_id)->first() : null;
        if ($source->booking_id && (!$booking || ($source->customer_id && $source->customer_id !== $booking->customer_id))) {
            return $problem('Missing or inconsistent booking ownership');
        }
        $branch = $source->metadata['location_id'] ?? null;
        if ($branch !== null && (!is_string($branch) || !\Illuminate\Support\Str::isUuid($branch) || ($booking && $booking->location_id !== $branch) ||
            !Location::where('provider_id', $source->provider_id)->whereKey($branch)->exists())) {
            return $problem('Invalid location attribution');
        }
        if (!$source->paid_at || $source->paid_at->isFuture() || !preg_match('/^[A-Z]{3}$/', (string) $source->currency)) {
            return $problem('Missing or invalid payment date or currency');
        }
        $method = $source->paymentMethod()->where('provider_id', $source->provider_id)->first();
        if (!$method || !in_array($method->type, ['cash','mobile_money','card'], true)
            || ($method->currency && $method->currency !== $source->currency)
            || ($booking->payment_snapshot['currency'] ?? $source->currency) !== $source->currency) {
            return $problem('Missing or incompatible method, owner or currency');
        }
        $source->setRelation('paymentMethod', $method);
        if ($source->payment_account_id) {
            $account = $source->paymentAccount;
            if (!$account || ($account->provider_id ?? $account->salon_id) !== $source->provider_id) {
                return $problem('Payment account ownership unverified');
            }
        }
        $refund = $source->type === 'refund';
        if (!$linked && $refund) return $problem('Refund requires original payment and reversal review');
        $persisted = $source->metadata['manual_event'] ?? $journal?->metadata['reconciliation']['event'] ?? null;
        if ($classification && $persisted && $classification !== $persisted) {
            return $problem('Classification conflicts with recorded event');
        }
        $event = $persisted ?? $classification;
        if (!$event && !$linked) {
            return $problem($booking ? 'Missing service delivery or advance evidence at payment time'
                : 'Missing structured sale or receipt event. Review source evidence.');
        }
        if ($event && (!in_array($event, self::EVENTS, true)
            || ($event === 'walk_in_sale' && $booking)
            || ($event === 'completed_service' && !$booking)
            || ($event === 'unallocated' && $booking))) {
            return $problem('Event conflicts with booking linkage');
        }
        if (!$linked && $event === 'completed_service' && ($booking->status !== 'completed'
            || ($booking->payment_snapshot['currency'] ?? null) !== $source->currency
            || !is_numeric($booking->payment_snapshot['totalAmount'] ?? null)
            || $booking->transactions()->where('provider_id', $source->provider_id)->where('type','payment')
                ->whereIn('status',['paid','completed'])->sum('gross_amount') > $booking->payment_snapshot['totalAmount'])) {
            return $problem('Cannot substantiate completed service amount');
        }
        if ((!$refund && ($source->gross_amount <= 0 || $source->net_amount < 0 || $source->gateway_fee < 0))
            || $source->net_amount === null || $source->gateway_fee === null
            || $source->platform_fee === null || $source->tax_amount === null
            || (float) $source->platform_fee !== 0.0 || (float) $source->tax_amount !== 0.0) {
            return $problem('Missing or unsupported amount or fee breakdown');
        }
        // For older linked receipts validate the existing posting, never infer a new sale.
        $existingCredit = $entries->firstWhere('type','credit')?->ledgerAccount?->account_type;
        try {
            $plan = $this->posting->preview($source, $event ?? ($existingCredit === 'customer_advances' ? 'advance' : 'completed_service'));
        } catch (\RuntimeException $e) {
            return $problem($e->getMessage());
        }
        if (!$plan) return $problem('Unsupported custody or empty posting');
        if (!$linked) {
            if (LedgerAccount::where('owner_type', Provider::class)->where('owner_id', $source->provider_id)
                ->where('currency', $source->currency)->whereIn('account_type', array_column($plan,'account'))
                ->where('status','!=','active')->exists()) return $problem('Inactive ledger account');
            return ['state'=>'eligible', 'event'=>$event, 'postings'=>$plan];
        }
        $gross = ltrim($source->gross_amount, '-');
        if ($wrapper->status !== 'posted' || $journal->status !== 'posted' || !$journal->posted_at || !$wrapper->posted_at
            || $journal->financial_transaction_id !== $wrapper->id || $wrapper->currency !== $source->currency
            || $journal->reference_type !== Transaction::class || (string) $journal->reference_id !== $id
            || $wrapper->type !== $source->type || $journal->type !== $source->type
            || $wrapper->total_amount !== $gross || $journal->total_credit !== $gross || $journal->total_debit !== $gross
            || count($plan) !== $entries->count()) return $problem('Invalid journal totals, status or source');
        foreach ($entries as $entry) {
            $account = $entry->ledgerAccount;
            $index = array_search(['account'=>$account?->account_type,'side'=>$entry->type,'amount'=>$entry->amount], $plan, true);
            if ($index === false || $entry->journal_entry_id !== $journal->id || $entry->reference_type !== Transaction::class
                || (string) $entry->reference_id !== $id || $account->owner_type !== Provider::class
                || (isset($entry->metadata['transaction_id']) && (string) $entry->metadata['transaction_id'] !== $id)
                || $account->owner_id !== $source->provider_id || $account->currency !== $source->currency
                || (isset($entry->metadata['location_id']) && $entry->metadata['location_id'] !== ($booking->location_id ?? $branch))) {
                return $problem('Inconsistent ledger movement, ownership or currency');
            }
            unset($plan[$index]);
        }
        return ['state'=>'reconciled', 'event'=>$event ?? $source->type, 'journal'=>$journal->id];
    }
}
