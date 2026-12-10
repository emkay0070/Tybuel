<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\PlanEntitlement;
use App\Models\ProviderCapacity;
use App\Models\BillingResource;
use App\Models\Usage;
use App\Models\Provider;
use App\Models\Location;
use App\Models\SpecialistAssignment;
use Illuminate\Support\Facades\Cache;

/**
 * CapabilityResolver - Single authoritative brain for plan-based capabilities
 * 
 * This service is the ONLY place that should answer capability questions.
 * It combines:
 * - Plan entitlements (from subscription)
 * - Purchased add-on capacity (from ProviderCapacity)
 * - Actual usage (from Usage/UsageService)
 * 
 * Effective capability = Plan entitlement + Purchased capacity - Consumed usage
 */
class CapabilityResolver
{
    private const CACHE_TTL = 300; // 5 minutes

    /**
     * Quota resources owned Organization-wide: their limit and usage are
     * measured across every Provider beneath the Organization.
     */
    private const ORG_WIDE_RESOURCES = ['STAFF_SEAT', 'BRANCH'];

    /**
     * Check if a provider has access to a specific feature.
     * 
     * @param string $providerId
     * @param string $featureCode e.g., 'CALENDAR_WEEK', 'CUSTOMER_PORTAL'
     * @return bool
     */
    public function allows(string $providerId, string $featureCode): bool
    {
        // Subscription eligibility (status + trial window) is evaluated on every
        // call and is deliberately NOT cached, so a trial expiry or status
        // change takes effect immediately. Only the status-independent
        // entitlement lookup is cached, keyed by the effective plan at `now()`.
        $subscription = $this->getSubscriptionByProvider($providerId);

        if (!$this->subscriptionGrantsEntitlements($subscription)) {
            return false;
        }

        $effectivePlanId = $this->effectivePlanId($subscription);
        $cacheKey = "capability:allows:{$providerId}:{$effectivePlanId}:{$featureCode}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($effectivePlanId, $featureCode) {
            // Check if feature is enabled in plan entitlements
            $entitlement = PlanEntitlement::where('plan_id', $effectivePlanId)
                ->where('resource_code', $featureCode)
                ->where('is_active', true)
                ->first();

            // Features have limit = 1 (enabled) or 0 (disabled)
            return $entitlement && $entitlement->limit > 0;
        });
    }

    /**
     * Get the effective limit for a quota resource (staff, branches, storage).
     * 
     * @param string $providerId
     * @param string $resourceCode e.g., 'STAFF_SEAT', 'BRANCH', 'STORAGE_GB'
     * @return int -1 for unlimited
     */
    public function limit(string $providerId, string $resourceCode): int
    {
        // Eligibility is checked fresh (never cached) — see allows().
        $subscription = $this->getSubscriptionByProvider($providerId);

        if (!$this->subscriptionGrantsEntitlements($subscription)) {
            return 0;
        }

        $effectivePlanId = $this->effectivePlanId($subscription);
        $cacheKey = "capability:limit:{$providerId}:{$effectivePlanId}:{$resourceCode}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($providerId, $resourceCode, $effectivePlanId) {
            // Get base limit from plan entitlement
            $entitlement = PlanEntitlement::where('plan_id', $effectivePlanId)
                ->where('resource_code', $resourceCode)
                ->where('is_active', true)
                ->first();

            $baseLimit = $entitlement ? $entitlement->limit : 0;

            // If base limit is unlimited, return immediately
            if ($baseLimit === -1) {
                return -1;
            }

            // Add purchased capacity from add-ons
            $additionalCapacity = $this->purchasedCapacity($providerId, $resourceCode);

            return $baseLimit + $additionalCapacity;
        });
    }

    /**
     * Get current usage for a resource from the source of truth.
     * 
     * @param string $providerId
     * @param string $resourceCode
     * @return int
     */
    public function usage(string $providerId, string $resourceCode): int
    {
        return match($resourceCode) {
            'STAFF_SEAT' => $this->getStaffCount($providerId),
            'BRANCH' => $this->getBranchCount($providerId),
            'STORAGE_GB' => $this->getStorageUsage($providerId),
            'SMS', 'AI_REQUEST', 'EMAIL', 'WHATSAPP' => $this->getCreditUsage($providerId, $resourceCode),
            default => 0,
        };
    }

    /**
     * Check if a provider can add more of a quota resource.
     * 
     * @param string $providerId
     * @param string $resourceCode
     * @return bool
     */
    public function canAdd(string $providerId, string $resourceCode): bool
    {
        $limit = $this->limit($providerId, $resourceCode);
        
        // Unlimited resources can always be added
        if ($limit === -1) {
            return true;
        }

        $currentUsage = $this->usage($providerId, $resourceCode);
        
        return $currentUsage < $limit;
    }

    /**
     * Get remaining capacity for a quota resource.
     * 
     * @param string $providerId
     * @param string $resourceCode
     * @return int -1 for unlimited
     */
    public function remaining(string $providerId, string $resourceCode): int
    {
        $limit = $this->limit($providerId, $resourceCode);
        
        if ($limit === -1) {
            return -1;
        }

        $currentUsage = $this->usage($providerId, $resourceCode);
        
        return max(0, $limit - $currentUsage);
    }

    /**
     * Get available credit balance.
     * 
     * @param string $providerId
     * @param string $creditCode e.g., 'SMS', 'AI_REQUEST'
     * @return int
     */
    public function credits(string $providerId, string $creditCode): int
    {
        // Eligibility is checked fresh (never cached) — see allows().
        $subscription = $this->getSubscriptionByProvider($providerId);

        if (!$this->subscriptionGrantsEntitlements($subscription)) {
            return 0;
        }

        $effectivePlanId = $this->effectivePlanId($subscription);
        $cacheKey = "capability:credits:{$providerId}:{$effectivePlanId}:{$creditCode}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($providerId, $creditCode, $effectivePlanId) {
            // Get included credits from plan
            $entitlement = PlanEntitlement::where('plan_id', $effectivePlanId)
                ->where('resource_code', $creditCode)
                ->where('is_active', true)
                ->first();

            $includedCredits = $entitlement ? $entitlement->limit : 0;

            // If unlimited, return immediately
            if ($includedCredits === -1) {
                return -1;
            }

            // Add purchased credits from add-ons
            $purchasedCredits = ProviderCapacity::active()
                ->forProvider($providerId)
                ->forResource($creditCode)
                ->sum('additional_capacity');

            // Subtract consumed credits
            $consumedCredits = $this->getCreditUsage($providerId, $creditCode);

            return max(0, $includedCredits + $purchasedCredits - $consumedCredits);
        });
    }

    /**
     * Check if a provider is over limit for a resource (grandfathering state).
     * 
     * @param string $providerId
     * @param string $resourceCode
     * @return bool
     */
    public function isOverLimit(string $providerId, string $resourceCode): bool
    {
        $limit = $this->limit($providerId, $resourceCode);
        
        if ($limit === -1) {
            return false;
        }

        $currentUsage = $this->usage($providerId, $resourceCode);
        
        return $currentUsage > $limit;
    }

    /**
     * Get comprehensive capability summary for a provider.
     * 
     * @param string $providerId
     * @return array
     */
    public function getCapabilitiesSummary(string $providerId): array
    {
        $subscription = $this->getSubscriptionByProvider($providerId);
        
        if (!$subscription) {
            return [
                'has_subscription' => false,
                'plan' => null,
                'features' => [],
                'resources' => [],
                'credits' => [],
            ];
        }

        $effectivePlanId = $this->effectivePlanId($subscription);
        $plan = ($effectivePlanId !== $subscription->plan_id)
            ? \App\Models\Plan::find($effectivePlanId) ?? $subscription->plan
            : $subscription->plan;

        // Whether the subscription currently authorizes its paid entitlements.
        // An expired trial, cancelled or expired subscription resolves to false
        // so the plan's features are reported as unavailable.
        $eligible = $this->subscriptionGrantsEntitlements($subscription);

        // Get all feature entitlements
        $features = [];
        if ($eligible) {
            $featureEntitlements = PlanEntitlement::where('plan_id', $effectivePlanId)
                ->whereHas('resource', fn($q) => $q->where('type', 'feature'))
                ->where('is_active', true)
                ->get();

            foreach ($featureEntitlements as $entitlement) {
                $features[$entitlement->resource_code] = $entitlement->limit > 0;
            }
        }

        // Get quota resources (staff, branches, storage)
        $quotaResources = ['STAFF_SEAT', 'BRANCH', 'STORAGE_GB'];
        $resources = [];
        foreach ($quotaResources as $resourceCode) {
            $resources[$resourceCode] = [
                'used' => $this->usage($providerId, $resourceCode),
                'base_limit' => $this->getBaseLimit($effectivePlanId, $resourceCode),
                'addon_limit' => $this->getAddonLimit($providerId, $resourceCode),
                'effective_limit' => $this->limit($providerId, $resourceCode),
                'available' => $this->remaining($providerId, $resourceCode),
                'is_over_limit' => $this->isOverLimit($providerId, $resourceCode),
            ];
        }

        // Get credit resources (SMS, AI)
        $creditResources = ['SMS', 'AI_REQUEST'];
        $credits = [];
        foreach ($creditResources as $creditCode) {
            $credits[$creditCode] = [
                'included' => $this->getBaseLimit($effectivePlanId, $creditCode),
                'purchased' => $this->getAddonLimit($providerId, $creditCode),
                'consumed' => $this->getCreditUsage($providerId, $creditCode),
                'available' => $this->credits($providerId, $creditCode),
            ];
        }

        return [
            'has_subscription' => true,
            'plan' => [
                'id' => $plan->id,
                'slug' => $plan->slug,
                'name' => $plan->name,
            ],
            'subscription' => [
                'status' => $subscription->status,
                'entitlement_eligible' => $eligible,
                'is_trialing' => $subscription->isTrialing(),
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'renews_at' => $subscription->renews_at?->toIso8601String(),
            ],
            'features' => $features,
            'resources' => $resources,
            'credits' => $credits,
        ];
    }

    /**
     * Clear capability cache for a provider (call after plan changes, add-on purchases, etc.)
     */
    public function clearCache(string $providerId): void
    {
        // Cache keys are per resource. Pattern deletion is not available on
        // every cache store (array, database, file), so forget the known keys
        // explicitly. Resource codes come from plan entitlements plus the
        // quota/credit resources handled by this service.
        $resourceCodes = PlanEntitlement::query()
            ->distinct()
            ->pluck('resource_code')
            ->merge(['STAFF_SEAT', 'BRANCH', 'STORAGE_GB', 'SMS', 'AI_REQUEST', 'EMAIL', 'WHATSAPP'])
            ->unique();

        $planIds = \App\Models\Plan::query()->pluck('id');

        foreach ($resourceCodes as $resourceCode) {
            Cache::forget("capability:allows:{$providerId}:{$resourceCode}");
            Cache::forget("capability:limit:{$providerId}:{$resourceCode}");
            Cache::forget("capability:credits:{$providerId}:{$resourceCode}");

            foreach ($planIds as $planId) {
                Cache::forget("capability:allows:{$providerId}:{$planId}:{$resourceCode}");
                Cache::forget("capability:limit:{$providerId}:{$planId}:{$resourceCode}");
                Cache::forget("capability:credits:{$providerId}:{$planId}:{$resourceCode}");
            }
        }
    }

    /**
     * Resolve the currently effective plan ID, respecting an early-paid
     * scheduled downgrade that keeps higher-tier entitlements active until
     * the existing purchased period ends.
     */
    public function effectivePlanId(Subscription $subscription): string
    {
        $pending = $subscription->metadata['paid_pending_downgrade'] ?? null;
        if (is_array($pending) && !empty($pending['plan_id']) && !empty($pending['effective_at'])) {
            if (\Carbon\Carbon::parse((string) $pending['effective_at'])->isPast()) {
                return (string) $pending['plan_id'];
            }
        }

        return (string) $subscription->plan_id;
    }

    /**
     * Clear capability cache for every Provider belonging to an Organization.
     */
    public function clearOrganizationCache(string $organizationId): void
    {
        $providerIds = Provider::where('organization_id', $organizationId)->pluck('id');
        foreach ($providerIds as $providerId) {
            $this->clearCache((string) $providerId);
        }
    }

    // ─────────────────────────────────────────────
    // Private helper methods
    // ─────────────────────────────────────────────

    public function getSubscriptionByOrganization(string $organizationId): ?Subscription
    {
        // Canonical resolution: the live subscription if present, otherwise the
        // most recent historical row. Keeps entitlement resolution deterministic
        // when an Organization retains historical (cancelled/expired) rows.
        return Subscription::where('organization_id', $organizationId)
            ->canonical()
            ->first();
    }

    private function getSubscriptionByProvider(string $providerId): ?Subscription
    {
        $provider = Provider::find($providerId);

        if (!$provider || !$provider->organization_id) {
            return null;
        }

        return $this->getSubscriptionByOrganization($provider->organization_id);
    }

    /**
     * Whether a subscription currently authorizes its plan's paid entitlements.
     *
     * Entitlements are only honoured while the subscription is genuinely
     * entitled, so a row that exists but is no longer valid cannot keep
     * granting paid capabilities:
     *  - active   → entitled;
     *  - trialing → entitled only while the trial window is still open
     *               (trial_ends_at in the future);
     *  - past_due → entitled only inside the period already paid for
     *               (ends_at in the future), never open-ended;
     *  - cancelled→ entitled only during that same paid-through period;
     *  - expired / unknown / none → not entitled.
     *
     * Billing, account recovery and subscription management stay reachable
     * regardless, because those endpoints do not depend on capability queries.
     */
    private function subscriptionGrantsEntitlements(?Subscription $subscription): bool
    {
        if (!$subscription) {
            return false;
        }

        // A cancelled subscription keeps access only until the end of the
        // period it has already paid for.
        if ($subscription->cancelled()) {
            return $subscription->onGracePeriod();
        }

        return match ($subscription->status) {
            'active' => $subscription->ends_at === null || $subscription->ends_at->isFuture(),
            'trialing' => (bool) $subscription->trial_ends_at?->isFuture(),
            'past_due' => (bool) $subscription->ends_at?->isFuture(),
            default => false,
        };
    }

    /**
     * Provider ids beneath the same Organization as the given Provider.
     *
     * Seats and branches are owned Organization-wide, so their usage and
     * purchased capacity are measured across every Provider in the
     * Organization. A Provider without an Organization falls back to itself.
     */
    private function organizationProviderIds(string $providerId): array
    {
        $provider = Provider::find($providerId);

        if (!$provider?->organization_id) {
            return [$providerId];
        }

        return Provider::where('organization_id', $provider->organization_id)
            ->pluck('id')
            ->all();
    }

    private function getStaffCount(string $providerId): int
    {
        return SpecialistAssignment::whereIn('provider_id', $this->organizationProviderIds($providerId))
            ->eligible()
            ->count();
    }

    private function getBranchCount(string $providerId): int
    {
        return Location::whereIn('provider_id', $this->organizationProviderIds($providerId))->count();
    }

    private function getStorageUsage(string $providerId): int
    {
        // TODO: Implement actual storage measurement
        return 0;
    }

    private function getCreditUsage(string $providerId, string $creditCode): int
    {
        $subscription = $this->getSubscriptionByProvider($providerId);
        if (!$subscription) {
            return 0;
        }

        $usage = Usage::where('subscription_id', $subscription->id)
            ->where('metric', strtolower($creditCode))
            ->current()
            ->first();

        return $usage ? $usage->current_value : 0;
    }

    private function getBaseLimit(string $planId, string $resourceCode): int
    {
        $entitlement = PlanEntitlement::where('plan_id', $planId)
            ->where('resource_code', $resourceCode)
            ->where('is_active', true)
            ->first();

        return $entitlement ? $entitlement->limit : 0;
    }

    private function getAddonLimit(string $providerId, string $resourceCode): int
    {
        return $this->purchasedCapacity($providerId, $resourceCode);
    }

    /**
     * Purchased add-on capacity for a resource. Organization-wide resources
     * (seats, branches) aggregate capacity across the Organization's Providers;
     * all others stay scoped to the given Provider.
     */
    private function purchasedCapacity(string $providerId, string $resourceCode): int
    {
        $providerIds = in_array($resourceCode, self::ORG_WIDE_RESOURCES, true)
            ? $this->organizationProviderIds($providerId)
            : [$providerId];

        return ProviderCapacity::active()
            ->whereIn('provider_id', $providerIds)
            ->forResource($resourceCode)
            ->sum('additional_capacity');
    }
}
