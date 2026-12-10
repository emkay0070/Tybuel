<?php

namespace App\Services;

use App\Exceptions\TrialAlreadyConsumedException;
use App\Models\Plan;
use App\Models\Specialist;
use App\Models\SpecialistSubscription;
use App\Models\SpecialistTrial;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * SpecialistSubscriptionService — manages global Specialist-owned subscriptions
 * and the one-time 30-day no-card trial lifecycle.
 *
 * Independent of Organization subscriptions (`Subscription` / `organization_trials`):
 * a Specialist's subscription is tied exclusively to `specialists.id`, never to
 * Provider assignments, Locations, or a personal Organization.
 */
class SpecialistSubscriptionService
{
    public const TRIAL_DAYS = 30;

    public function __construct(
        private readonly SpecialistCapabilityResolver $capabilityResolver
    ) {}

    /**
     * Grant the one-time 30-day no-card trial to a newly registered Specialist.
     *
     * Idempotent / concurrency-safe: if a trial record already exists, returns
     * null without issuing a second trial.
     */
    public function startTrialForNewSpecialist(
        string $specialistId,
        ?string $connection = null
    ): ?SpecialistSubscription {
        $conn = $connection ?? DB::getDefaultConnection();

        try {
            return DB::connection($conn)->transaction(function () use ($specialistId, $conn): ?SpecialistSubscription {
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_specialist_id', ?, true)",
                    [$specialistId]
                );

                $specialist = Specialist::on($conn)->find($specialistId);
                if (!$specialist) {
                    return null;
                }

                // If the plan catalogue isn't seeded (e.g. minimal isolated test), skip gracefully.
                $trialPlan = Plan::on($conn)
                    ->where('provider_type', 'specialist')
                    ->where('slug', 'specialist-pro')
                    ->where('is_active', true)
                    ->first();

                if (!$trialPlan) {
                    return null;
                }

                return $this->startTrial($specialist, $conn);
            });
        } catch (TrialAlreadyConsumedException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Start the Specialist's one-time 30-day free trial atomically.
     *
     * @throws TrialAlreadyConsumedException if the Specialist already used their trial
     * @throws InvalidArgumentException if the Specialist already holds a live subscription
     */
    public function startTrial(Specialist $specialist, ?string $connection = null): SpecialistSubscription
    {
        $conn = $connection ?? DB::getDefaultConnection();

        try {
            $subscription = DB::connection($conn)->transaction(function () use ($specialist, $conn): SpecialistSubscription {
                // Satisfy specialist-self RLS inside the transaction even when called
                // from an unauthenticated registration request.
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_specialist_id', ?, true)",
                    [$specialist->id]
                );

                // Lock specialist row to serialize concurrent trial requests.
                Specialist::on($conn)
                    ->where('id', $specialist->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (SpecialistTrial::on($conn)->where('specialist_id', $specialist->id)->exists()) {
                    throw new TrialAlreadyConsumedException(
                        'Your 30-day free trial has already been used for this specialist profile.'
                    );
                }

                if (SpecialistSubscription::on($conn)->where('specialist_id', $specialist->id)->live()->exists()) {
                    throw new InvalidArgumentException(
                        'This specialist already has a live subscription.'
                    );
                }

                $trialPlan = Plan::on($conn)
                    ->where('provider_type', 'specialist')
                    ->where('slug', 'specialist-pro')
                    ->where('is_active', true)
                    ->first();

                if (!$trialPlan) {
                    throw new RuntimeException('Specialist Pro trial plan is not configured.');
                }

                $now = Carbon::now();
                $trialEndsAt = $now->copy()->addDays(self::TRIAL_DAYS);

                $subscription = SpecialistSubscription::on($conn)->create([
                    'specialist_id' => $specialist->id,
                    'plan_id'       => $trialPlan->id,
                    'status'        => SpecialistSubscription::STATUS_TRIALING,
                    'starts_at'     => $now,
                    'trial_ends_at' => $trialEndsAt,
                    'ends_at'       => $trialEndsAt,
                ]);

                SpecialistTrial::on($conn)->create([
                    'specialist_id'              => $specialist->id,
                    'plan_id'                    => $trialPlan->id,
                    'specialist_subscription_id' => $subscription->id,
                    'started_at'                 => $now,
                    'trial_ends_at'              => $trialEndsAt,
                ]);

                return $subscription;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new TrialAlreadyConsumedException(
                    'Your 30-day free trial has already been used for this specialist profile.'
                );
            }
            throw $e;
        }

        $this->capabilityResolver->clearCache($specialist->id);

        return $subscription;
    }

    public function hasConsumedTrial(string $specialistId): bool
    {
        return SpecialistTrial::where('specialist_id', $specialistId)->exists();
    }

    public function getCanonicalSubscription(string $specialistId): ?SpecialistSubscription
    {
        return SpecialistSubscription::with('plan')
            ->where('specialist_id', $specialistId)
            ->canonical()
            ->first();
    }

    /**
     * Active commercially offered Specialist plans (no permanent Free plan).
     */
    public function getAvailablePlans(): Collection
    {
        return Plan::forProvider('specialist')
            ->active()
            ->where('slug', '!=', 'specialist-free')
            ->ordered()
            ->get();
    }

    /**
     * Request a plan transition for a Specialist.
     *
     * - Trial-to-paid, active upgrades (Starter -> Pro), and monthly-to-yearly
     *   switches NEVER mutate `plan_id` or `status` before payment verification.
     * - Paid active downgrades (Pro -> Starter) are scheduled for renewal.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function requestPlanChange(
        Specialist $specialist,
        string $newPlanId,
        ?string $billingCycle = null
    ): array {
        return DB::transaction(function () use ($specialist, $newPlanId, $billingCycle): array {
            DB::statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$specialist->id]
            );

            $subscription = SpecialistSubscription::where('specialist_id', $specialist->id)
                ->live()
                ->lockForUpdate()
                ->first();

            if (!$subscription || !$subscription->isActive()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'subscription' => ['An active or unexpired trial subscription is required. Please complete payment to activate a plan.'],
                ]);
            }

            $currentPlan = Plan::findOrFail($subscription->plan_id);
            $newPlan = Plan::findOrFail($newPlanId);

            if (!$newPlan->is_active || $newPlan->provider_type !== 'specialist' || $newPlan->slug === 'specialist-free') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'plan_id' => ['The selected Specialist plan is not available.'],
                ]);
            }

            $currentCycle = $subscription->billing_cycle ?: 'monthly';
            $targetCycle = $billingCycle ?: $currentCycle;
            if (!in_array($targetCycle, ['monthly', 'yearly'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'billing_cycle' => ['Billing cycle must be monthly or yearly.'],
                ]);
            }

            if ($subscription->plan_id === $newPlan->id && $currentCycle === $targetCycle && $subscription->status === SpecialistSubscription::STATUS_ACTIVE) {
                if (!empty($subscription->metadata['scheduled_plan_id'])) {
                    $metadata = $subscription->metadata ?? [];
                    unset($metadata['scheduled_plan_id'], $metadata['scheduled_billing_cycle'], $metadata['scheduled_at']);
                    $subscription->update(['metadata' => $metadata]);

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
                    'plan_id' => ['The selected Specialist plan does not have a valid commercial price.'],
                ]);
            }

            $isTrial = $subscription->status === SpecialistSubscription::STATUS_TRIALING;
            $isCycleUpgrade = $currentCycle === 'monthly' && $targetCycle === 'yearly';
            $isUpgrade = $isTrial || $targetPrice > $currentPrice || $isCycleUpgrade;

            if ($isUpgrade) {
                $billingPurpose = $isTrial
                    ? \App\Models\SpecialistInvoice::PURPOSE_TRIAL_CONVERSION
                    : ($targetPrice > $currentPrice
                        ? \App\Models\SpecialistInvoice::PURPOSE_UPGRADE
                        : \App\Models\SpecialistInvoice::PURPOSE_CYCLE_CHANGE);

                $invoice = app(SpecialistBillingService::class)->createInvoice(
                    $specialist,
                    $newPlan,
                    $targetCycle,
                    $billingPurpose,
                    $subscription
                );

                return [
                    'action'         => 'payment_required',
                    'subscription'   => $subscription->fresh('plan'),
                    'invoice'        => $invoice->load('plan'),
                    'target_plan'    => $newPlan,
                    'billing_cycle'  => $targetCycle,
                    'payable_amount' => (float) $invoice->total,
                    'currency'       => $invoice->currency,
                    'prorated'       => (bool) ($invoice->metadata['prorated'] ?? false),
                ];
            }

            // Paid active downgrade (Pro -> Starter): schedule for renewal.
            $metadata = $subscription->metadata ?? [];
            $metadata['scheduled_plan_id'] = $newPlan->id;
            $metadata['scheduled_billing_cycle'] = $targetCycle;
            $metadata['scheduled_at'] = Carbon::now()->toIso8601String();

            $subscription->update([
                'metadata' => $metadata,
            ]);

            return [
                'action'       => 'downgrade_scheduled',
                'subscription' => $subscription->fresh('plan'),
                'effective_at' => $subscription->ends_at?->toIso8601String(),
            ];
        });
    }

    /**
     * Activate a paid Specialist plan ONLY after verified payment confirmation.
     *
     * Supports: initial_paid, trial_conversion, upgrade (preserving current period
     * when prorated), cycle_change, renewal (extending from max(ends_at, now)),
     * and reactivation after expiry. Preserves `specialist_trials` intact.
     */
    public function activatePaidPlan(
        Specialist $specialist,
        Plan $plan,
        string $billingCycle = 'monthly',
        string $billingPurpose = 'initial_paid',
        bool $isProratedSameCycle = false,
        ?string $connection = null
    ): SpecialistSubscription {
        if (!$plan->is_active || $plan->provider_type !== 'specialist' || $plan->slug === 'specialist-free') {
            throw new InvalidArgumentException('Invalid Specialist plan for paid activation.');
        }

        if (!in_array($billingCycle, ['monthly', 'yearly'], true)) {
            throw new InvalidArgumentException('Billing cycle must be monthly or yearly.');
        }

        $conn = $connection ?? DB::getDefaultConnection();

        $subscription = DB::connection($conn)->transaction(function () use (
            $specialist,
            $plan,
            $billingCycle,
            $billingPurpose,
            $isProratedSameCycle,
            $conn
        ): SpecialistSubscription {
            DB::connection($conn)->statement(
                "SELECT set_config('app.current_specialist_id', ?, true)",
                [$specialist->id]
            );

            $live = SpecialistSubscription::on($conn)
                ->where('specialist_id', $specialist->id)
                ->live()
                ->lockForUpdate()
                ->first();

            $now = Carbon::now();

            if ($billingPurpose === 'renewal' && $live && $live->status === SpecialistSubscription::STATUS_ACTIVE) {
                $anchor = ($live->ends_at && $live->ends_at->isFuture()) ? $live->ends_at->copy() : $now->copy();
                $renewsAt = $billingCycle === 'yearly' ? $anchor->copy()->addYear() : $anchor->copy()->addMonth();
                $endsAt = $renewsAt;
            } elseif (
                $isProratedSameCycle
                && $live
                && $live->status === SpecialistSubscription::STATUS_ACTIVE
                && ($live->billing_cycle ?: 'monthly') === $billingCycle
                && $live->ends_at
                && $live->ends_at->isFuture()
            ) {
                $renewsAt = $live->renews_at ?? $live->ends_at;
                $endsAt = $live->ends_at;
            } else {
                $needsNewCycle = !$live
                    || $live->status !== SpecialistSubscription::STATUS_ACTIVE
                    || ($live->billing_cycle ?: 'monthly') !== $billingCycle
                    || $live->ends_at === null
                    || $live->ends_at->isPast()
                    || in_array($billingPurpose, ['initial_paid', 'trial_conversion', 'reactivation', 'cycle_change'], true);

                $renewsAt = $needsNewCycle
                    ? ($billingCycle === 'yearly' ? $now->copy()->addYear() : $now->copy()->addMonth())
                    : ($live->renews_at ?? $live->ends_at);
                $endsAt = $needsNewCycle ? $renewsAt : $live->ends_at;
            }

            if ($live) {
                $metadata = $live->metadata ?? [];
                unset($metadata['scheduled_plan_id'], $metadata['scheduled_billing_cycle'], $metadata['scheduled_at']);

                $live->update([
                    'plan_id'       => $plan->id,
                    'status'        => SpecialistSubscription::STATUS_ACTIVE,
                    'billing_cycle' => $billingCycle,
                    'trial_ends_at' => null,
                    'starts_at'     => $live->starts_at ?? $now,
                    'renews_at'     => $renewsAt,
                    'ends_at'       => $endsAt,
                    'metadata'      => $metadata,
                ]);

                return $live->fresh('plan');
            }

            return SpecialistSubscription::on($conn)->create([
                'specialist_id' => $specialist->id,
                'plan_id'       => $plan->id,
                'status'        => SpecialistSubscription::STATUS_ACTIVE,
                'billing_cycle' => $billingCycle,
                'starts_at'     => $now,
                'renews_at'     => $renewsAt,
                'ends_at'       => $endsAt,
            ])->fresh('plan');
        });

        $this->capabilityResolver->clearCache($specialist->id);

        return $subscription;
    }

    /**
     * Transition trialing Specialist subscriptions whose trial window has ended to `expired`.
     */
    public function expireDueTrials(): int
    {
        $conn = TenantBootstrap::connectionName();
        $now = Carbon::now();

        $due = SpecialistSubscription::on($conn)
            ->where('status', SpecialistSubscription::STATUS_TRIALING)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', $now)
            ->get(['id', 'specialist_id']);

        $expired = 0;

        foreach ($due as $candidate) {
            $transitioned = DB::connection($conn)->transaction(function () use ($candidate, $now, $conn): bool {
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_specialist_id', ?, true)",
                    [$candidate->specialist_id]
                );

                $sub = SpecialistSubscription::on($conn)
                    ->whereKey($candidate->id)
                    ->where('status', SpecialistSubscription::STATUS_TRIALING)
                    ->whereNotNull('trial_ends_at')
                    ->where('trial_ends_at', '<=', $now)
                    ->lockForUpdate()
                    ->first();

                if (!$sub) {
                    return false;
                }

                $sub->update(['status' => SpecialistSubscription::STATUS_EXPIRED]);
                app(SubscriptionNotificationService::class)->notifySpecialistTrialExpired($sub, $conn);

                return true;
            });

            if ($transitioned) {
                $this->capabilityResolver->clearCache($candidate->specialist_id);
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Transition paid active Specialist subscriptions whose period (`ends_at`) has closed to `expired`.
     * Applies any scheduled lower plan onto the expired row and clears scheduled metadata so unpaid
     * reactivation cannot retain the higher tier.
     */
    public function expireDueSubscriptions(): int
    {
        $conn = TenantBootstrap::connectionName();
        $now = Carbon::now();

        $due = SpecialistSubscription::on($conn)
            ->where('status', SpecialistSubscription::STATUS_ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->get(['id', 'specialist_id']);

        $expired = 0;

        foreach ($due as $candidate) {
            $transitioned = DB::connection($conn)->transaction(function () use ($candidate, $now, $conn): bool {
                DB::connection($conn)->statement(
                    "SELECT set_config('app.current_specialist_id', ?, true)",
                    [$candidate->specialist_id]
                );

                $sub = SpecialistSubscription::on($conn)
                    ->whereKey($candidate->id)
                    ->where('status', SpecialistSubscription::STATUS_ACTIVE)
                    ->whereNotNull('ends_at')
                    ->where('ends_at', '<=', $now)
                    ->lockForUpdate()
                    ->first();

                if (!$sub) {
                    return false;
                }

                $meta = $sub->metadata ?? [];
                $nextPlanId = $sub->plan_id;
                $nextCycle = $sub->billing_cycle;

                if (!empty($meta['scheduled_plan_id'])) {
                    $scheduledPlan = Plan::on($conn)->find($meta['scheduled_plan_id']);
                    if ($scheduledPlan && $scheduledPlan->is_active && $scheduledPlan->provider_type === 'specialist' && $scheduledPlan->slug !== 'specialist-free') {
                        $nextPlanId = $scheduledPlan->id;
                        $nextCycle = $meta['scheduled_billing_cycle'] ?? $sub->billing_cycle;
                    }
                    unset($meta['scheduled_plan_id'], $meta['scheduled_billing_cycle'], $meta['scheduled_at']);
                }

                $sub->update([
                    'status'        => SpecialistSubscription::STATUS_EXPIRED,
                    'plan_id'       => $nextPlanId,
                    'billing_cycle' => $nextCycle,
                    'renews_at'     => null,
                    'metadata'      => $meta,
                ]);
                app(SubscriptionNotificationService::class)->notifySpecialistSubscriptionExpired($sub, $conn);

                return true;
            });

            if ($transitioned) {
                $this->capabilityResolver->clearCache($candidate->specialist_id);
                $expired++;
            }
        }

        return $expired;
    }
}
