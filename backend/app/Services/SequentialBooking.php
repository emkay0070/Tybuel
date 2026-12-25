<?php

namespace App\Services;

use App\Domain\Availability\DTOs\ProviderLocationContext;
use App\Domain\Availability\Engines\AvailabilityEngine as SpecialistAvailability;
use App\Domain\Catalog\Engines\BookabilityEngine;
use App\Models\{Booking, BookingActivity, Location, ResourceAllocation, SpecialistAssignment};
use App\Services\Finance\{ServiceLines, FinanceAnalyticsService};
use Carbon\{Carbon, CarbonImmutable};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One professional, consecutive occurrences. Times use the booking's local wall clock. */
final class SequentialBooking
{
    public function __construct(
        private BookingConflictService $conflicts,
        private ResourceAllocator $resources,
        private AvailabilityEngine $availability,
        private SpecialistAvailability $windows,
        private ServiceLines $lines,
    ) {}

    private function check(bool $valid, string $message): void
    {
        if (!$valid) throw ValidationException::withMessages(['service_id' => $message]);
    }

    public function reserve(array $data, ?Booking $moving = null): array
    {
        if (!DB::transactionLevel()) throw new \LogicException('Reservation requires a transaction.');
        $provider = $data['provider_id'];
        $location = $data['location_id'] ?? null;
        $person = $data['specialist_id'] ?? null;
        $date = Carbon::parse($data['date'])->toDateString();
        $ids = array_values((array)$data['service_id']);
        $branch = $location ? Location::where('provider_id',$provider)->findOrFail($location) : null;
        $assignment = null;
        if ($person) {
            $this->conflicts->acquireSpecialistLock($person, $provider);
            $assignment = SpecialistAssignment::eligible()->where('provider_id',$provider)
                ->where('specialist_id',$person)
                ->where(fn ($q) => $q->where('location_id',$location)->orWhereNull('location_id'))
                ->orderByRaw('location_id is null')->sharedLock()->first();
            $this->check((bool)$assignment, 'No eligible assignment at this location.');
        } else {
            $this->conflicts->acquireProviderLock($provider);
        }
        $catalogue = $this->lines->catalogue($provider,$location)->whereIn('services.id',$ids)->get()->keyBy('id');
        $schedule = $this->availability->getSchedule(new ProviderLocationContext($provider,$location),$date,$person);
        $this->check($schedule && !$schedule->isClosed && $schedule->openTime && $schedule->closeTime, 'No working hours for this date.');
        $cursor = Carbon::parse($date.' '.$data['time']);
        $plan = [];
        $locks = [];
        $conflictStart = null;
        $occupiedResources = [];
        foreach ($ids as $id) {
            $service = $catalogue->get($id);
            $this->check((bool)$service, 'Service unavailable at this location.');
            $engine = $branch ? new BookabilityEngine($branch,$service) : null;
            $before = $engine?->bufferBefore() ?? $service->buffer_before ?? 0;
            $after = $engine?->bufferAfter() ?? $service->buffer_after ?? 0;
            $minutes = $engine?->effectiveDuration() ?? $service->duration;
            $this->check($minutes > 0, 'Invalid service duration.');
            $start = $plan ? $cursor->copy()->addMinutes($before) : $cursor;
            $end = $start->copy()->addMinutes($minutes);
            $left = $start->copy()->subMinutes($before);
            $cursor = $end->copy()->addMinutes($after);
            $this->check($left >= Carbon::parse("$date $schedule->openTime") && $cursor <= Carbon::parse("$date $schedule->closeTime")
                && !($schedule->breakStart && $schedule->breakEnd && $left < Carbon::parse("$date $schedule->breakEnd")
                    && $cursor > Carbon::parse("$date $schedule->breakStart")), 'Service outside working hours or during a break.');
            if ($engine && empty($data['internal_booking'])) {
                $this->check($engine->acceptsOnlineBooking(), 'Online booking unavailable for this service.');
                $this->check(Carbon::parse($start->toDateTimeString(),$branch->timezone)->gte(now()->addHours($engine->minBookingNoticeHours())), 'Insufficient booking notice.');
            }
            if ($assignment) {
                $this->check($this->windows->isSlotAvailable($assignment->id,$date,$left->toTimeString(),
                    $minutes+$before+$after,null,$moving?->id), 'Professional unavailable for the complete appointment.');
            }
            $policy = app(BookingConfigurationService::class)->getPolicy($id,$provider,$location,'booking_policy');
            if (empty($policy['allow_double_booking'])) {
                $conflictStart ??= $left;
            }
            $args = [$id,$location,CarbonImmutable::parse($date),$left->toTimeString(),$cursor->toTimeString()];
            $resources = $this->resources->allocateResources(...$args)->pluck('resource_id')->all();
            foreach ($resources as $resourceId) {
                if (isset($occupiedResources[$resourceId])) {
                    $turnaround = (int) \App\Models\Resource::findOrFail($resourceId)->turnaround_time;
                    $this->check($occupiedResources[$resourceId]->copy()->addMinutes($turnaround) <= $left, 'Insufficient resource turnaround time.');
                }
                $occupiedResources[$resourceId] = $cursor;
            }
            $locks = array_merge($locks,$resources);
            $plan[] = compact('id','start','end','before','after','args','resources','service');
        }
        // A restrictive booking policy anywhere in the sequence protects the entire span.
        if ($conflictStart) {
            $first = $plan[0]['start']->copy()->subMinutes($plan[0]['before']);
            $busy = $person ? $this->conflicts->hasIntervalConflict($person,$location,$first,$cursor,$moving?->id)
                : $this->conflicts->hasProviderLevelConflict($provider,$location,$first,$cursor,$moving?->id);
            $this->check(!$busy, 'Appointment interval already occupied.');
        }
        if ($locks) {
            $this->conflicts->acquireResourceLocks(array_unique($locks));
            foreach ($plan as $row) {
                $this->check($row['resources'] === $this->resources->allocateResources(...$row['args'])->pluck('resource_id')->all(),
                    'Resource availability changed. Please retry.');
            }
        }
        return $plan;
    }

    public function quote(string $provider, ?string $location, array $ids): array
    {
        return $this->price($this->timing($provider,$location,$ids,true),$provider,$location);
    }

    public function timing(string $provider, ?string $location, array $ids, bool $online): array
    {
        $catalogue = $this->lines->catalogue($provider,$location)->whereIn('services.id',$ids)->get()->keyBy('id');
        $branch = $location ? Location::where('provider_id',$provider)->findOrFail($location) : null;
        $plan = [];
        foreach ($ids as $id) {
            $service = $catalogue->get($id);
            $this->check((bool)$service, 'Service unavailable at this location.');
            $engine = $branch ? new BookabilityEngine($branch,$service) : null;
            $this->check(!$online || !$engine || $engine->acceptsOnlineBooking(), 'Online booking unavailable.');
            $plan[] = ['service'=>$service,'duration'=>$engine?->effectiveDuration() ?? $service->duration,
                'before'=>$engine?->bufferBefore() ?? $service->buffer_before ?? 0,
                'after'=>$engine?->bufferAfter() ?? $service->buffer_after ?? 0];
        }
        return $plan;
    }

    public function price(array $plan, string $provider, ?string $location): array
    {
        $rules = app(PaymentRulesEngine::class);
        $total = $due = 0;
        $details = [];
        foreach ($plan as $row) {
            $service = $row['service'];
            $unit = FinanceAnalyticsService::cents($service->pivot_price_override ?? $service->price);
            $quote = $rules->generatePaymentInstructions($service->id,$provider,$location,$unit/100);
            $now = (int) round($rules->calculateTotal($service->id,$provider,$location,$unit/100)['payment_at_booking'] * 100);
            $this->check($now >= 0 && $now <= $unit, 'Invalid advance for service.');
            $bill ??= clone $quote;
            $this->check($bill->currency === $quote->currency, 'Mixed currencies cannot be combined.');
            $total += $unit;
            $due += $now;
            $details[] = [
                'service_id'=>$service->id,'name'=>$service->name,'quantity'=>1,'unit'=>$unit,
                'amount'=>$unit,'discount'=>0,'adjustment'=>0,'currency'=>$quote->currency,
                'provider_id'=>$provider,'location_id'=>$location,'performer'=>null,
                'duration'=>$service->pivot_duration_override ?? $service->duration,'advance'=>$now,'strategy'=>$quote->strategy,'cancellation_policy'=>$quote->cancellationPolicy,
                'buffer_before'=>$row['before'],'buffer_after'=>$row['after'],
            ];
        }
        // Existing booking obligations and instruction DTO store whole units.
        $this->check($total % 100 === 0 && $due % 100 === 0, 'This combined price or deposit cannot be represented in whole currency units.');
        $bill->totalAmount = $total/100;
        $bill->amountDueNow = $due/100;
        $bill->amountRemaining = ($total-$due)/100;
        $bill->paymentRequiredAtBooking = $due > 0;
        $bill->strategy = $due ? ($due === $total ? 'full_payment' : 'deposit')
            : (in_array('pay_at_salon',array_column($details,'strategy'),true) ? 'pay_at_salon' : 'no_payment');
        $bill->customerAction = $due ? 'pay_now' : ($bill->strategy === 'pay_at_salon' ? 'pay_at_salon' : 'none');
        $bill->message = $due ? "{$bill->currency} {$bill->amountDueNow} due now. Remaining balance {$bill->currency} {$bill->amountRemaining}." : 'No advance required.';
        $policies = array_column($details,'cancellation_policy');
        $bill->cancellationPolicy['free_cancellation_hours'] = max(array_column($policies,'free_cancellation_hours'));
        $paidPolicies = array_column(array_filter($details,fn($line)=>$line['advance']>0),'cancellation_policy');
        $bill->cancellationPolicy['deposit_refundable'] = $paidPolicies && !in_array(false,array_column($paidPolicies,'deposit_refundable'),true);
        $deadlines = array_filter(array_column($paidPolicies,'refund_deadline_hours'),'is_numeric');
        $bill->cancellationPolicy['refund_deadline_hours'] = $deadlines ? max($deadlines) : null;
        return [$bill,$details];
    }

    public function persist(Booking $booking, array $plan, $existing = null): void
    {
        foreach ($plan as $i => $row) {
            $line = $existing[$i] ?? new \App\Models\BookingService();
            $line->fill(['booking_id'=>$booking->id,'service_id'=>$row['id'],'start_time'=>$row['start'],'end_time'=>$row['end']])->saveOrFail();
            foreach ($row['resources'] as $resource) {
                ResourceAllocation::create(['booking_id'=>$booking->id,'booking_service_id'=>$line->id,
                    'resource_id'=>$resource,'start_time'=>$row['start']->copy()->subMinutes($row['before']),
                    'end_time'=>$row['end']->copy()->addMinutes($row['after'])]);
            }
        }
    }

    public function move(Booking $booking, array $changes, bool $customer = false): void
    {
        $locked = Booking::where('provider_id',$booking->provider_id)->lockForUpdate()->findOrFail($booking->id);
        $rows = $locked->bookingServices()->orderBy('start_time')->lockForUpdate()->get();
        $this->check($rows->every(fn ($r) => $r->session_status === 'scheduled')
            && in_array($locked->status,['pending','confirmed','reserved','pending_payment','arrived','waiting'],true),
            'Only scheduled services can be moved.');
        $this->check(($changes['location_id'] ?? $locked->location_id) === $locked->location_id, 'Cannot transfer a priced appointment to another location.');
        foreach ($rows as $row) {
            $this->availability->clearAvailabilityCacheForSession($locked->location_id,$locked->date->toDateString(),$row->service_id,$locked->specialist_id,$locked->provider_id);
        }
        $this->check(!array_key_exists('specialist_id',$changes) || $changes['specialist_id'] !== null || !$locked->specialist_id,
            'A scheduled professional cannot be silently removed.');
        $locked->resourceAllocations()->delete();
        $plan = $this->reserve([
            'provider_id'=>$locked->provider_id,'location_id'=>$locked->location_id,
            'service_id'=>$rows->pluck('service_id')->all(),'internal_booking'=>!$customer,
            'specialist_id'=>$changes['specialist_id'] ?? $locked->specialist_id,
            'date'=>$changes['date'] ?? $locked->date,'time'=>$changes['time'] ?? $locked->time,
        ],$locked);
        $this->persist($locked,$plan,$rows);
        $before = [
            'date' => $locked->date?->toDateString(),
            'time' => $locked->time,
            'specialist_id' => $locked->specialist_id,
            'location_id' => $locked->location_id,
        ];
        $locked->update(array_intersect_key($changes,array_flip(['date','time','specialist_id'])));
        // Multi-service reschedules / reassignments are captured here so every
        // caller (staff edit, customer reschedule, floor move) lands the same
        // original -> revised record in the canonical activity store.
        BookingActivity::recordLifecycleChange(
            $locked,
            $before,
            $customer ? 'customer' : 'staff',
            $customer ? $locked->customer_id : null,
        );
        $booking->refresh();
        foreach ($rows as $row) {
            $this->availability->clearAvailabilityCacheForSession($booking->location_id,$booking->date->toDateString(),$row->service_id,$booking->specialist_id,$booking->provider_id);
        }
    }
}
