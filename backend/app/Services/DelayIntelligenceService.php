<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as ServiceLine;
use App\Models\SpecialistAssignment;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Read model over the authoritative service queue projection. */
class DelayIntelligenceService
{
    /**
     * Real availability choices for the existing reservation. Historical
     * service-line intervals provide duration; a missing interval fails closed.
     */
    public function options(Booking $booking, bool $includeSwitch): array
    {
        $booking->loadMissing(['bookingServices.service', 'service', 'provider']);
        $lines = $booking->bookingServices->sortBy(fn ($line) => $line->start_time?->getTimestamp() ?? PHP_INT_MAX)->values();
        if ($lines->isEmpty() && $booking->service_id && $booking->start_time && $booking->end_time) {
            $lines = collect([(object) [
                'service_id' => $booking->service_id, 'service' => $booking->service,
                'start_time' => $booking->start_time, 'end_time' => $booking->end_time,
                'id' => null,
            ]]);
        }
        if ($lines->isEmpty()) return ['switch_professionals' => [], 'reschedule_slots' => [], 'uncertain' => true];

        $sequence = [];
        $serviceIds = [];
        foreach ($lines as $line) {
            if (!$line->start_time || !$line->end_time || !$line->end_time->gt($line->start_time) || !$line->service) {
                return ['switch_professionals' => [], 'reschedule_slots' => [], 'uncertain' => true];
            }
            $snapshot = collect($booking->payment_snapshot['service_lines'] ?? [])->first(fn ($row) =>
                ($line->id && ($row['booking_service_id'] ?? null) === $line->id)
                || (($row['service_id'] ?? null) === $line->service_id));
            $sequence[] = [
                'service' => $line->service,
                'duration' => max(1, (int) $line->start_time->diffInMinutes($line->end_time)),
                'before' => max(0, (int) ($snapshot['buffer_before'] ?? $line->service->buffer_before ?? 0)),
                'after' => max(0, (int) ($snapshot['buffer_after'] ?? $line->service->buffer_after ?? 0)),
            ];
            $serviceIds[] = $line->service_id;
        }

        $first = $sequence[0];
        $date = $booking->date->toDateString();
        $reservedTime = Carbon::parse($booking->time)->format('H:i');
        $engine = app(AvailabilityEngine::class);
        $conflicts = app(BookingConflictService::class);
        $professionals = [];
        $sameTime = [];
        $locations = SpecialistAssignment::query()->eligible()->where('provider_id', $booking->provider_id)
            ->where('location_id', $booking->location_id)->whereHas('specialist', fn ($q) => $q->where('active', true))
            ->with('specialist')->get()->unique('specialist_id');

        foreach ($locations as $assignment) {
            $qualified = \DB::table('specialist_service')->where('specialist_id', $assignment->specialist_id)
                ->whereIn('service_id', array_values(array_unique($serviceIds)))->distinct()->count('service_id');
            if ($qualified !== count(array_unique($serviceIds))) continue;
            $slots = $engine->getAvailableSlots($booking->provider_id, $booking->location_id, $date,
                $first['service']->id, $assignment->specialist_id, 15, $sequence, $booking->id)->slots;
            $slot = $slots->first(fn ($candidate) => ($candidate['start'] ?? null) === $reservedTime && ($candidate['available'] ?? false));
            if (!$slot) continue;
            $occupiedStart = Carbon::parse($date . ' ' . $reservedTime)->subMinutes($first['before']);
            $occupiedEnd = $occupiedStart->copy()->addMinutes(array_sum(array_map(fn ($row) => $row['duration'] + $row['before'] + $row['after'], $sequence)));
            if ($conflicts->hasGlobalSpecialistConflict($booking->provider_id, $assignment->specialist_id, $occupiedStart, $occupiedEnd, $booking->id)) continue;
            $option = ['specialist_id' => $assignment->specialist_id, 'professional' => $assignment->specialist?->name, 'date' => $date, 'time' => $reservedTime];
            if ($assignment->specialist_id !== $booking->specialist_id) $professionals[] = $option;
            else $sameTime[] = $option;
        }

        // Only the assigned professional is offered for customer rescheduling;
        // switching requires an operator to confirm the customer’s preference.
        $rescheduleSlots = [];
        if ($booking->specialist_id) {
            for ($offset = 0; $offset <= 7 && count($rescheduleSlots) < 8; $offset++) {
                $slotDate = now()->addDays($offset)->toDateString();
                $slots = $engine->getAvailableSlots($booking->provider_id, $booking->location_id, $slotDate,
                    $first['service']->id, $booking->specialist_id, 15, $sequence, $booking->id)->slots;
                foreach ($slots->where('available', true) as $slot) {
                    $occupiedStart = Carbon::parse($slotDate . ' ' . $slot['start'])->subMinutes($first['before']);
                    $occupiedEnd = $occupiedStart->copy()->addMinutes(array_sum(array_map(fn ($row) => $row['duration'] + $row['before'] + $row['after'], $sequence)));
                    if (app(BookingConflictService::class)->hasGlobalSpecialistConflict(
                        $booking->provider_id, $booking->specialist_id, $occupiedStart, $occupiedEnd, $booking->id
                    )) continue;
                    $rescheduleSlots[] = ['date' => $slotDate, 'time' => $slot['start']];
                    if (count($rescheduleSlots) >= 8) break;
                }
            }
        }

        return ['switch_professionals' => $includeSwitch ? $professionals : [], 'reschedule_slots' => $rescheduleSlots, 'uncertain' => false];
    }

    public function forBookings(Collection $bookings, bool $recordTransitions = false): array
    {
        $bookings = $bookings->keyBy('id');
        if ($bookings->isEmpty()) return [];

        $lines = ServiceLine::with(['booking.provider', 'service', 'booking.specialist'])
            ->whereIn('booking_id', $bookings->keys())->get();
        $projector = app(ServiceQueueProjectionService::class);
        $projection = [];
        foreach ($lines as $line) {
            // forLine rebuilds the complete RLS-visible Specialist/day queue,
            // including same-organization workplaces, while this feed only
            // returns the caller's already-authorized booking set.
            $projection[$line->id] = $projector->forLine($line);
        }
        $minimum = max(1, (int) config('flow.material_delay_minutes', 15));
        $items = [];
        $delayedBookingIds = [];

        foreach ($lines as $line) {
            $row = $projection[$line->id] ?? null;
            if (!$row || !$row['original_start'] || !$row['projected_start']) continue;
            $delayMinutes = (int) ceil($row['expected_delay_seconds'] / 60);
            if ($delayMinutes < $minimum) continue;
            $booking = $bookings->get($line->booking_id);
            if (!$booking) continue;

            $item = [
                'booking_id' => $booking->id,
                'service_line_id' => $line->id,
                'provider_id' => $booking->provider_id,
                'location_id' => $booking->location_id,
                'service' => $line->service?->name ?? $booking->service?->name,
                'professional' => $booking->specialist?->name,
                'original_start' => $row['original_start']->toIso8601String(),
                'projected_start' => $row['projected_start']->toIso8601String(),
                'projected_finish' => $row['projected_finish']->year < 9000 ? $row['projected_finish']->toIso8601String() : null,
                'expected_delay_minutes' => $delayMinutes,
                'uncertain' => (bool) $row['uncertain'],
                'arrival_state' => $row['arrival_state'],
                'sequence' => $row['sequence'],
                'resolution_state' => $this->resolutionState($booking),
                // Actions call the existing canonical booking mutation routes.
                'resolution_options' => ['wait' => true, 'review_verified_options' => true],
            ];
            $items[] = $item;
            $delayedBookingIds[$booking->id] = true;
            if ($recordTransitions) $this->notifyTransition($booking, $item);
        }

        if ($recordTransitions) {
            foreach ($bookings as $booking) {
                if (!isset($delayedBookingIds[$booking->id])) $this->notifyRecovery($booking);
            }
        }

        return $items;
    }

    public function wait(Booking $booking, string $actorType, string $actorId, ?string $reason): BookingActivity
    {
        return \DB::transaction(function () use ($booking, $actorType, $actorId, $reason) {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $last = BookingActivity::where('booking_id', $locked->id)->where('type', 'delay_resolution_decided')
                ->latest('created_at')->first();
            if ($last && ($last->data['decision'] ?? null) === 'wait' && ($last->data['state'] ?? null) === 'open') {
                return $last;
            }

            return BookingActivity::create([
                'booking_id' => $locked->id,
                'type' => 'delay_resolution_decided',
                'title' => 'Customer will wait for the preferred professional',
                'description' => $reason ?: 'The existing reservation and professional preference were retained.',
                'data' => ['decision' => 'wait', 'state' => 'open', 'reason' => $reason],
                'actor_type' => $actorType,
                'actor_id' => $actorId,
            ]);
        });
    }

    private function resolutionState(Booking $booking): string
    {
        $activity = BookingActivity::where('booking_id', $booking->id)->where('type', 'delay_resolution_decided')->latest('created_at')->first();
        return $activity?->data['state'] ?? 'unresolved';
    }

    private function notifyTransition(Booking $booking, array $item): void
    {
        // A dedupe key represents the material delay episode and a coarse
        // projection bucket, so ordinary polling cannot spam recipients.
        $bucket = (int) floor($item['expected_delay_minutes'] / 15) * 15;
        $key = 'delay:' . $booking->id . ':' . $bucket;
        $base = [
            'type' => 'service_delay', 'category' => 'flow_delay', 'priority' => $bucket >= 45 ? 'high' : 'normal',
            'icon' => 'clock', 'title' => 'Service running behind',
            'message' => 'A service is projected to start about ' . $item['expected_delay_minutes'] . ' minutes later than reserved.',
            'data' => ['booking_id' => $booking->id, 'projection' => $item, 'resolution_state' => $item['resolution_state']],
            'action_url' => '/bookings/' . $booking->id,
        ];
        $audiences = [];
        if ($booking->customer_id) $audiences[] = ['customer_id' => $booking->customer_id];
        if ($booking->specialist_id) $audiences[] = ['specialist_id' => $booking->specialist_id];

        $users = \App\Models\ProviderUser::query()->where('provider_id', $booking->provider_id)
            ->whereIn('role', ['owner', 'manager', 'receptionist'])->with('user')->get();
        foreach ($users as $membership) {
            if (!$membership->user_id || !$membership->user) continue;
            if (!$membership->isProviderWide() && $booking->location_id && !$membership->canAccessLocation($booking->location_id)) continue;
            $audiences[] = ['user_id' => $membership->user_id];
        }
        foreach ($audiences as $audience) {
            $audienceKey = array_key_first($audience) . ':' . reset($audience);
            $dedupe = hash('sha256', $key . ':' . $audienceKey);
            \DB::transaction(function () use ($booking, $base, $audience, $dedupe) {
                // Serialize against the booking so concurrent PULSE/workspace
                // polls do not create duplicate events even without the new
                // optional database uniqueness column.
                Booking::query()->whereKey($booking->id)->lockForUpdate()->first();
                $query = \App\Models\Notification::query();
                if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'dedupe_key')) {
                    $query->where('dedupe_key', $dedupe);
                } else {
                    $query->where('type', 'service_delay')->whereJsonContains('data->flow_dedupe_key', $dedupe);
                }
                if ($query->exists()) return;
                $data = $base['data'];
                $data['flow_dedupe_key'] = $dedupe;
                $payload = array_merge($base, ['provider_id' => $booking->provider_id, 'data' => $data], $audience);
                if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'dedupe_key')) $payload['dedupe_key'] = $dedupe;
                if (isset($payload['specialist_id']) && !\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'specialist_id')) {
                    $payload['data']['audience_specialist_id'] = $payload['specialist_id'];
                    unset($payload['specialist_id']);
                }
                \App\Models\Notification::create($payload);
                if (!BookingActivity::where('booking_id', $booking->id)->where('type', 'service_delay_projected')
                    ->whereJsonContains('data->flow_dedupe_key', $dedupe)->exists()) {
                    BookingActivity::create([
                        'booking_id' => $booking->id, 'type' => 'service_delay_projected',
                        'title' => 'Material service delay projected',
                        'description' => 'The derived queue projection crossed the material delay threshold.',
                        'data' => ['state' => 'delayed', 'expected_delay_minutes' => $base['data']['projection']['expected_delay_minutes'], 'flow_dedupe_key' => $dedupe],
                        'actor_type' => 'system', 'actor_id' => null,
                    ]);
                }
            });
        }
    }

    private function notifyRecovery(Booking $booking): void
    {
        $previous = \App\Models\Notification::query()->where('type', 'service_delay')
            ->whereJsonContains('data->booking_id', $booking->id)->latest('created_at')->get();
        foreach ($previous as $notification) {
            $previousKey = $notification->data['flow_dedupe_key'] ?? (string) $notification->id;
            $dedupe = hash('sha256', 'recovered:' . $previousKey);
            \DB::transaction(function () use ($booking, $notification, $dedupe) {
                Booking::query()->whereKey($booking->id)->lockForUpdate()->first();
                $query = \App\Models\Notification::query();
                if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'dedupe_key')) {
                    $query->where('dedupe_key', $dedupe);
                } else {
                    $query->where('type', 'service_delay_recovered')->whereJsonContains('data->flow_dedupe_key', $dedupe);
                }
                if ($query->exists()) return;
                $audience = [];
                foreach (['user_id', 'customer_id', 'staff_id', 'specialist_id'] as $field) {
                    if ($notification->{$field}) $audience[$field] = $notification->{$field};
                }
                if (!$audience && !empty($notification->data['audience_specialist_id'])) {
                    $audience['data'] = ['audience_specialist_id' => $notification->data['audience_specialist_id']];
                }
                if (!$audience) return;
                $data = ['booking_id' => $booking->id, 'resolution_state' => 'recovered', 'flow_dedupe_key' => $dedupe];
                if (isset($audience['data'])) $data = array_merge($data, $audience['data']);
                unset($audience['data']);
                $payload = array_merge($audience, [
                    'provider_id' => $booking->provider_id, 'type' => 'service_delay_recovered', 'category' => 'flow_delay',
                    'priority' => 'normal', 'icon' => 'check-circle', 'title' => 'Service timing recovered',
                    'message' => 'The projected queue has recovered and the appointment is no longer expected to be materially delayed.',
                    'data' => $data, 'action_url' => '/bookings/' . $booking->id,
                ]);
                if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'dedupe_key')) $payload['dedupe_key'] = $dedupe;
                \App\Models\Notification::create($payload);
                if (!BookingActivity::where('booking_id', $booking->id)->where('type', 'service_delay_recovered')
                    ->whereJsonContains('data->flow_dedupe_key', $dedupe)->exists()) {
                    BookingActivity::create([
                        'booking_id' => $booking->id, 'type' => 'service_delay_recovered',
                        'title' => 'Projected service delay recovered',
                        'description' => 'The derived queue projection returned below the material delay threshold.',
                        'data' => ['state' => 'recovered', 'flow_dedupe_key' => $dedupe],
                        'actor_type' => 'system', 'actor_id' => null,
                    ]);
                }
            });
            break;
        }
    }
}
