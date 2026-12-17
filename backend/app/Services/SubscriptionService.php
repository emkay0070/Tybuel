<?php

namespace App\Services;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Models\Subscription;
use App\Models\Plan;
use App\Models\BillingEvent;
use App\Models\Organization;
use App\Models\OrganizationTrial;
use App\Models\Provider;
use App\Services\CapabilityResolver;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;

/**
 * SubscriptionService - Provider-centric subscription management
 * 
 * This service manages subscriptions for all provider types (Provider, Specialist, etc.)
 * Subscriptions are provider-centric, not salon-centric.
 */
class SubscriptionService
{
    /**
     * Approved commercial trial length for a business Organization. Single
     * source of truth so the onboarding path and the membership API cannot
     * drift apart.
     */
    public const TRIAL_DAYS = 30;

    /**
     * How long a `pending_payment` checkout may sit unpaid before the abandon
     * sweep retires it. Generous by design: a genuine gateway payment takes
     * minutes, so a full day cannot race a real purchase, yet an abandoned
     * checkout is cleared promptly so it never lingers as "awaiting payment".
     */
    public const ABANDONED_CHECKOUT_GRACE_HOURS = 24;

    public function __construct(
        private readonly CapabilityResolver $capabilityResolver
    ) {}
    /**
     * The Organization's canonical subscription: the live (trialing/active/
     * past_due) row if one exists, otherwise the most recently created
     * historical row. Historical rows are retained for billing history, but
     * only one live row can exist at a time.
     */
    public function getSubscriptionByOrganization(string $organizationId): ?Subscription
    {
        return Subscription::where('organization_id', $organizationId)
            ->canonical()
            ->first();
    }

    public function getSubscriptionByProvider(string $providerId): ?Subscription
    {
        $provider = Provider::find($providerId);

        if (!$provider || !$provider->organization_id) {
            return null;
        }

        return $this->getSubscriptionByOrganization($provider->organization_id);
    }

    /**
     * The Organization's resumable unpaid checkout, if any.
     *
     * Returns the most recently created `pending_payment` subscription — an
     * unpaid checkout that has NOT yet been retired by the abandoned-checkout
     * sweep. `pending_payment` is deliberately non-live (it grants no access and
     * does not occupy the one-live slot), so this is the backend source of
     * truth for "this Organization has an unfinished payment to continue".
     */
    public function getPendingCheckoutSubscription(string $organizationId): ?Subscription
    {
        return Subscription::where('organization_id', $organizationId)
            ->where('status', Subscription::STATUS_PENDING_PAYMENT)
            ->latest('created_at')
            ->first();
    }

    /**
     * Whether the Organization currently holds a live subscription. Used to
     * refuse a second canonical subscription without being confused by
     * historical (cancelled/expired) rows.
     */
    public function hasLiveSubscription(string $organizationId): bool
    {
        return Subscription::where('organization_id', $organizationId)
            ->live()
            ->exists();
    }

    /**
     * Whether the Organization has ever consumed its one-time free trial.
     *
     * Sourced from the durable `organization_trials` record, never from the
     * Subscription, so deleting or expiring the subscription cannot restore
     * trial eligibility.
     */
    public function hasConsumedTrial(string $organizationId): bool
    {
        return OrganizationTrial::where('organization_id', $organizationId)->exists();
    }


    public function createSubscription(array $data): Subscription
    {
        return DB::transaction(function () use ($data) {
            $subscription = Subscription::create($data);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_created', 'Subscription created', $data);

            return $subscription;
        });
    }

    /**
     * Start a one-time, Organization-owned free trial.
     *
     * The caller may pass either an Organization id or a Provider id; the trial
     * always belongs to the owning Organization and never to a Provider.
     *
     * Eligibility is enforced server-side against the durable
     * `organization_trials` record and the live-subscription constraint, so a
     * second trial is impossible even after the first subscription is deleted
     * or expires.
     *
     * @throws InvalidArgumentException      when no owning Organization exists.
     * @throws TrialAlreadyConsumedException when the Organization already trialed.
     */
    public function startTrial(string $organizationOrProviderId, string $planId, int $trialDays = self::TRIAL_DAYS): Subscription
    {
        $org = Organization::find($organizationOrProviderId)
            ?? Provider::find($organizationOrProviderId)?->organization;

        if (!$org) {
            throw new InvalidArgumentException('A free trial requires an owning Organization.');
        }

        return $this->startTrialForOrganization($org, $planId, $trialDays);
    }

    /**
     * Create the trialing subscription for an Organization and durably record
     * the one-time trial consumption.
     *
     * The OrganizationTrial row is written in the same transaction as the
     * subscription and is never deleted, so deleting or expiring the
     * subscription can never restore trial eligibility. The
     * UNIQUE(organization_id) constraint on organization_trials guarantees the
     * one-trial invariant even under concurrent requests.
     */
    public function startTrialForOrganization(Organization $organization, string $planId, int $trialDays = self::TRIAL_DAYS): Subscription
    {
        try {
            $subscription = DB::transaction(function () use ($organization, $planId, $trialDays) {
                if ($this->hasLiveSubscription($organization->id)) {
                    throw new RuntimeException('An active subscription already exists for this Organization.');
                }

                if ($this->hasConsumedTrial($organization->id)) {
                    throw TrialAlreadyConsumedException::forOrganization($organization->id);
                }

                $plan = Plan::findOrFail($planId);
                $startsAt = Carbon::now();
                $trialEndsAt = Carbon::now()->addDays($trialDays);

                $subscription = Subscription::create([
                    'organization_id' => $organization->id,
                    'plan_id' => $planId,
                    'status' => 'trialing',
                    'billing_cycle' => 'monthly',
                    'trial_ends_at' => $trialEndsAt,
                    'starts_at' => $startsAt,
                    'ends_at' => $trialEndsAt,
                ]);

                // Durable, subscription-independent consumption record. Survives
                // the subscription (subscription_id is nulled on delete).
                OrganizationTrial::create([
                    'organization_id' => $organization->id,
                    'plan_id' => $plan->id,
                    'subscription_id' => $subscription->id,
                    'started_at' => $startsAt,
                    'trial_ends_at' => $trialEndsAt,
                ]);

                $this->recordBillingEvent($subscription->id, 'trial_started', 'Trial started', [
                    'trial_days' => $trialDays,
                    'plan_name' => $plan->name,
                ]);

                return $subscription;
            });
        } catch (QueryException $e) {
            // A concurrent request consumed the trial between our check and the
            // insert; the UNIQUE(organization_id) constraint rejected the second.
            if (str_contains($e->getMessage(), 'organization_trials_organization_id_unique')
                || ($e->errorInfo[0] ?? null) === '23505') {
                throw TrialAlreadyConsumedException::forOrganization($organization->id);
            }

            throw $e;
        }

        // M6: tell the Organization's owner/admin recipients the trial started.
        // This runs only after the trial is durably committed, so an idempotent
        // replay (which never reaches here) can never double-notify, and the
        // per-Organization durable marker makes it safe under retries and
        // concurrent onboarding/API calls. A notification failure must never
        // fail or roll back trial creation, so it is isolated and logged.
        try {
            app(SubscriptionNotificationService::class)->notifyTrialStarted($subscription);
        } catch (\Throwable $e) {
            Log::error('Trial activation notification failed', [
                'subscription_id' => $subscription->id,
                'organization_id' => $subscription->organization_id,
                'error' => $e->getMessage(),
            ]);
        }

        // CE-4: a membership transition invalidates the capability caches so
        // no entitlement lookup outlives the state change that produced it.
        if ($repProviderId = $subscription->representativeProviderId()) {
            $this->capabilityResolver->clearCache($repProviderId);
        }

        return $subscription;
    }

    public function activateSubscription(string $subscriptionId, ?string $connection = null): Subscription
    {
        $conn = $connection ?? DB::getDefaultConnection();

        $fresh = DB::connection($conn)->transaction(function () use ($subscriptionId, $conn) {
            $subscription = Subscription::on($conn)->whereKey($subscriptionId)->lockForUpdate()->firstOrFail();

            if ($subscription->organization_id) {
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_organization_id', ?, true)",
                    [$subscription->organization_id]
                );
            }

            $subscription->update([
                'status' => 'active',
                'trial_ends_at' => null,
            ]);

            // Set renewal date based on billing cycle
            $renewsAt = $subscription->billing_cycle === 'yearly'
                ? Carbon::now()->addYear()
                : Carbon::now()->addMonth();

            $subscription->update([
                'renews_at' => $renewsAt,
                'ends_at' => $renewsAt,
            ]);

            // Record billing event
            BillingEvent::on($conn)->create([
                'subscription_id' => $subscription->id,
                'type' => 'subscription_updated',
                'description' => 'Subscription activated',
                'payload' => [
                    'billing_cycle' => $subscription->billing_cycle,
                    'renews_at' => $renewsAt->toIso8601String(),
                ],
            ]);

            return $subscription->fresh('plan');
        });

        if ($repProviderId = $fresh->representativeProviderId()) {
            $this->capabilityResolver->clearCache($repProviderId);
        }

        return $fresh;
    }

    public function changePlan(string $subscriptionId, string $newPlanId): Subscription
    {
        throw \Illuminate\Validation\ValidationException::withMessages([
            'plan_id' => ['Direct unpaid plan switching is disabled. Use requestPlanChange() so paid upgrades require verified payment and downgrades schedule at renewal.'],
        ]);
    }

    /**
     * Request a plan transition on an existing Organization subscription.
     *
     * - Trial-to-paid, mid-cycle upgrades, and monthly-to-yearly switches NEVER
     *   mutate the active plan immediately; they generate a pending Invoice and
     *   keep current entitlements untouched until payment is verified.
     * - Paid active downgrades are scheduled for the end of the current period.
     *
     * @return array{
     *   action: 'payment_required'|'downgrade_scheduled',
     *   subscription: Subscription,
     *   invoice?: \App\Models\Invoice,
     *   payable_amount?: float,
     *   currency?: string,
     *   effective_at?: ?string,
     * }
     */
    public function requestPlanChange(
        string $subscriptionId,
        string $newPlanId,
        ?string $billingCycle = null
    ): array {
        return DB::transaction(function () use ($subscriptionId, $newPlanId, $billingCycle): array {
            $subscription = Subscription::whereKey($subscriptionId)
                ->lockForUpdate()
                ->firstOrFail();

            $isLive = in_array($subscription->status, Subscription::LIVE_STATUSES, true);
            $isExpiredTrial = $subscription->status === 'trialing'
                && ($subscription->trial_ends_at === null || $subscription->trial_ends_at->isPast());
            $isExpiredActive = $subscription->status === 'active'
                && $subscription->ends_at !== null
                && $subscription->ends_at->isPast();

            if (!$isLive || $isExpiredTrial || $isExpiredActive) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'subscription' => ['An active or unexpired trial subscription is required. Please complete checkout to subscribe.'],
                ]);
            }

            $currentPlan = Plan::findOrFail($subscription->plan_id);
            $newPlan = Plan::findOrFail($newPlanId);

            if (!$newPlan->is_active || $newPlan->provider_type !== $currentPlan->provider_type) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'plan_id' => ['The selected plan is not available for this subscription.'],
                ]);
            }

            $currentCycle = $subscription->billing_cycle ?: 'monthly';
            $targetCycle = $billingCycle ?: $currentCycle;
            if (!in_array($targetCycle, ['monthly', 'yearly'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'billing_cycle' => ['Billing cycle must be monthly or yearly.'],
                ]);
            }

            if ($subscription->plan_id === $newPlan->id && $currentCycle === $targetCycle) {
                if (!empty($subscription->metadata['scheduled_plan_id'])) {
                    $metadata = $subscription->metadata ?? [];
                    unset($metadata['scheduled_plan_id'], $metadata['scheduled_billing_cycle'], $metadata['scheduled_at']);
                    $subscription->update(['metadata' => $metadata]);

                    $this->recordBillingEvent($subscription->id, 'downgrade_cancelled', 'Scheduled downgrade cancelled; keeping current plan', [
                        'plan_id'       => $subscription->plan_id,
                        'billing_cycle' => $currentCycle,
                    ]);

                    return [
                        'action'       => 'downgrade_cancelled',
                        'subscription' => $subscription->fresh('plan'),
                        'effective_at' => null,
                    ];
                }

                throw \Illuminate\Validation\ValidationException::withMessages([
                    'plan_id' => ['You are already on this plan and billing cycle.'],
                ]);
            }

            $currentPrice = (float) ($currentCycle === 'yearly' ? $currentPlan->yearly_price : $currentPlan->monthly_price);
            $targetPrice = (float) ($targetCycle === 'yearly' ? $newPlan->yearly_price : $newPlan->monthly_price);

            if ($targetPrice <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'plan_id' => ['The selected plan does not have a valid commercial price.'],
                ]);
            }

            $isTrial = $subscription->status === 'trialing';
            $isCycleUpgrade = $currentCycle === 'monthly' && $targetCycle === 'yearly';
            $isUpgrade = $isTrial || $targetPrice > $currentPrice || $isCycleUpgrade;

            if ($isUpgrade) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement(
                        "SELECT pg_advisory_xact_lock(hashtext('org_invoice:' || ?::text))",
                        [$subscription->organization_id]
                    );
                }

                // Auto-expire abandoned awaiting-payment invoices (never expire submitted pending_verification payments)
                \App\Models\Invoice::where('subscription_id', $subscription->id)
                    ->where('status', 'pending')
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', Carbon::now())
                    ->whereDoesntHave('payments', function ($q) {
                        $q->where('status', \App\Models\InvoicePayment::STATUS_PENDING_VERIFICATION);
                    })
                    ->update(['status' => \App\Models\Invoice::STATUS_EXPIRED]);

                $existingPending = \App\Models\Invoice::where('subscription_id', $subscription->id)
                    ->whereIn('status', ['pending', \App\Models\Invoice::STATUS_PENDING_VERIFICATION])
                    ->where('metadata->kind', 'plan_upgrade')
                    ->lockForUpdate()
                    ->first();

                if ($existingPending) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                        'A pending plan upgrade invoice already exists for this subscription.'
                    );
                }

                $prorated = false;
                $payable = $targetPrice;

                if (!$isTrial && $subscription->status === 'active' && $subscription->ends_at && $subscription->ends_at->isFuture()) {
                    $periodStart = $subscription->starts_at
                        ?? ($currentCycle === 'yearly'
                            ? $subscription->ends_at->copy()->subYear()
                            : $subscription->ends_at->copy()->subMonth());
                    $totalSeconds = max(1, $periodStart->diffInSeconds($subscription->ends_at));
                    $remainingSeconds = max(0, Carbon::now()->diffInSeconds($subscription->ends_at, false));
                    $ratio = min(1.0, $remainingSeconds / $totalSeconds);

                    if ($currentCycle === $targetCycle) {
                        $payable = max(1.0, round(($targetPrice - $currentPrice) * $ratio, 2));
                        $prorated = true;
                    } elseif ($isCycleUpgrade) {
                        $unusedCredit = round($currentPrice * $ratio, 2);
                        $payable = max(1.0, round($targetPrice - $unusedCredit, 2));
                        $prorated = true;
                    }
                }

                $invoice = app(InvoiceService::class)->generateInvoice([
                    'provider_id'     => $subscription->representativeProviderId(),
                    'subscription_id' => $subscription->id,
                    'status'          => 'pending',
                    'billing_purpose' => $isTrial ? 'trial_conversion' : 'upgrade',
                    'currency'        => $newPlan->currency ?? 'UGX',
                    'subtotal'        => $payable,
                    'tax'             => 0,
                    'discount'        => 0,
                    'total'           => $payable,
                    'due_date'        => Carbon::now()->addHours(48),
                    'expires_at'      => Carbon::now()->addHours(48),
                    'line_items'      => [[
                        'description' => ($isTrial ? 'Trial conversion to ' : 'Upgrade to ')
                            . "{$newPlan->name} ({$targetCycle})"
                            . ($prorated ? ' [Prorated]' : ''),
                        'quantity'    => 1,
                        'unit_price'  => $payable,
                        'total'       => $payable,
                    ]],
                    'metadata'        => [
                        'kind'            => 'plan_upgrade',
                        'billing_purpose' => $isTrial ? 'trial_conversion' : 'upgrade',
                        'organization_id' => $subscription->organization_id,
                        'subscription_id' => $subscription->id,
                        'current_plan_id' => $subscription->plan_id,
                        'target_plan_id'  => $newPlan->id,
                        'billing_cycle'   => $targetCycle,
                        'full_plan_price' => $targetPrice,
                        'prorated'        => $prorated,
                    ],
                ]);

                $this->recordBillingEvent($subscription->id, 'upgrade_requested', 'Plan upgrade invoice generated', [
                    'current_plan_id' => $subscription->plan_id,
                    'target_plan_id'  => $newPlan->id,
                    'billing_cycle'   => $targetCycle,
                    'invoice_id'      => $invoice->id,
                    'payable_amount'  => $payable,
                    'prorated'        => $prorated,
                ]);

                return [
                    'action'         => 'payment_required',
                    'subscription'   => $subscription->fresh('plan'),
                    'invoice'        => $invoice,
                    'payable_amount' => (float) $invoice->total,
                    'currency'       => $invoice->currency,
                ];
            }

            // Paid active downgrade: schedule for end of current billing period.
            $metadata = $subscription->metadata ?? [];
            $metadata['scheduled_plan_id'] = $newPlan->id;
            $metadata['scheduled_billing_cycle'] = $targetCycle;
            $metadata['scheduled_at'] = Carbon::now()->toIso8601String();

            $subscription->update([
                'metadata' => $metadata,
            ]);

            $this->recordBillingEvent($subscription->id, 'downgrade_scheduled', 'Plan downgrade scheduled for renewal', [
                'current_plan_id'   => $subscription->plan_id,
                'scheduled_plan_id' => $newPlan->id,
                'billing_cycle'     => $targetCycle,
                'effective_at'      => $subscription->ends_at?->toIso8601String(),
            ]);

            return [
                'action'       => 'downgrade_scheduled',
                'subscription' => $subscription->fresh('plan'),
                'effective_at' => $subscription->ends_at?->toIso8601String(),
            ];
        });
    }

    /**
     * Apply a paid plan upgrade ONLY after verified payment of its invoice.
     */
    public function applyPaidUpgrade(
        string $subscriptionId,
        string $targetPlanId,
        string $billingCycle = 'monthly',
        ?string $connection = null
    ): Subscription {
        $conn = $connection ?? DB::getDefaultConnection();

        return DB::connection($conn)->transaction(function () use ($subscriptionId, $targetPlanId, $billingCycle, $conn): Subscription {
            $subscription = Subscription::on($conn)->whereKey($subscriptionId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($subscription->organization_id) {
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_organization_id', ?, true)",
                    [$subscription->organization_id]
                );
            }

            $oldPlanId = $subscription->plan_id;
            $oldStatus = $subscription->status;
            $oldCycle = $subscription->billing_cycle ?: 'monthly';

            $metadata = $subscription->metadata ?? [];
            unset(
                $metadata['scheduled_plan_id'],
                $metadata['scheduled_billing_cycle'],
                $metadata['scheduled_at'],
                $metadata['paid_pending_downgrade']
            );

            $needsNewCycle = $oldStatus !== 'active'
                || $oldCycle !== $billingCycle
                || $subscription->ends_at === null
                || $subscription->ends_at->isPast();

            $renewsAt = $needsNewCycle
                ? ($billingCycle === 'yearly' ? Carbon::now()->addYear() : Carbon::now()->addMonth())
                : $subscription->renews_at;
            $endsAt = $needsNewCycle ? $renewsAt : $subscription->ends_at;

            $subscription->update([
                'plan_id'       => $targetPlanId,
                'status'        => 'active',
                'billing_cycle' => $billingCycle,
                'trial_ends_at' => null,
                'renews_at'     => $renewsAt,
                'ends_at'       => $endsAt,
                'metadata'      => $metadata,
            ]);

            BillingEvent::on($conn)->create([
                'subscription_id' => $subscription->id,
                'type'            => 'upgrade_activated',
                'description'     => 'Paid plan upgrade activated',
                'payload'         => [
                    'old_plan_id'   => $oldPlanId,
                    'new_plan_id'   => $targetPlanId,
                    'old_status'    => $oldStatus,
                    'billing_cycle' => $billingCycle,
                ],
            ]);

            if ($subscription->organization_id) {
                $this->capabilityResolver->clearOrganizationCache($subscription->organization_id);
            } elseif ($repProviderId = $subscription->representativeProviderId()) {
                $this->capabilityResolver->clearCache($repProviderId);
            }

            return $subscription->fresh('plan');
        });
    }

    /**
     * Extend (and apply any scheduled downgrade onto) an Organization subscription
     * for a verified renewal invoice.
     */
    public function applyPaidRenewal(
        string $subscriptionId,
        string $billingCycle = 'monthly',
        ?string $targetPlanId = null,
        ?string $connection = null
    ): Subscription {
        $conn = $connection ?? DB::getDefaultConnection();

        return DB::connection($conn)->transaction(function () use ($subscriptionId, $billingCycle, $targetPlanId, $conn): Subscription {
            $subscription = Subscription::on($conn)->whereKey($subscriptionId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($subscription->organization_id) {
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_organization_id', ?, true)",
                    [$subscription->organization_id]
                );
            }

            $oldPlanId = $subscription->plan_id;
            $metadata = $subscription->metadata ?? [];
            $scheduledPlanId = $metadata['scheduled_plan_id'] ?? null;
            $effectivePlanId = $targetPlanId ?: ($scheduledPlanId ?: $oldPlanId);

            if ($effectivePlanId !== $oldPlanId) {
                $targetPlan = Plan::on($conn)->find($effectivePlanId);
                if (!$targetPlan || !$targetPlan->is_active) {
                    $effectivePlanId = $oldPlanId;
                }
            }

            $now = Carbon::now();
            $hasRemainingPeriod = $subscription->ends_at && $subscription->ends_at->isFuture();
            $anchor = $hasRemainingPeriod
                ? $subscription->ends_at->copy()
                : $now->copy();

            $nextEndsAt = $billingCycle === 'yearly' ? $anchor->copy()->addYear() : $anchor->copy()->addMonth();

            unset($metadata['scheduled_plan_id'], $metadata['scheduled_billing_cycle'], $metadata['scheduled_at']);

            // Early renewal into a lower-tier scheduled plan: extend paid time from
            // current ends_at, preserve current higher-tier entitlements until the
            // purchased period ends, and record deferred transition in metadata.
            $deferDowngradeUntilPeriodEnd = ($effectivePlanId !== $oldPlanId) && $hasRemainingPeriod;

            if ($deferDowngradeUntilPeriodEnd) {
                $metadata['paid_pending_downgrade'] = [
                    'plan_id'       => $effectivePlanId,
                    'billing_cycle' => $billingCycle,
                    'effective_at'  => $subscription->ends_at->toIso8601String(),
                ];
            } else {
                unset($metadata['paid_pending_downgrade']);
            }

            $subscription->update([
                'plan_id'       => $deferDowngradeUntilPeriodEnd ? $oldPlanId : $effectivePlanId,
                'status'        => 'active',
                'billing_cycle' => $deferDowngradeUntilPeriodEnd ? ($subscription->billing_cycle ?: $billingCycle) : $billingCycle,
                'trial_ends_at' => null,
                'renews_at'     => $nextEndsAt,
                'ends_at'       => $nextEndsAt,
                'metadata'      => $metadata,
            ]);

            BillingEvent::on($conn)->create([
                'subscription_id' => $subscription->id,
                'type'            => 'subscription_renewed',
                'description'     => 'Subscription renewed after verified payment',
                'payload'         => [
                    'old_plan_id'   => $oldPlanId,
                    'new_plan_id'   => $effectivePlanId,
                    'billing_cycle' => $billingCycle,
                    'ends_at'       => $nextEndsAt->toIso8601String(),
                    'deferred_until'=> $deferDowngradeUntilPeriodEnd ? $anchor->toIso8601String() : null,
                ],
            ]);

            if ($effectivePlanId !== $oldPlanId) {
                BillingEvent::on($conn)->create([
                    'subscription_id' => $subscription->id,
                    'type'            => $deferDowngradeUntilPeriodEnd ? 'downgrade_scheduled_paid' : 'downgrade_applied',
                    'description'     => $deferDowngradeUntilPeriodEnd
                        ? 'Scheduled plan downgrade renewal paid; current higher plan preserved until existing period ends'
                        : 'Scheduled plan downgrade applied at paid renewal',
                    'payload'         => [
                        'old_plan_id'   => $oldPlanId,
                        'new_plan_id'   => $effectivePlanId,
                        'billing_cycle' => $billingCycle,
                        'effective_at'  => $deferDowngradeUntilPeriodEnd ? $anchor->toIso8601String() : $now->toIso8601String(),
                        'ends_at'       => $nextEndsAt->toIso8601String(),
                    ],
                ]);
            }

            if ($subscription->organization_id) {
                $this->capabilityResolver->clearOrganizationCache($subscription->organization_id);
            } elseif ($repProviderId = $subscription->representativeProviderId()) {
                $this->capabilityResolver->clearCache($repProviderId);
            }

            return $subscription->fresh('plan');
        });
    }

    public function cancelSubscription(string $subscriptionId, ?string $reason = null): Subscription
    {
        $subscription = DB::transaction(function () use ($subscriptionId, $reason) {
            $subscription = Subscription::findOrFail($subscriptionId);

            $subscription->update([
                'status' => 'cancelled',
                'cancelled_at' => Carbon::now(),
                'cancel_reason' => $reason,
                'renews_at' => null,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_cancelled', 'Subscription cancelled', [
                'reason' => $reason,
            ]);

            return $subscription->fresh();
        });

        // CE-4: membership transitions invalidate capability caches.
        if ($repProviderId = $subscription->representativeProviderId()) {
            $this->capabilityResolver->clearCache($repProviderId);
        }

        return $subscription;
    }

    public function resumeSubscription(string $subscriptionId): Subscription
    {
        $subscription = DB::transaction(function () use ($subscriptionId) {
            $subscription = Subscription::findOrFail($subscriptionId);

            if (!$subscription->cancelled()) {
                throw new \Exception('Subscription is not cancelled');
            }

            $subscription->update([
                'status' => 'active',
                'cancelled_at' => null,
                'cancel_reason' => null,
            ]);

            // Set renewal date
            $renewsAt = $subscription->billing_cycle === 'yearly'
                ? Carbon::now()->addYear()
                : Carbon::now()->addMonth();

            $subscription->update([
                'renews_at' => $renewsAt,
                'ends_at' => $renewsAt,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_updated', 'Subscription resumed', [
                'renews_at' => $renewsAt->toIso8601String(),
            ]);

            return $subscription->fresh();
        });

        // CE-4: membership transitions invalidate capability caches.
        if ($repProviderId = $subscription->representativeProviderId()) {
            $this->capabilityResolver->clearCache($repProviderId);
        }

        return $subscription;
    }

    public function renewSubscription(string $subscriptionId): Subscription
    {
        $subscription = DB::transaction(function () use ($subscriptionId) {
            $subscription = Subscription::findOrFail($subscriptionId);

            if (!$subscription->isActive()) {
                throw new \Exception('Subscription is not active');
            }

            // Calculate new renewal date based on billing cycle
            $renewsAt = $subscription->billing_cycle === 'yearly'
                ? Carbon::now()->addYear()
                : Carbon::now()->addMonth();

            $subscription->update([
                'renews_at' => $renewsAt,
                'ends_at' => $renewsAt,
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_renewed', 'Subscription renewed', [
                'billing_cycle' => $subscription->billing_cycle,
                'renews_at' => $renewsAt->toIso8601String(),
            ]);

            return $subscription->fresh();
        });

        // CE-4: membership transitions invalidate capability caches.
        if ($repProviderId = $subscription->representativeProviderId()) {
            $this->capabilityResolver->clearCache($repProviderId);
        }

        return $subscription;
    }

    public function suspendSubscription(string $subscriptionId, ?string $reason = null): Subscription
    {
        $subscription = DB::transaction(function () use ($subscriptionId, $reason) {
            $subscription = Subscription::findOrFail($subscriptionId);

            $subscription->update([
                'status' => 'past_due',
            ]);

            // Record billing event
            $this->recordBillingEvent($subscription->id, 'subscription_suspended', 'Subscription suspended', [
                'reason' => $reason,
            ]);

            // Only dispatch the notification if a state transition actually occurred
            if ($subscription->wasChanged('status')) {
                event(new \App\Events\SubscriptionManualPaymentRequired(
                    $subscription->representativeProviderId(),
                    $subscription->id,
                    null
                ));
            }

            return $subscription->fresh();
        });

        // CE-4: membership transitions invalidate capability caches.
        if ($repProviderId = $subscription->representativeProviderId()) {
            $this->capabilityResolver->clearCache($repProviderId);
        }

        return $subscription;
    }

    /**
     * Transition trialing subscriptions whose trial window has closed to the
     * `expired` state.
     *
     * Idempotent and safe to run repeatedly (or concurrently): the query
     * selects only rows still in the `trialing` state with an elapsed
     * `trial_ends_at`, and each row is re-checked under a row lock before the
     * update so a payment that activated the subscription in the meantime wins.
     *
     * Subscription history and all business data are preserved — no rows are
     * deleted, and the durable `organization_trials` record is left untouched,
     * so an expired trial can never be restarted.
     *
     * @return int number of subscriptions transitioned to `expired`.
     */
    public function expireDueTrials(): int
    {
        // `subscriptions` is FORCE ROW LEVEL SECURITY protected, so the runtime
        // role (tybuel_app, NOBYPASSRLS) cannot see any row without an
        // app.current_organization_id. A scheduled sweep is a cross-tenant,
        // pre-tenant operation: discover the due rows through the sanctioned
        // privileged connection, then perform each transition inside that
        // Organization's RLS context so the write (and its WITH CHECK clause)
        // is scoped to the owning tenant.
        $due = Subscription::on(TenantBootstrap::connectionName())
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', Carbon::now())
            ->get(['id', 'organization_id']);

        $expired = 0;

        foreach ($due as $candidate) {
            $transitioned = RlsContext::run($candidate->organization_id, function () use ($candidate) {
                return DB::transaction(function () use ($candidate) {
                    $subscription = Subscription::whereKey($candidate->id)
                        ->where('status', 'trialing')
                        ->lockForUpdate()
                        ->first();

                    if (!$subscription) {
                        return false;
                    }

                    $subscription->update(['status' => 'expired']);

                    $this->recordBillingEvent($subscription->id, 'trial_ended', 'Trial ended', [
                        'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                    ]);

                    return true;
                });
            });

            if ($transitioned) {
                $this->capabilityResolver->clearOrganizationCache($candidate->organization_id);
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Transition active Organization paid subscriptions whose paid period
     * (`ends_at`) has closed to `expired`. If a lower plan was scheduled for
     * the renewal boundary, transition `plan_id` / `billing_cycle` to that
     * scheduled lower tier and clear scheduled metadata so unpaid reactivation
     * never retains the higher package.
     *
     * @return int number of subscriptions transitioned to `expired`.
     */
    public function expireDueSubscriptions(): int
    {
        $now = Carbon::now();

        $due = Subscription::on(TenantBootstrap::connectionName())
            ->where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->get(['id', 'organization_id']);

        $expired = 0;

        foreach ($due as $candidate) {
            $transitionedSub = RlsContext::run($candidate->organization_id, function () use ($candidate, $now) {
                return DB::transaction(function () use ($candidate, $now) {
                    $subscription = Subscription::whereKey($candidate->id)
                        ->where('status', 'active')
                        ->whereNotNull('ends_at')
                        ->where('ends_at', '<=', $now)
                        ->lockForUpdate()
                        ->first();

                    if (!$subscription) {
                        return null;
                    }

                    $oldPlanId = $subscription->plan_id;
                    $meta = $subscription->metadata ?? [];
                    $scheduledPlanId = $meta['scheduled_plan_id'] ?? null;
                    $scheduledCycle = $meta['scheduled_billing_cycle'] ?? $subscription->billing_cycle;

                    $nextPlanId = $oldPlanId;
                    $nextCycle = $subscription->billing_cycle;
                    $downgradeAppliedOnExpiry = false;

                    if ($scheduledPlanId) {
                        $scheduledPlan = Plan::find($scheduledPlanId);
                        if ($scheduledPlan && $scheduledPlan->is_active) {
                            $nextPlanId = $scheduledPlan->id;
                            $nextCycle = $scheduledCycle ?: $subscription->billing_cycle;
                            $downgradeAppliedOnExpiry = ($nextPlanId !== $oldPlanId);
                        }
                        unset($meta['scheduled_plan_id'], $meta['scheduled_billing_cycle'], $meta['scheduled_at']);
                    }

                    $subscription->update([
                        'status'        => 'expired',
                        'plan_id'       => $nextPlanId,
                        'billing_cycle' => $nextCycle,
                        'renews_at'     => null,
                        'metadata'      => $meta,
                    ]);

                    if ($downgradeAppliedOnExpiry) {
                        $this->recordBillingEvent($subscription->id, 'downgrade_applied', 'Scheduled downgrade transitioned at period end (unpaid)', [
                            'old_plan_id'   => $oldPlanId,
                            'new_plan_id'   => $nextPlanId,
                            'billing_cycle' => $nextCycle,
                            'ends_at'       => $subscription->ends_at?->toIso8601String(),
                        ]);
                    }

                    $this->recordBillingEvent($subscription->id, 'subscription_expired', 'Subscription period ended without verified renewal payment', [
                        'ends_at' => $subscription->ends_at?->toIso8601String(),
                        'plan_id' => $nextPlanId,
                    ]);

                    return $subscription->fresh('plan');
                });
            });

            if ($transitionedSub) {
                app(SubscriptionNotificationService::class)->notifyOrganizationSubscriptionExpired(
                    $transitionedSub,
                    TenantBootstrap::connectionName()
                );
                $this->capabilityResolver->clearOrganizationCache($candidate->organization_id);
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Apply early-paid scheduled downgrades whose current higher-tier period
     * (`paid_pending_downgrade.effective_at`) has now elapsed.
     */
    public function applyDuePaidDowngrades(): int
    {
        $now = Carbon::now();
        $adminConn = TenantBootstrap::connectionName();

        $candidates = Subscription::on($adminConn)
            ->where('status', 'active')
            ->whereNotNull('metadata->paid_pending_downgrade->plan_id')
            ->get(['id', 'organization_id', 'metadata']);

        $applied = 0;

        foreach ($candidates as $candidate) {
            $pending = $candidate->metadata['paid_pending_downgrade'] ?? null;
            if (!is_array($pending) || empty($pending['effective_at'])) {
                continue;
            }
            if (Carbon::parse((string) $pending['effective_at'])->isFuture()) {
                continue;
            }

            $transitioned = RlsContext::run($candidate->organization_id, function () use ($candidate, $now): bool {
                return DB::transaction(function () use ($candidate, $now): bool {
                    $subscription = Subscription::whereKey($candidate->id)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->first();

                    $pending = $subscription?->metadata['paid_pending_downgrade'] ?? null;
                    if (!$subscription || !is_array($pending) || empty($pending['plan_id']) || empty($pending['effective_at'])) {
                        return false;
                    }
                    if (Carbon::parse((string) $pending['effective_at'])->isFuture()) {
                        return false;
                    }

                    $targetPlan = Plan::find($pending['plan_id']);
                    if (!$targetPlan || !$targetPlan->is_active) {
                        return false;
                    }

                    $oldPlanId = $subscription->plan_id;
                    $meta = $subscription->metadata ?? [];
                    unset($meta['paid_pending_downgrade']);

                    $subscription->update([
                        'plan_id'       => $targetPlan->id,
                        'billing_cycle' => $pending['billing_cycle'] ?? $subscription->billing_cycle,
                        'metadata'      => $meta,
                    ]);

                    $this->recordBillingEvent($subscription->id, 'downgrade_applied', 'Early-paid scheduled plan downgrade applied at end of prior period', [
                        'old_plan_id'   => $oldPlanId,
                        'new_plan_id'   => $targetPlan->id,
                        'billing_cycle' => $subscription->billing_cycle,
                        'applied_at'    => $now->toIso8601String(),
                    ]);

                    return true;
                });
            });

            if ($transitioned) {
                $this->capabilityResolver->clearOrganizationCache($candidate->organization_id);
                $applied++;
            }
        }

        return $applied;
    }

    /**
     * Retire Organization-owned checkouts that were started but never paid.
     *
     * A `pending_payment` subscription is a self-serve checkout awaiting a
     * gateway payment. If it is left unpaid past the grace window it is
     * transitioned to the terminal `abandoned` status so it no longer lingers
     * as "awaiting payment". Nothing is deleted: the subscription and any
     * invoice/payment history are preserved, and the Organization is untouched.
     *
     * Safety properties:
     *   • Only `pending_payment` rows are considered — paid, trialing and
     *     genuinely overdue (`past_due`) subscriptions are never touched, and
     *     the partial unique index keeps `pending_payment` out of the live slot.
     *   • Idempotent and concurrency-safe: the transition re-checks the status
     *     under a row lock (`FOR UPDATE`), so a second sweep, or a sweep racing
     *     a verified payment, is a no-op — the winner is whichever commits last,
     *     and a payment always activates the row unconditionally
     *     (`activateSubscription`), so a paid checkout can never be left abandoned.
     *   • Cross-tenant safe: `subscriptions` is FORCE ROW LEVEL SECURITY
     *     protected, so stale rows are discovered through the sanctioned
     *     privileged connection and each transition runs inside the owning
     *     Organization's RLS context (mirrors expireDueTrials()).
     *
     * @return int number of checkouts transitioned to `abandoned`.
     */
    public function expireAbandonedCheckouts(int $graceHours = self::ABANDONED_CHECKOUT_GRACE_HOURS): int
    {
        $cutoff = Carbon::now()->subHours($graceHours);

        $stale = Subscription::on(TenantBootstrap::connectionName())
            ->where('status', Subscription::STATUS_PENDING_PAYMENT)
            ->where('created_at', '<=', $cutoff)
            ->get(['id', 'organization_id']);

        $abandoned = 0;

        foreach ($stale as $candidate) {
            $transitioned = RlsContext::run($candidate->organization_id, function () use ($candidate, $graceHours) {
                return DB::transaction(function () use ($candidate, $graceHours) {
                    // Re-check under a row lock: if a verified payment activated
                    // the checkout (or another sweep already retired it) in the
                    // meantime, this finds nothing and changes nothing.
                    $subscription = Subscription::whereKey($candidate->id)
                        ->where('status', Subscription::STATUS_PENDING_PAYMENT)
                        ->lockForUpdate()
                        ->first();

                    if (!$subscription) {
                        return false;
                    }

                    $subscription->update(['status' => Subscription::STATUS_ABANDONED]);

                    $this->recordBillingEvent($subscription->id, 'checkout_abandoned', 'Abandoned checkout expired', [
                        'grace_hours' => $graceHours,
                    ]);

                    return true;
                });
            });

            if ($transitioned) {
                $abandoned++;
            }
        }

        return $abandoned;
    }

    public function checkSubscriptionStatus(string $providerId): array
    {
        $subscription = $this->getSubscriptionByProvider($providerId);

        if (!$subscription) {
            // No subscription yet: report the Organization's trial eligibility so
            // the client can offer the one-time trial instead of a bare "none".
            $organization = Provider::find($providerId)?->organization;
            $trialConsumed = $organization ? $this->hasConsumedTrial($organization->id) : false;

            return [
                'has_subscription' => false,
                'status' => 'none',
                'trial_days' => self::TRIAL_DAYS,
                'trial_consumed' => $trialConsumed,
                'can_start_trial' => $organization !== null && !$trialConsumed,
            ];
        }

        return [
            'has_subscription' => true,
            'status' => $subscription->status,
            'is_active' => $subscription->isActive(),
            'is_trialing' => $subscription->isTrialing(),
            'on_trial' => $subscription->onTrial(),
            'cancelled' => $subscription->cancelled(),
            'on_grace_period' => $subscription->onGracePeriod(),
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'renews_at' => $subscription->renews_at?->toIso8601String(),
            'ends_at' => $subscription->ends_at?->toIso8601String(),
        ];
    }

    public function recordBillingEvent(string $subscriptionId, string $type, string $description, array $payload = []): void
    {
        BillingEvent::create([
            'subscription_id' => $subscriptionId,
            'type' => $type,
            'description' => $description,
            'payload' => $payload,
        ]);
    }

    /**
     * Detect if a plan change would result in overage (downgrade scenario).
     * 
     * @param string $subscriptionId - The subscription ID
     * @param string $oldPlanId - The current plan ID
     * @param string $newPlanId - The new plan ID
     * @param string $providerId - The salon ID
     * @return array - Information about overage detection
     */
    private function detectDowngradeOverage(string $subscriptionId, string $oldPlanId, string $newPlanId, string $providerId): array
    {
        $overageResources = [];
        
        // Get quota resources to check
        $quotaResources = ['STAFF_SEAT', 'BRANCH', 'STORAGE_GB'];
        
        foreach ($quotaResources as $resourceCode) {
            // Get current usage
            $currentUsage = $this->capabilityResolver->usage($providerId, $resourceCode);
            
            // Get new plan limit (without add-ons for downgrade check)
            $newPlanLimit = $this->getPlanLimit($newPlanId, $resourceCode);
            
            // If new plan has lower limit and current usage exceeds it
            if ($newPlanLimit !== -1 && $currentUsage > $newPlanLimit) {
                $overageResources[] = [
                    'resource' => $resourceCode,
                    'current_usage' => $currentUsage,
                    'new_limit' => $newPlanLimit,
                    'overage_amount' => $currentUsage - $newPlanLimit,
                ];
            }
        }
        
        return [
            'has_overage' => count($overageResources) > 0,
            'overage_resources' => $overageResources,
        ];
    }

    /**
     * Get the base limit for a resource from a plan (excluding add-ons).
     * 
     * @param string $planId - The plan ID
     * @param string $resourceCode - The resource code
     * @return int - The limit (-1 for unlimited)
     */
    private function getPlanLimit(string $planId, string $resourceCode): int
    {
        $entitlement = \App\Models\PlanEntitlement::where('plan_id', $planId)
            ->where('resource_code', $resourceCode)
            ->where('is_active', true)
            ->first();

        return $entitlement ? $entitlement->limit : 0;
    }
}
