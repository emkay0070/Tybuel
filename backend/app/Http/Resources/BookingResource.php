<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\TimezoneResolverService;

class BookingResource extends JsonResource
{
    /**
     * Transform the booking resource into an array with canonical timezone-resolved data.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $resolver = app(TimezoneResolverService::class);
        
        // Resolve the business timezone for this booking
        $businessTimezone = $resolver->resolveBusinessTimezoneById(
            $this->provider_id,
            $this->location_id
        );
        
        // Parse the booking date/time in business timezone
        // $this->date is a Carbon object due to the date cast, so format it to YYYY-MM-DD
        $dateStr = $this->date ? $this->date->format('Y-m-d') : null;
        $bookingDateTime = $dateStr && $this->time
            ? \Illuminate\Support\Carbon::parse("{$dateStr} {$this->time}", $businessTimezone)
            : null;
        
        // Calculate end time from service duration if available
        $endTime = null;
        $durationMinutes = 0;
        
        if ($bookingDateTime && $this->service) {
            $durationMinutes = $this->service->duration ?? 0;
            if ($durationMinutes > 0) {
                $endTime = $bookingDateTime->copy()->addMinutes($durationMinutes);
            }
        } elseif ($bookingDateTime && $this->start_time && $this->end_time) {
            // Use stored start/end times if available
            $endTime = \Illuminate\Support\Carbon::parse("{$dateStr} {$this->end_time}", $businessTimezone);
        }
        
        $occurrences = $this->resource->bookingServices->sortBy('start_time')->values();
        $sequence = [];
        if ($occurrences->count() > 1) {
            foreach ($occurrences as $i => $row) {
                $snapshot = $this->payment_snapshot['service_lines'][$i] ?? [];
                $sequence[] = [
                    'id'=>$row->id, 'status'=>$row->session_status,
                    'name'=>($snapshot['service_id'] ?? null) === $row->service_id ? $snapshot['name'] : $row->service?->name,
                    'start'=>$row->start_time?->format('H:i'), 'end'=>$row->end_time?->format('H:i'),
                ];
            }
            if ($bookingDateTime && $occurrences->first()->start_time && $occurrences->last()->end_time) {
                $durationMinutes = (int)$occurrences->first()->start_time->diffInMinutes($occurrences->last()->end_time);
                $endTime = $bookingDateTime->copy()->addMinutes($durationMinutes);
            }
        }

        $workspace = $request->attributes->get('provider_id') === $this->provider_id
            && $request->user() instanceof \App\Models\User;
        $total = $this->payment_snapshot['totalAmount'] ?? null;
        $currency = $this->payment_snapshot['currency'] ?? null;

        // PSI-04: partial delivery must stay distinguishable from full delivery
        // even though the parent booking status becomes `completed` once every
        // line is terminal. Delivered lines keep their revenue attribution;
        // cancelled (undelivered) lines are never recognised as revenue.
        $totalLines = $occurrences->count();
        $completedLines = $occurrences->where('session_status', 'completed')->count();
        $cancelledLines = $occurrences->where('session_status', 'cancelled')->count();
        $deliveryState = 'pending';
        if ($totalLines > 0) {
            $terminalLines = $completedLines + $cancelledLines;
            if ($completedLines === $totalLines) {
                $deliveryState = 'full';
            } elseif ($terminalLines === $totalLines && $completedLines > 0) {
                $deliveryState = 'partial';
            } elseif ($cancelledLines === $totalLines) {
                $deliveryState = 'none';
            }
        }

        return [
            'balance' => $this->when($workspace && $this->relationLoaded('transactions'),
                fn () => app(\App\Services\Finance\BookingObligations::class)->classify($this->resource)),
            'service_sessions' => $this->when((bool)$sequence,$sequence),
            // Every service line with its real session execution state/timestamps.
            // Additive: lets consumers distinguish an actively running session from
            // a between-service appointment without relying on booking status alone.
            'sessions' => $this->when($occurrences->isNotEmpty(), fn () => $occurrences->map(function ($row) {
                $occupancy = app(\App\Services\SessionOccupancyService::class);
                $expected = $occupancy->expectedFinish($row);
                $projection = app(\App\Services\ServiceQueueProjectionService::class)->forLine($row);

                return [
                    'id'            => $row->id,
                    'status'        => $row->session_status,
                    'started_at'    => $row->started_at?->toIso8601String(),
                    'actual_end_at' => $row->actual_end_at?->toIso8601String(),
                    'cancelled_at'  => $row->cancelled_at?->toIso8601String(),
                    // FLOW-01 occupancy contract (additive)
                    'expected_finish_at'  => $expected?->toIso8601String(),
                    'estimate_revised'    => $row->expected_finish_revised_at !== null,
                    'estimate_revised_at' => $row->expected_finish_revised_at?->toIso8601String(),
                    'overtime'            => $occupancy->isOvertime($row),
                    'queue_projection' => $projection ? [
                        'original_start' => $projection['original_start']?->toIso8601String(),
                        'original_finish' => $projection['original_finish']?->toIso8601String(),
                        'projected_start' => $projection['projected_start']->toIso8601String(),
                        'projected_finish' => $projection['projected_finish']->toIso8601String(),
                        'expected_delay_seconds' => $projection['expected_delay_seconds'],
                        'sequence' => $projection['sequence'],
                        'arrival_state' => $projection['arrival_state'],
                        'uncertain' => $projection['uncertain'],
                    ] : null,
                ];
            })->values()->all()),
            // PSI-04: explicit terminal delivery outcome. `partial` means at
            // least one service was delivered and at least one was cancelled;
            // the parent booking may still read `completed`.
            'delivery_state' => $this->when($totalLines > 0, $deliveryState),
            'partial_delivery' => $this->when($totalLines > 0, $deliveryState === 'partial'),
            'delivered_service_count' => $this->when($totalLines > 0, $completedLines),
            'cancelled_service_count' => $this->when($totalLines > 0, $cancelledLines),
            'booked_price' => $this->when($workspace, is_numeric($total) && $total >= 0 ? (float) $total : null),
            'booked_currency' => $this->when($workspace, $currency),
            'id' => $this->id,

            // Flat foreign keys for consumers that filter bookings by
            // location/staff without loading the nested relations.
            'location_id' => $this->location_id,
            'staff_id' => $this->staff_id,

            // Canonical scheduled information (business-local)
            'scheduled' => [
                'date' => $this->date?->format('Y-m-d'),
                'start_time' => $this->time,
                'end_time' => $endTime?->format('H:i'),
                'timezone' => $businessTimezone,
            ],
            
            // Absolute UTC timestamps for cross-timezone operations
            'starts_at' => $bookingDateTime?->toIso8601String(),
            'ends_at' => $endTime?->toIso8601String(),
            
            // Existing fields for backward compatibility
            'date' => $this->date?->format('Y-m-d'),
            'time' => $this->time,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            
            // Operational state (authoritative from backend)
            'status' => $this->status,
            'operational_state' => $this->operational_state,
            
            // Customer information
            'customer' => $this->whenLoaded('customer', fn() => [
                'id' => $this->customer?->id,
                'name' => $this->customer?->name,
                'phone' => $this->customer?->phone,
                'email' => $this->customer?->email,
                'identity' => $this->when($workspace && isset($this->customer->portal_account_exists),
                    fn () => $this->customer->portal_account_exists ? 'registered' : 'guest'),
            ]),
            
            // Provider context
            'provider' => $this->whenLoaded('provider', fn() => [
                'id' => $this->provider?->id,
                'name' => $this->provider?->name,
                'timezone' => $this->provider?->timezone,
            ]),
            
            // Location context
            'location' => $this->whenLoaded('location', fn() => [
                'id' => $this->location?->id,
                'name' => $this->location?->name,
                'timezone' => $this->location?->timezone,
            ]),
            
            // Specialist information
            'specialist' => $this->whenLoaded('specialist', fn() => [
                'id' => $this->specialist?->id,
                'name' => $this->specialist?->name,
            ]),
            
            // Service information
            'service' => $this->whenLoaded('service', fn() => [
                'id' => $this->service?->id,
                'name' => $sequence ? implode(' + ',array_column($sequence,'name')) : $this->service?->name,
                'duration' => $sequence ? $durationMinutes : $this->service?->duration,
            ]),
            
            // Staff information
            'staff' => $this->whenLoaded('staff', fn() => [
                'id' => $this->staff?->id,
                'name' => $this->staff?->display_name,
            ]),
            
            // Resolution information
            'resolution' => $this->whenLoaded('resolution', fn() => [
                'id' => $this->resolution?->id,
                'outcome' => $this->resolution?->outcome,
                'reason_code' => $this->resolution?->reason_code,
            ]),
            
            // Payment information
            'payment_status' => $this->payment_status,
            'amount_due' => $this->amount_due,
            'amount_paid' => $this->amount_paid,
            'amount_remaining' => $this->amount_remaining,
            
            // Notes
            'notes' => $this->notes,
            
            // Timestamps
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Persisted operational timestamps (real events, not derived from updated_at)
            'arrived_at'    => $this->arrived_at
                ? \Illuminate\Support\Carbon::parse($this->arrived_at)->toIso8601String()
                : null,
            'waiting_since' => $this->waiting_since
                ? \Illuminate\Support\Carbon::parse($this->waiting_since)->toIso8601String()
                : null,
            // Genuine cancellation timestamp (never derived from updated_at)
            'cancelled_at' => $this->cancelled_at
                ? \Illuminate\Support\Carbon::parse($this->cancelled_at)->toIso8601String()
                : null,
            
            // Grace period tracking
            'grace_period_started_at' => $this->grace_period_started_at?->toIso8601String(),
            'grace_period_ends_at' => $this->grace_period_ends_at?->toIso8601String(),
        ];
    }
}
