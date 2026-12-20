<?php

namespace App\Services\Finance;

use App\Domain\Catalog\Queries\BranchCatalogQuery;
use App\Models\{Booking, SpecialistAssignment, Staff};

/** Embedded in the existing transaction metadata or booking payment snapshot. Money is in hundredths. */
final class ServiceLines
{
    public function catalogue(string $provider, ?string $location)
    {
        return app(BranchCatalogQuery::class)->queryAvailableServices($provider, $location)
            ->where('services.active', true);
    }

    public function capture(string $provider, ?string $location, string $currency, array $items, bool $sale): array
    {
        $catalogue = $this->catalogue($provider, $location)
            ->whereIn('services.id', array_column($items, 'service_id'))->get()->keyBy('id');
        $lines = [];
        foreach ($items as $item) {
            $service = $catalogue->get($item['service_id']);
            if (!$service && !$sale) return [];
            abort_unless($service, 422, 'Service unavailable at this location.');
            $unit = FinanceAnalyticsService::cents($service->pivot_price_override ?? $service->price);
            $quantity = (int) ($item['quantity'] ?? 1);
            $discount = FinanceAnalyticsService::cents($item['discount'] ?? 0);
            $adjustment = FinanceAnalyticsService::cents($item['adjustment'] ?? 0);
            $amount = $unit * $quantity - $discount + $adjustment;
            abort_if($amount < 0 || $discount > $unit * $quantity, 422, 'Invalid service adjustment.');
            $performer = $this->performer($provider, $location, $item['staff_id'] ?? null, $item['specialist_id'] ?? null);
            abort_if(!$performer && (!empty($item['staff_id']) || !empty($item['specialist_id'])), 422, 'Performer unavailable here.');
            $lines[] = [
                'service_id'=>$service->id, 'name'=>$service->name, 'quantity'=>$quantity,
                'unit'=>$unit, 'discount'=>$discount, 'adjustment'=>$adjustment, 'amount'=>$amount,
                'currency'=>$currency, 'provider_id'=>$provider, 'location_id'=>$location, 'performer'=>$performer,
            ];
        }
        return $lines;
    }

    public function performer(string $provider, ?string $location, ?string $staff, ?string $specialist): ?array
    {
        if ($specialist) {
            $assignment = SpecialistAssignment::eligible()->where('provider_id', $provider)
                ->where('specialist_id', $specialist)->where('location_id', $location)
                ->when($staff, fn ($q) => $q->where('staff_id', $staff))
                ->with('specialist')->first();
            if (!$assignment?->specialist?->active) return null;
            return ['kind'=>'specialist','id'=>$specialist,'name'=>$assignment->specialist->name,
                'assignment_id'=>$assignment->id,'staff_id'=>$assignment->staff_id];
        }
        if (!$staff) return null;
        $person = Staff::where('provider_id', $provider)->where('location_id', $location)
            ->where('active', true)->find($staff);
        return $person ? ['kind'=>'staff','id'=>$staff,'name'=>$person->name] : null;
    }

    public function delivered(Booking $booking): void
    {
        $snapshot = $booking->payment_snapshot;
        if (!$snapshot || array_key_exists('delivered_by', $snapshot)) return;
        $snapshot['delivered_by'] = $this->performer($booking->provider_id, $booking->location_id,
            $booking->staff_id, $booking->specialist_id);
        $booking->update(['payment_snapshot'=>$snapshot]);
    }
}
