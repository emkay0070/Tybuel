<?php

namespace App\Domain\Finance\Journal;

use App\Models\Transaction;
use App\Models\PaymentAccount;
use App\Models\Provider;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Ledger\LedgerAccount;
use App\Domain\Finance\Events\JournalPosted;
use App\Domain\Finance\PostingPolicies\PostingPolicyResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JournalPostingService
{
    public function __construct(
        protected PostingPolicyResolver $postingPolicyResolver
    ) {}

    /**
     * Post the financial journal for a completed Transaction.
     * Idempotent: safe to call multiple times for the same transaction.
     */
    public function postForTransaction(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $source = Transaction::lockForUpdate()->findOrFail($transaction->getKey());
            if (in_array($source->status, ['completed', 'paid'], true)
                && in_array($source->type, ['payment', 'refund'], true)) {
                $this->postLocked($source);
            }
        });
    }

    /** Caller holds the provider-scoped source lock and has checked for partial postings. */
    public function reconcile(Transaction $transaction, string $event, array $audit): void
    {
        if (DB::transactionLevel() < 1 || !$transaction->paid_at || $transaction->type !== 'payment'
            || !in_array($transaction->status, ['completed', 'paid'], true)) {
            throw new \LogicException('Expected a locked, completed payment.');
        }
        // In-memory only. Do not rewrite the historical source or derive its event on replay.
        $source = clone $transaction;
        $source->metadata = array_merge($source->metadata ?? [], ['manual_event' => $event]);
        $this->postLocked($source, $audit);
    }

    public function preview(Transaction $transaction, string $event): array
    {
        $source = clone $transaction;
        $source->metadata = array_merge($source->metadata ?? [], ['manual_event' => $event]);
        $custody = $this->resolveCustodyModel($source);
        if (in_array($custody, [PaymentAccount::TYPE_SUBACCOUNT, PaymentAccount::TYPE_ROUTING], true)) {
            return [];
        }
        $rows = $this->buildMovements($source, $this->postingPolicyResolver->resolve($source, $custody), true);
        $this->assertBalance($rows);
        return array_map(fn ($row) => [
            'account' => $row['ledger_account_id'], 'side' => $row['type'],
            'amount' => number_format($row['amount'], 2, '.', ''),
        ], $rows);
    }

    private function postLocked(Transaction $transaction, ?array $audit = null): void
    {
        // The finance reference columns are polymorphic strings: they hold UUID
        // references for other sources and the transactions bigint key as text.
        $transactionId = (string) $transaction->id;

        // 1. Idempotency check
        if (FinancialTransaction::where('reference_type', Transaction::class)
            ->where('reference_id', $transactionId)
            ->exists()) {
            Log::info('Journal already posted for transaction', ['transaction_id' => $transaction->id]);
            return;
        }

        // 2. Resolve custody model
        $custodyModel = $this->resolveCustodyModel($transaction);

        // 3. Refuse to post platform-facilitated flows (Phase 3)
        if (in_array($custodyModel, [PaymentAccount::TYPE_SUBACCOUNT, PaymentAccount::TYPE_ROUTING])) {
            Log::warning('Journal posting for platform-facilitated flow is deferred', [
                'transaction_id' => $transaction->id,
                'custody_model' => $custodyModel
            ]);
            return;
        }

        // 4. Load PostingPolicy for this transaction
        $policy = $this->postingPolicyResolver->resolve($transaction, $custodyModel);

        // 5. Build journal movements
        $movements = $this->buildMovements($transaction, $policy);

        if (empty($movements)) {
            Log::info('No journal movements generated for transaction', ['transaction_id' => $transaction->id]);
            return;
        }

        $description = ucfirst($transaction->type) . ($transaction->booking_id
            ? " for booking #{$transaction->booking_id}" : " #{$transactionId}");
        if (isset($transaction->metadata['manual_event'])) {
            foreach ($movements as $index => $movement) {
                $movements[$index]['description'] = $description.' · '.$transaction->metadata['manual_event'];
                $movements[$index]['metadata']['location_id'] = $audit['location_id'] ?? $transaction->metadata['location_id'] ?? null;
            }
        }

        // 6. Assert balance (debit sum == credit sum)
        $this->assertBalance($movements);

        // 7. Post inside DB transaction
        DB::transaction(function () use ($transaction, $transactionId, $movements, $description, $audit) {
            $financialTransaction = FinancialTransaction::createWithJournals(
                type: $transaction->type === 'refund' ? 'refund' : 'payment',
                description: $description,
                journalData: [
                    [
                        'type' => $transaction->type === 'refund' ? 'refund' : 'payment',
                        'description' => $description,
                        'movements' => $movements,
                        'reconciliation' => $audit,
                    ]
                ],
                referenceType: Transaction::class,
                referenceId: $transactionId,
                currency: $transaction->currency,
                effectiveAt: $audit ? $transaction->paid_at : null
            );


        });
    }

    protected function resolveCustodyModel(Transaction $transaction): string
    {
        if ($transaction->paymentAccount) {
            return $transaction->paymentAccount->account_type;
        }

        return match ($transaction->paymentMethod?->type) {
            'mobile_money', 'card' => PaymentAccount::TYPE_MERCHANT,
            'cash'                 => PaymentAccount::TYPE_MANUAL,
            default                => PaymentAccount::TYPE_MANUAL,
        };
    }

    protected function buildMovements(Transaction $transaction, $policy, bool $preview = false): array
    {
        $movements = [];
        $isRefund = $transaction->type === 'refund';
        $providerId = $transaction->provider_id;

        $assetType = $policy->assetAccountType($transaction);
        $feeBearer = $policy->gatewayFeeBearer($transaction);

        // Get accounts
        $account = function (string $type) use ($transaction, $providerId, $preview) {
            if ($preview) return $type;
            $account = LedgerAccount::getOrCreateFor(Provider::class, $providerId, $type, $transaction->currency);
            if (isset($transaction->metadata['manual_event']) && $account->status !== 'active') {
                throw new \RuntimeException('Cannot post to an inactive account.');
            }
            return $account->id;
        };
        $assetAccount = $account($assetType);
        // Persist the event at receipt time so a later booking status change cannot reclassify a retry.
        $event = $transaction->metadata['manual_event'] ?? null;
        $creditType = match ($event) {
            null, 'completed_service', 'walk_in_sale' => 'revenue',
            'advance', 'unallocated' => 'customer_advances',
            default => throw new \LogicException('Unknown manual receipt event.'),
        };
        $counterAccount = $account($creditType);
        
        $processingCostAccount = null;
        if ($feeBearer === 'provider') {
            $processingCostAccount = $account('processing_cost');
        }

        $grossAmount = (float) $transaction->gross_amount;
        $netAmount = (float) $transaction->net_amount;
        $gatewayFee = (float) $transaction->gateway_fee;

        // For refunds, gross_amount is negative. Check absolute value.
        if (abs($grossAmount) <= 0) {
            return [];
        }

        if ($isRefund) {
            // REVERSAL JOURNAL
            // Use absolute values since refund amounts are stored as negative
            $absGross = abs($grossAmount);
            $absNet = abs($netAmount);
            $absFee = abs($gatewayFee);

            $movements[] = [
                'ledger_account_id' => $counterAccount,
                'type' => 'debit',
                'amount' => $absGross,
                'description' => "Refund for booking #{$transaction->booking_id}",
                'metadata' => ['transaction_id' => $transaction->id],
            ];

            $movements[] = [
                'ledger_account_id' => $assetAccount,
                'type' => 'credit',
                'amount' => $absNet,
                'description' => "Refund payout for booking #{$transaction->booking_id}",
                'metadata' => ['transaction_id' => $transaction->id],
            ];

            // If fee is not refunded, we still credit processing cost for accounting balance
            if ($processingCostAccount && $absFee > 0) {
                $movements[] = [
                    'ledger_account_id' => $processingCostAccount,
                    'type' => 'credit',
                    'amount' => $absFee,
                    'description' => "Processing cost reversal for refund #{$transaction->booking_id}",
                    'metadata' => ['transaction_id' => $transaction->id],
                ];
            }
        } else {
            // PAYMENT JOURNAL
            $movements[] = [
                'ledger_account_id' => $assetAccount,
                'type' => 'debit',
                'amount' => $netAmount,
                'description' => "Payment received for booking #{$transaction->booking_id}",
                'metadata' => ['transaction_id' => $transaction->id],
            ];

            if ($processingCostAccount && $gatewayFee > 0) {
                $movements[] = [
                    'ledger_account_id' => $processingCostAccount,
                    'type' => 'debit',
                    'amount' => $gatewayFee,
                    'description' => "Processing fee for booking #{$transaction->booking_id}",
                    'metadata' => ['transaction_id' => $transaction->id],
                ];
            }

            $movements[] = [
                'ledger_account_id' => $counterAccount,
                'type' => 'credit',
                'amount' => $grossAmount,
                'description' => "Service revenue for booking #{$transaction->booking_id}",
                'metadata' => ['transaction_id' => $transaction->id],
            ];
        }

        return $movements;
    }

    protected function assertBalance(array $movements): void
    {
        $debits = 0.0;
        $credits = 0.0;

        foreach ($movements as $movement) {
            if ($movement['type'] === 'debit') {
                $debits += (float) $movement['amount'];
            } else {
                $credits += (float) $movement['amount'];
            }
        }

        // Use a small epsilon for floating point comparison
        if (abs($debits - $credits) > 0.001) {
            throw new \RuntimeException(sprintf('Journal movements do not balance. Debits: %s, Credits: %s', $debits, $credits));
        }
    }
}
