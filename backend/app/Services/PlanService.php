<?php

namespace App\Services;

use App\Models\Plan;
use Illuminate\Support\Collection;

class PlanService
{
    /**
     * Provider types that own the specialist (independent professional) plan
     * catalogue. The business catalogues must never surface these plans.
     *
     * `specialist` is the legacy key the specialist plans were originally
     * seeded under; `independent_specialist` is the canonical registry key.
     */
    private const SPECIALIST_PROVIDER_TYPES = ['specialist', 'independent_specialist'];

    /**
     * Provider type that owns the seeded business package catalogue.
     *
     * The platform maintains ONE business catalogue (Starter, Professional,
     * Premium, Enterprise) and seeds it under this canonical key. Business
     * categories such as Spa, Wellness Center, Mobile Beauty and Beauty
     * School resolve to their own provider types, but they sell the same
     * commercial packages — so when a business provider type has no rows of
     * its own, its listing falls back to this catalogue instead of showing
     * an empty (and therefore unwinnable) plan selection.
     */
    private const BUSINESS_CATALOGUE_PROVIDER_TYPE = 'salon';

    /**
     * Plans that are no longer offered to new business onboarding or
     * subscription selection. Trialing is represented by subscription status
     * and trial dates, so the dedicated pseudo-plans are redundant. Historical
     * subscription rows that reference these plans are preserved; only their
     * availability in plan listings is retired.
     *
     * `specialist-free` is the retired permanent Free Specialist package: the
     * approved catalogue offers only specialist-starter and specialist-pro.
     */
    private const RETIRED_SLUGS = ['free', 'free-trial', 'spa-free-trial', 'specialist-free'];

    public function getAllActivePlans(): Collection
    {
        return Plan::active()->whereNotIn('slug', self::RETIRED_SLUGS)->ordered()->get();
    }

    public function getActivePlansByProvider(string $providerType): Collection
    {
        $query = Plan::active()->forProvider($providerType)->ordered()
            ->whereNotIn('slug', self::RETIRED_SLUGS);

        // Always keep the independent-specialist catalogue out of business
        // plan listings. Guarding by both provider_type and the `specialist-`
        // slug prefix keeps these plans out even if a row's provider_type
        // drifts or was seeded under the legacy `specialist` key.
        $isSpecialistType = in_array($providerType, self::SPECIALIST_PROVIDER_TYPES, true);

        if (!$isSpecialistType) {
            $query->whereNotIn('provider_type', self::SPECIALIST_PROVIDER_TYPES)
                ->where('slug', 'not like', 'specialist-%');
        }

        $plans = $query->get();

        // Business categories that resolve to a provider type without its own
        // seeded rows (spa, mobile_team, beauty_school, …) share the single
        // business catalogue. Fall back to it so onboarding, plan selection
        // and checkout all see the same authoritative packages instead of an
        // empty listing. Specialist catalogues never fall back: exposing
        // business packages to specialists would change what they are sold.
        if ($plans->isEmpty() && !$isSpecialistType && $providerType !== self::BUSINESS_CATALOGUE_PROVIDER_TYPE) {
            $plans = Plan::active()->forProvider(self::BUSINESS_CATALOGUE_PROVIDER_TYPE)->ordered()
                ->whereNotIn('slug', self::RETIRED_SLUGS)
                ->whereNotIn('provider_type', self::SPECIALIST_PROVIDER_TYPES)
                ->where('slug', 'not like', 'specialist-%')
                ->get();
        }

        return $plans;
    }

    public function getPlanBySlug(string $slug): ?Plan
    {
        return Plan::where('slug', $slug)->first();
    }

    public function getPlanById(string $id): ?Plan
    {
        return Plan::find($id);
    }

    public function createPlan(array $data): Plan
    {
        return Plan::create($data);
    }

    public function updatePlan(string $id, array $data): Plan
    {
        $plan = Plan::findOrFail($id);
        $plan->update($data);
        return $plan->fresh();
    }

    public function deletePlan(string $id): bool
    {
        $plan = Plan::findOrFail($id);
        return $plan->delete();
    }

    public function comparePlans(string $currentPlanId, string $newPlanId): array
    {
        $currentPlan = Plan::findOrFail($currentPlanId);
        $newPlan = Plan::findOrFail($newPlanId);

        // Get entitlement changes using PlanEntitlement system instead of direct plan fields
        $staffChange = $this->getEntitlementChange($currentPlanId, $newPlanId, 'STAFF_SEAT');
        $branchesChange = $this->getEntitlementChange($currentPlanId, $newPlanId, 'BRANCH');
        $storageChange = $this->getEntitlementChange($currentPlanId, $newPlanId, 'STORAGE_GB');

        return [
            'current' => $currentPlan,
            'new' => $newPlan,
            'is_upgrade' => $newPlan->monthly_price > $currentPlan->monthly_price,
            'is_downgrade' => $newPlan->monthly_price < $currentPlan->monthly_price,
            'price_difference' => $newPlan->monthly_price - $currentPlan->monthly_price,
            'staff_change' => $staffChange,
            'branches_change' => $branchesChange,
            'storage_change' => $storageChange,
        ];
    }

    /**
     * Get the change in entitlement limit between two plans for a specific resource.
     * Uses PlanEntitlement system instead of direct plan fields.
     */
    private function getEntitlementChange(string $currentPlanId, string $newPlanId, string $resourceCode): int
    {
        $currentEntitlement = \App\Models\PlanEntitlement::where('plan_id', $currentPlanId)
            ->where('resource_code', $resourceCode)
            ->where('is_active', true)
            ->first();

        $newEntitlement = \App\Models\PlanEntitlement::where('plan_id', $newPlanId)
            ->where('resource_code', $resourceCode)
            ->where('is_active', true)
            ->first();

        $currentLimit = $currentEntitlement ? $currentEntitlement->limit : 0;
        $newLimit = $newEntitlement ? $newEntitlement->limit : 0;

        return $newLimit - $currentLimit;
    }

    public function getPlanFeatures(string $planId): array
    {
        $plan = Plan::findOrFail($planId);
        return $plan->features ?? [];
    }
}
