<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Provider;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Service;
use Illuminate\Support\Collection;

/** Shared, tenant and branch scoped professional eligibility for booking flows. */
class EligibleSpecialistService
{
    /** @return Collection<int, Specialist> */
    public function forService(string $providerId, string $locationId, string $serviceId): Collection
    {
        $location = Location::query()->whereKey($locationId)->where('provider_id', $providerId)->firstOrFail();
        $service = Service::withoutGlobalScopes()->whereKey($serviceId)
            ->where('provider_id', $providerId)->where('active', true)->firstOrFail();
        $provider = Provider::query()->whereKey($providerId)->firstOrFail();

        // The branch catalog is authoritative for public online bookability.
        $catalogService = app(\App\Domain\Catalog\Queries\BranchCatalogQuery::class)
            ->queryAvailableServices($providerId, $locationId)
            ->where('services.id', $service->id)
            ->where(fn ($query) => $query->whereNull('location_service.online_booking_enabled')->orWhere('location_service.online_booking_enabled', true))
            ->first();
        if (!$catalogService || !$location->is_active || !$location->accepting_online_bookings || !$provider->active) {
            return collect();
        }

        return Specialist::query()
            ->where('active', true)
            ->whereIn('id', fn ($query) => $query->select('specialist_id')->from('specialist_service')->where('service_id', $serviceId))
            ->whereHas('assignments', function ($query) use ($providerId, $locationId) {
                $query->where('provider_id', $providerId)->eligible()
                    ->where(fn ($scope) => $scope->whereNull('location_id')->orWhere('location_id', $locationId));
            })
            ->orderBy('name')
            ->get();
    }
}
