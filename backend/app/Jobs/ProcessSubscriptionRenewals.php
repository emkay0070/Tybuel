<?php

namespace App\Jobs;

use App\Models\BillingEvent;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Specialist;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Services\InvoiceService;
use App\Services\Payments\PaymentManager;
use App\Services\SpecialistBillingService;
use App\Services\SubscriptionNotificationService;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessSubscriptionRenewals implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * Process due renewals across Organization and Specialist subscriptions.
     *
     * Rules:
     *  - Scheduled downgrades are applied to the billed renewal plan/cycle.
     *  - Never duplicate an open renewal invoice for the same billing period.
     *  - Never auto-debit manual deposit payment methods.
     *  - Never extend `ends_at` / `renews_at` without verified payment settlement.
     */
    public function handle(
        InvoiceService $invoiceService,
        PaymentManager $paymentManager,
        SpecialistBillingService $specialistBilling,
        SubscriptionNotificationService $billingNotifications
    ): void {
        $now = now();
        $adminConn = TenantBootstrap::connectionName();

        // 1. Organization subscriptions due for renewal
        $dueOrgs = Subscription::on($adminConn)
            ->where('status', 'active')
            ->whereNotNull('renews_at')
            ->where('renews_at', '<=', $now)
            ->get(['id', 'organization_id']);

        Log::info('ProcessSubscriptionRenewals: found due Organization subscriptions', [
            'count'  => $dueOrgs->count(),
            'run_at' => $now->toIso8601String(),
        ]);

        foreach ($dueOrgs as $candidate) {
            try {
                RlsContext::run($candidate->organization_id, function () use ($candidate, $invoiceService, $paymentManager, $billingNotifications) {
                    $this->processOrganizationRenewal($candidate->id, $invoiceService, $paymentManager, $billingNotifications);
                });
            } catch (\Throwable $e) {
                Log::error('ProcessSubscriptionRenewals: failed for Organization subscription', [
                    'subscription_id' => $candidate->id,
                    'organization_id' => $candidate->organization_id,
                    'error'           => $e->getMessage(),
                ]);
            }
        }

        // 2. Specialist subscriptions due for renewal
        $dueSpecialists = SpecialistSubscription::on($adminConn)
            ->where('status', SpecialistSubscription::STATUS_ACTIVE)
            ->whereNotNull('renews_at')
            ->where('renews_at', '<=', $now)
            ->get(['id', 'specialist_id']);

        foreach ($dueSpecialists as $specCandidate) {
            try {
                $this->processSpecialistRenewal($specCandidate->id, $specCandidate->specialist_id, $specialistBilling, $billingNotifications, $adminConn);
            } catch (\Throwable $e) {
                Log::error('ProcessSubscriptionRenewals: failed for Specialist subscription', [
                    'subscription_id' => $specCandidate->id,
                    'specialist_id'   => $specCandidate->specialist_id,
                    'error'           => $e->getMessage(),
                ]);
            }
        }
    }

    private function processOrganizationRenewal(
        string $subscriptionId,
        InvoiceService $invoiceService,
        PaymentManager $paymentManager,
        SubscriptionNotificationService $billingNotifications
    ): void {
        $result = DB::transaction(function () use ($subscriptionId, $invoiceService, $paymentManager) {
            $subscription = Subscription::with(['provider', 'plan'])
                ->whereKey($subscriptionId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (!$subscription) {
                return null;
            }

            // Guard against duplicate open renewal/manual invoices
            $existingOpen = Invoice::where('subscription_id', $subscription->id)
                ->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_PENDING_VERIFICATION])
                ->lockForUpdate()
                ->first();

            if ($existingOpen) {
                return [
                    'subscription' => $subscription,
                    'invoice'      => $existingOpen,
                    'mode'         => 'manual_existing',
                ];
            }

            // Step 1: Draft invoice (automatically uses scheduled_plan_id if present)
            $invoice = $invoiceService->draftRenewalInvoice($subscription);

            // Step 2: Freeze invoice amount before any collection attempt
            $invoice = $invoiceService->finalizeInvoice($invoice->id);

            // Step 3: Only attempt auto-collection if an explicit non-manual saved recurring method exists
            $paymentMethod = $subscription->representativeProviderId()
                ? PaymentMethod::where('provider_id', $subscription->representativeProviderId())
                    ->where('is_primary', true)
                    ->where('is_active', true)
                    ->where('supports_recurring', true)
                    ->first()
                : null;

            if ($paymentMethod && !$this->isManualMethod($paymentMethod)) {
                $provider = $paymentManager->getProvider($paymentMethod->provider);
                if ($provider) {
                    $capabilities = $provider->getCapabilities();
                    $canAutoCharge = ($capabilities['tokenized_charging'] ?? false)
                        || ($capabilities['momo_push'] ?? false);

                    if ($canAutoCharge) {
                        $collectResult = $provider->attemptInvoiceCollection($invoice, $paymentMethod);

                        if ($collectResult->success) {
                            $invoiceService->markAsPaid($invoice->id, $collectResult->transactionId, $paymentMethod->provider);

                            return [
                                'subscription' => $subscription->fresh('plan'),
                                'invoice'      => $invoice->fresh(),
                                'mode'         => 'auto_collected',
                            ];
                        }

                        BillingEvent::create([
                            'subscription_id' => $subscription->id,
                            'type'            => 'payment_failed',
                            'description'     => "Auto-collection failed. Invoice #{$invoice->invoice_number} requires manual payment.",
                            'payload'         => [
                                'invoice_id' => $invoice->id,
                                'message'    => $collectResult->message,
                            ],
                        ]);
                    }
                }
            }

            // Leave invoice pending for manual deposit & send durable Organization notification
            return [
                'subscription' => $subscription,
                'invoice'      => $invoice,
                'mode'         => 'manual_created',
            ];
        });

        if ($result && $result['mode'] !== 'auto_collected') {
            $billingNotifications->notifyOrganizationRenewalRequired($result['subscription'], $result['invoice']);
        }
    }

    private function processSpecialistRenewal(
        string $subscriptionId,
        string $specialistId,
        SpecialistBillingService $specialistBilling,
        SubscriptionNotificationService $billingNotifications,
        string $conn
    ): void {
        $result = DB::connection($conn)->transaction(function () use ($subscriptionId, $specialistId, $specialistBilling, $conn) {
            DB::connection($conn)->statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$specialistId]
            );

            $subscription = SpecialistSubscription::on($conn)
                ->with('plan')
                ->whereKey($subscriptionId)
                ->where('status', SpecialistSubscription::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if (!$subscription) {
                return null;
            }

            $existingOpen = SpecialistInvoice::on($conn)
                ->where('specialist_id', $specialistId)
                ->whereIn('status', [
                    SpecialistInvoice::STATUS_AWAITING_PAYMENT,
                    SpecialistInvoice::STATUS_PENDING_VERIFICATION,
                ])
                ->lockForUpdate()
                ->first();

            if ($existingOpen) {
                return ['subscription' => $subscription, 'invoice' => $existingOpen];
            }

            $specialist = Specialist::on($conn)->find($specialistId);
            if (!$specialist) {
                return null;
            }

            $meta = $subscription->metadata ?? [];
            $targetPlan = !empty($meta['scheduled_plan_id'])
                ? Plan::on($conn)->find($meta['scheduled_plan_id'])
                : $subscription->plan;

            if (!$targetPlan || !$targetPlan->is_active || $targetPlan->provider_type !== 'specialist' || $targetPlan->slug === 'specialist-free') {
                $targetPlan = $subscription->plan;
            }

            if (!$targetPlan) {
                return null;
            }

            $targetCycle = in_array($meta['scheduled_billing_cycle'] ?? null, ['monthly', 'yearly'], true)
                ? $meta['scheduled_billing_cycle']
                : ($subscription->billing_cycle ?: 'monthly');

            $invoice = $specialistBilling->createInvoice(
                $specialist,
                $targetPlan,
                $targetCycle,
                SpecialistInvoice::PURPOSE_RENEWAL,
                $subscription,
                $conn
            );

            return ['subscription' => $subscription, 'invoice' => $invoice];
        });

        if ($result) {
            $billingNotifications->notifySpecialistRenewalRequired($result['subscription'], $result['invoice']);
        }
    }

    private function isManualMethod(PaymentMethod $method): bool
    {
        return in_array(strtolower((string) $method->provider), ['manual', 'manual_deposit', 'bank_transfer', 'cash'], true);
    }
}
