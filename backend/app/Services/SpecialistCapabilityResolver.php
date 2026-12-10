<?php

namespace App\Services;

use App\Models\PlanEntitlement;
use App\Models\SpecialistSubscription;
use App\Models\SpecialistTrial;
use Illuminate\Support\Facades\Cache;

/**
 * SpecialistCapabilityResolver — authoritative resolver for Specialist plan-based capabilities.
 *
 * Commercial model:
 * - Active, unexpired subscriptions (paid `active` or unexpired `trialing`) grant their plan entitlements.
 * - Expired trials, cancelled/expired/past_due subscriptions, or missing subscriptions do NOT grant
 *   a permanent Free plan.
 * - Account settings & profile viewing (`SPECIALIST_SETTINGS`, `SPECIALIST_PROFILE`) remain accessible
 *   so the Specialist can view subscription status, billing information, and their own data.
 */
class SpecialistCapabilityResolver
{
    private const CACHE_TTL = 300; // 5 minutes

    /**
     * Capabilities preserved even when no active/unexpired subscription exists,
     * so the Specialist can manage account settings, view billing/subscription
     * status, and access their own profile.
     */
    private const ACCOUNT_PRESERVED_CAPABILITIES = [
        'SPECIALIST_SETTINGS',
        'SPECIALIST_PROFILE',
    ];

    private const ALL_CAPABILITY_CODES = [
        'SPECIALIST_WORKSPACE',
        'SPECIALIST_CALENDAR',
        'SPECIALIST_APPOINTMENTS',
        'SPECIALIST_PROFILE',
        'SPECIALIST_CRAFT',
        'SPECIALIST_CLIENTS',
        'SPECIALIST_SETTINGS',
        'SPECIALIST_VERIFICATION',
        'SPECIALIST_CAREER',
        'SPECIALIST_INTELLIGENCE',
        'SPECIALIST_FINANCE',
        'SPECIALIST_JOURNEY',
        'SPECIALIST_CLIENT_INSIGHTS',
    ];

    public function allows(string $specialistId, string $featureCode): bool
    {
        if (in_array($featureCode, self::ACCOUNT_PRESERVED_CAPABILITIES, true)) {
            return true;
        }

        // Subscription eligibility (active window / trial window) is evaluated
        // fresh outside the cache so expiry revokes paid capabilities instantly.
        $subscription = $this->getActiveSubscription($specialistId);

        if (!$subscription || !$subscription->plan) {
            return false;
        }

        $cacheKey = "specialist_capability:allows:{$specialistId}:{$subscription->plan->id}:{$featureCode}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($subscription, $featureCode): bool {
            $entitlement = PlanEntitlement::where('plan_id', $subscription->plan->id)
                ->where('resource_code', $featureCode)
                ->where('is_active', true)
                ->first();

            return $entitlement !== null && $entitlement->limit > 0;
        });
    }

    public function getCapabilitiesSummary(string $specialistId): array
    {
        $activeSub = $this->getActiveSubscription($specialistId);
        $canonicalSub = $activeSub ?? SpecialistSubscription::with('plan')
            ->where('specialist_id', $specialistId)
            ->canonical()
            ->first();

        $trialConsumed = SpecialistTrial::where('specialist_id', $specialistId)->exists();

        if ($activeSub) {
            $effectiveStatus = $activeSub->status;
        } elseif ($canonicalSub) {
            $effectiveStatus = $canonicalSub->isTrialExpired()
                ? 'trial_expired'
                : $canonicalSub->status;
        } else {
            $effectiveStatus = 'none';
        }

        $features = array_fill_keys(self::ALL_CAPABILITY_CODES, false);
        foreach (self::ACCOUNT_PRESERVED_CAPABILITIES as $preserved) {
            $features[$preserved] = true;
        }

        if ($activeSub && $activeSub->plan) {
            $entitlements = PlanEntitlement::where('plan_id', $activeSub->plan->id)
                ->whereHas('resource', fn ($q) => $q->where('type', 'feature'))
                ->where('is_active', true)
                ->get();

            foreach ($entitlements as $entitlement) {
                $features[$entitlement->resource_code] = $entitlement->limit > 0;
            }
        }

        $isTrialing = $activeSub !== null && $activeSub->isTrialing();
        $daysRemaining = $isTrialing && $activeSub->trial_ends_at
            ? max(0, (int) now()->startOfDay()->diffInDays($activeSub->trial_ends_at->copy()->startOfDay(), false))
            : 0;

        $scheduledPlanId = $canonicalSub?->metadata['scheduled_plan_id'] ?? null;
        $scheduledPlan = $scheduledPlanId ? \App\Models\Plan::find($scheduledPlanId) : null;

        return [
            'has_subscription' => $activeSub !== null,
            'plan' => ($activeSub && $activeSub->plan) ? [
                'id'   => $activeSub->plan->id,
                'slug' => $activeSub->plan->slug,
                'name' => $activeSub->plan->name,
            ] : null,
            'subscription' => [
                'status'           => $effectiveStatus,
                'is_active'        => $activeSub !== null,
                'is_trialing'      => $isTrialing,
                'billing_cycle'    => $canonicalSub?->billing_cycle,
                'trial_started_at' => $canonicalSub?->starts_at?->toIso8601String(),
                'trial_ends_at'    => $canonicalSub?->trial_ends_at?->toIso8601String(),
                'days_remaining'   => $daysRemaining,
                'renews_at'        => $canonicalSub?->renews_at?->toIso8601String(),
                'ends_at'          => $canonicalSub?->ends_at?->toIso8601String(),
                'trial_consumed'   => $trialConsumed,
                'trial_days'       => SpecialistSubscriptionService::TRIAL_DAYS,
                'scheduled_plan'   => $scheduledPlan ? [
                    'id'            => $scheduledPlan->id,
                    'slug'          => $scheduledPlan->slug,
                    'name'          => $scheduledPlan->name,
                    'billing_cycle' => $canonicalSub?->metadata['scheduled_billing_cycle'] ?? $canonicalSub?->billing_cycle ?? 'monthly',
                    'effective_at'  => $canonicalSub?->ends_at?->toIso8601String(),
                ] : null,
            ],
            'features' => $features,
        ];
    }

    public function clearCache(string $specialistId): void
    {
        $planIds = \App\Models\Plan::where('provider_type', 'specialist')->pluck('id');

        foreach (self::ALL_CAPABILITY_CODES as $featureCode) {
            Cache::forget("specialist_capability:allows:{$specialistId}:{$featureCode}");
            foreach ($planIds as $planId) {
                Cache::forget("specialist_capability:allows:{$specialistId}:{$planId}:{$featureCode}");
            }
        }
    }

    /**
     * Resolve the Specialist's currently active, unexpired subscription.
     * Expired trials (trial_ends_at <= now()) and expired active rows return null.
     */
    private function getActiveSubscription(string $specialistId): ?SpecialistSubscription
    {
        $candidates = SpecialistSubscription::with('plan')
            ->where('specialist_id', $specialistId)
            ->whereIn('status', [
                SpecialistSubscription::STATUS_ACTIVE,
                SpecialistSubscription::STATUS_TRIALING,
            ])
            ->orderByDesc('created_at')
            ->get();

        foreach ($candidates as $candidate) {
            if ($candidate->isActive()) {
                return $candidate;
            }
        }

        return null;
    }
}
