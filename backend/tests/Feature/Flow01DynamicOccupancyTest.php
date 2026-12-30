<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderSchedule;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Models\SpecialistSubscription;
use App\Models\Subscription;
use App\Services\AvailabilityEngine;
use App\Services\BookingConflictService;
use App\Services\SessionOccupancyService;
use App\Services\SessionService;
use App\Services\ServiceQueueProjectionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * FLOW-01 — Dynamic Service Occupancy.
 *
 * Covers the authoritative occupancy model (original / expected / actual),
 * the bounded rolling overtime window, completion capacity release,
 * estimate-revision persistence + activity history, structured conflict
 * disclosure with scope restriction, and final booking conflict validation.
 */
class Flow01DynamicOccupancyTest extends TestCase
{
    use RefreshDatabase;

    private SessionOccupancyService $occupancy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->occupancy = app(SessionOccupancyService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /*  Fixtures                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Build a booking whose service line is already in progress.
     *
     * @return array<string, mixed>
     */
    private function makeActiveSession(array $line = [], array $booking = []): array
    {
        $provider = Provider::factory()->create(['timezone' => 'UTC']);
        $plan = Plan::create([
            'name' => 'FLOW-01 Provider Plan',
            'slug' => 'flow01-provider-' . Str::uuid(),
            'monthly_price' => 0,
            'is_active' => true,
        ]);
        Subscription::create([
            'organization_id' => $provider->organization_id,
            'provider_id' => $provider->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);
        $location = Location::factory()->create(['provider_id' => $provider->id, 'timezone' => 'UTC']);
        $specialist = Specialist::factory()->create();
        $service = Service::factory()->create([
            'provider_id'   => $provider->id,
            'duration'      => 60,
            'buffer_before' => 0,
            'buffer_after'  => 0,
            'min_booking_notice' => 0,
        ]);

        SpecialistAssignment::factory()->create([
            'specialist_id' => $specialist->id,
            'provider_id'   => $provider->id,
            'location_id'   => $location->id,
            'status'        => 'ACTIVE',
        ]);

        $this->grantAppointmentEntitlements($specialist);

        $day = $booking['date'] ?? Carbon::now()->addDays(3)->format('Y-m-d');

        $start = isset($line['start_time']) ? Carbon::parse($line['start_time']) : Carbon::parse($day . ' 10:00:00');
        $end = isset($line['end_time'])
            ? Carbon::parse($line['end_time'])
            : $start->copy()->addMinutes(60);

        $customer = Customer::factory()->create();

        $row = Booking::create([
            'provider_id'   => $provider->id,
            'location_id'   => $location->id,
            'specialist_id' => $specialist->id,
            'service_id'    => $service->id,
            'customer_id'   => $customer->id,
            'date'          => $day,
            'time'          => $start->format('H:i:s'),
            'status'        => $booking['status'] ?? 'in_progress',
        ]);

        $serviceLine = BookingService::create([
            'booking_id'              => $row->id,
            'service_id'              => $service->id,
            'start_time'              => $start,
            'end_time'                => $end,
            'session_status'          => $line['session_status'] ?? 'in_progress',
            'started_at'              => array_key_exists('started_at', $line) ? $line['started_at'] : $start->copy()->addMinutes(5),
            'actual_end_at'           => $line['actual_end_at'] ?? null,
            'buffer_before'           => 0,
            'buffer_after'            => 0,
            'expected_finish_at'      => $line['expected_finish_at'] ?? null,
            'expected_finish_revised_at' => isset($line['expected_finish_at']) ? now() : null,
        ]);

        return [
            'provider'      => $provider,
            'location'      => $location,
            'specialist'    => $specialist,
            'service'       => $service,
            'booking'       => $row->fresh(),
            'serviceLine'   => $serviceLine->fresh(),
            'date'          => $day,
            'start'         => $start,
            'end'           => $end,
        ];
    }

    private function specialistActor(Specialist $specialist): SpecialistAccount
    {
        return SpecialistAccount::create([
            'specialist_id' => $specialist->id,
            'email'         => 'flow01-' . Str::uuid() . '@example.test',
            'password'      => bcrypt('password'),
            'is_active'     => true,
        ]);
    }

    /**
     * The specialist-portal session routes sit behind
     * specialist.capability:SPECIALIST_APPOINTMENTS, which requires an
     * active paid entitlement (there is no permanent Free package).
     */
    private function grantAppointmentEntitlements(Specialist $specialist): void
    {
        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => Plan::where('slug', 'specialist-starter')->firstOrFail()->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
        ]);

        app(\App\Services\SpecialistCapabilityResolver::class)->clearCache($specialist->id);
    }

    private function revisionRequest(SpecialistAccount $account, BookingService $line, array $payload)
    {
        return $this->actingAs($account, 'specialist')
            ->postJson("/api/v1/specialist-portal/sessions/{$line->id}/expected-finish", $payload);
    }

    /* ------------------------------------------------------------------ */
    /*  A. Original reservation / B. Expected / C. Actual                 */
    /* ------------------------------------------------------------------ */

    public function test_original_reservation_and_actual_occupancy_are_untouched_by_a_revision()
    {
        $f = $this->makeActiveSession([
            'start_time'  => '2030-01-05 10:00:00',
            'end_time'    => '2030-01-05 11:00:00',
            'started_at'  => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        $account = $this->specialistActor($f['specialist']);

        $response = $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:30:00',
            'reason'             => 'Colour processing took longer than booked.',
        ]);

        $response->assertStatus(200);

        $fresh = $f['serviceLine']->fresh();

        // A. ORIGINAL RESERVATION — immutable.
        $this->assertSame('2030-01-05 10:00:00', $fresh->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-05 11:00:00', $fresh->end_time->format('Y-m-d H:i:s'));

        // C. ACTUAL OCCUPANCY — never reset by a revision.
        $this->assertSame('2030-01-05 10:05:00', $fresh->started_at->format('Y-m-d H:i:s'));
        $this->assertNull($fresh->actual_end_at);

        // B. EXPECTED OCCUPANCY — the revised estimate only.
        $this->assertSame('2030-01-05 11:30:00', $fresh->expected_finish_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($fresh->expected_finish_revised_at);

        // Never restarts / never completes / never auto-modifies others.
        $this->assertSame('in_progress', $fresh->session_status);
        $this->assertSame('in_progress', $fresh->booking->status);
    }

    public function test_revision_records_a_human_attributed_activity_and_nothing_else_is_touched()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        $account = $this->specialistActor($f['specialist']);

        $beforePrices = $f['booking']->only(['total_amount', 'price', 'subtotal', 'discount', 'tax']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:45:00',
            'reason'             => 'Extra treatment added by the customer.',
        ])->assertStatus(200);

        $activity = BookingActivity::where('booking_id', $f['booking']->id)
            ->where('type', 'session_expected_finish_revised')
            ->get();

        $this->assertCount(1, $activity, 'Exactly one revision activity must be recorded.');

        $event = $activity->first();
        $this->assertNotNull($event->actor_id, 'Revision must carry a human actor, not a system actor.');
        $this->assertSame('specialist', $event->actor_type);
        $this->assertSame($account->id, $event->actor_id);
        $this->assertSame($f['serviceLine']->id, $event->data['booking_service_id'] ?? null);
        $this->assertSame('Extra treatment added by the customer.', $event->data['reason'] ?? null);

        // Prices / revenue / payment snapshots must not move.
        $this->assertSame($beforePrices, $f['booking']->fresh()->only(array_keys($beforePrices)));
    }

    public function test_no_op_revision_does_not_write_or_record_a_second_activity()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        $account = $this->specialistActor($f['specialist']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:30:00',
        ])->assertStatus(200);

        $revisedAt = $f['serviceLine']->fresh()->expected_finish_revised_at;

        $second = $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:30:00',
        ]);

        $second->assertStatus(200);
        $this->assertFalse($second->json('revised'), 'A no-op revision must be reported as not revised.');

        $this->assertSame(
            1,
            BookingActivity::where('booking_id', $f['booking']->id)
                ->where('type', 'session_expected_finish_revised')
                ->count(),
            'A no-op revision must not record a duplicate activity.'
        );

        $this->assertEquals(
            $revisedAt,
            $f['serviceLine']->fresh()->expected_finish_revised_at,
            'A no-op revision must not rewrite the original revision timestamp.'
        );
    }

    /* ------------------------------------------------------------------ */
    /*  Rejections                                                        */
    /* ------------------------------------------------------------------ */

    public function test_a_session_that_has_not_started_cannot_be_revised()
    {
        $f = $this->makeActiveSession([
            'session_status' => 'scheduled',
            'started_at'     => null,
        ]);

        $account = $this->specialistActor($f['specialist']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => Carbon::now()->addHour()->toDateTimeString(),
        ])->assertStatus(422);

        $this->assertNull($f['serviceLine']->fresh()->expected_finish_at);
    }

    public function test_a_completed_session_cannot_be_revised_or_revived()
    {
        $f = $this->makeActiveSession([
            'session_status' => 'completed',
            'actual_end_at'  => '2030-01-05 10:40:00',
        ], ['date' => '2030-01-05']);

        $account = $this->specialistActor($f['specialist']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 12:00:00',
        ])->assertStatus(422);

        $fresh = $f['serviceLine']->fresh();
        $this->assertSame('completed', $fresh->session_status, 'A completed session must stay completed.');
        $this->assertNull($fresh->expected_finish_at);
        $this->assertNotNull($fresh->actual_end_at);
    }

    public function test_a_non_future_expected_finish_is_rejected()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 10:30:00');

        $account = $this->specialistActor($f['specialist']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 10:15:00',
        ])->assertStatus(422);

        $this->assertNull($f['serviceLine']->fresh()->expected_finish_at);
    }

    public function test_a_specialist_cannot_revise_another_specialists_session()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        $intruderSpecialist = Specialist::factory()->create();
        $this->grantAppointmentEntitlements($intruderSpecialist);

        $intruder = SpecialistAccount::create([
            'specialist_id' => $intruderSpecialist->id,
            'email'         => 'intruder-' . Str::uuid() . '@example.test',
            'password'      => bcrypt('password'),
            'is_active'     => true,
        ]);

        $this->revisionRequest($intruder, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:30:00',
        ])->assertStatus(422);

        $this->assertNull($f['serviceLine']->fresh()->expected_finish_at);
    }

    public function test_absolute_and_relative_revision_are_mutually_exclusive()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        $account = $this->specialistActor($f['specialist']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:30:00',
            'add_minutes'        => 15,
        ])->assertStatus(422);

        $this->assertNull($f['serviceLine']->fresh()->expected_finish_at);
    }

    /* ------------------------------------------------------------------ */
    /*  add_minutes base resolved inside the authoritative transaction     */
    /* ------------------------------------------------------------------ */

    public function test_add_minutes_is_added_to_the_current_expected_finish()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 10:20:00');

        $account = $this->specialistActor($f['specialist']);

        // Base expectation: 10:05 + 60 booked minutes = 11:05 (derived, no revision).
        $this->revisionRequest($account, $f['serviceLine'], [
            'add_minutes' => 15,
            'reason'      => 'Running behind.',
        ])->assertStatus(200);

        $fresh = $f['serviceLine']->fresh();

        $this->assertSame(
            '2030-01-05 11:20:00',
            $fresh->expected_finish_at->format('Y-m-d H:i:s'),
            'add_minutes must extend the derived base (11:05 + 15).'
        );
        $this->assertSame('2030-01-05 10:00:00', $fresh->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-05 11:00:00', $fresh->end_time->format('Y-m-d H:i:s'));
    }

    public function test_add_minutes_uses_the_already_revised_finish_as_its_base()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 10:20:00');

        $account = $this->specialistActor($f['specialist']);

        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:00:00',
        ])->assertStatus(200);

        $this->revisionRequest($account, $f['serviceLine'], [
            'add_minutes' => 20,
        ])->assertStatus(200);

        $this->assertSame(
            '2030-01-05 11:20:00',
            $f['serviceLine']->fresh()->expected_finish_at->format('Y-m-d H:i:s')
        );
    }

    /* ------------------------------------------------------------------ */
    /*  Correction 2 — actual capacity release                            */
    /* ------------------------------------------------------------------ */

    public function test_completion_releases_the_unused_part_of_the_original_reservation()
    {
        // Booked 10:00–12:00 (120 min), finished for real at 10:30.
        $f = $this->makeActiveSession([
            'start_time'   => '2030-01-05 10:00:00',
            'end_time'     => '2030-01-05 12:00:00',
            'started_at'   => '2030-01-05 10:00:00',
            'session_status' => 'completed',
            'actual_end_at'  => '2030-01-05 10:30:00',
        ], ['date' => '2030-01-05']);

        $end = $this->occupancy->occupancyEnd($f['serviceLine']);

        $this->assertNotNull($end);
        $this->assertSame(
            '2030-01-05 10:30:00',
            $end->format('Y-m-d H:i:s'),
            'Completion must release the unused 90 minutes of live occupancy.'
        );

        // The original reservation itself is still preserved as history.
        $this->assertSame('2030-01-05 12:00:00', $f['serviceLine']->end_time->format('Y-m-d H:i:s'));
    }

    public function test_early_termination_releases_capacity_to_the_actual_end()
    {
        $f = $this->makeActiveSession([
            'start_time'     => '2030-01-05 10:00:00',
            'end_time'       => '2030-01-05 11:00:00',
            'started_at'     => '2030-01-05 10:00:00',
            'session_status' => 'completed',
            'actual_end_at'  => '2030-01-05 10:20:00',
        ], ['date' => '2030-01-05']);

        $this->assertSame(
            '2030-01-05 10:20:00',
            $this->occupancy->occupancyEnd($f['serviceLine'])->format('Y-m-d H:i:s')
        );
    }

    public function test_completed_capacity_is_not_advertised_as_occupied_by_the_conflict_service()
    {
        $f = $this->makeActiveSession([
            'start_time'     => '2030-01-05 10:00:00',
            'end_time'       => '2030-01-05 12:00:00',
            'started_at'     => '2030-01-05 10:00:00',
            'session_status' => 'completed',
            'actual_end_at'  => '2030-01-05 10:30:00',
        ], ['date' => '2030-01-05']);

        $interval = app(BookingConflictService::class)
            ->calculateBookingOccupiedInterval($f['booking']->fresh());

        $this->assertSame('2030-01-05 10:00:00', $interval['start']->format('Y-m-d H:i:s'));
        $this->assertSame(
            '2030-01-05 10:30:00',
            $interval['end']->format('Y-m-d H:i:s'),
            'Live occupancy must shrink to the real end after completion.'
        );

        // A later appointment at 11:00 must therefore be free of conflict.
        $conflict = app(BookingConflictService::class)->hasIntervalConflict(
            $f['specialist']->id,
            $f['location']->id,
            Carbon::parse('2030-01-05 11:00:00'),
            Carbon::parse('2030-01-05 12:00:00')
        );

        $this->assertFalse($conflict, 'Released capacity must be bookable again.');
    }

    /* ------------------------------------------------------------------ */
    /*  Correction 3 — bounded rolling overtime window                    */
    /* ------------------------------------------------------------------ */

    public function test_overtime_occupancy_is_bounded_by_the_configured_rolling_window()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        // Derived expected finish = 10:05 + 60 booked minutes = 11:05.
        // Now is past BOTH the original reservation and the estimate → overtime.
        Carbon::setTestNow('2030-01-05 11:10:00');

        $this->assertTrue($this->occupancy->isOvertime($f['serviceLine']));

        $end = $this->occupancy->occupancyEnd($f['serviceLine']);

        $this->assertSame(
            '2030-01-05 12:10:00',
            $end->format('Y-m-d H:i:s'),
            'Overtime occupancy must be bounded to now + the configured window.'
        );

        // The window is derived, never persisted.
        $this->assertNull($f['serviceLine']->fresh()->expected_finish_at);
    }

    public function test_the_overtime_window_is_centrally_configurable()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 10:30:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 11:00:00');

        config(['flow.overtime_uncertainty_window_minutes' => 30]);

        $this->assertSame(30, $this->occupancy->overtimeWindowMinutes());
        $this->assertSame(
            '2030-01-05 11:30:00',
            $this->occupancy->occupancyEnd($f['serviceLine'])->format('Y-m-d H:i:s')
        );

        config(['flow.overtime_uncertainty_window_minutes' => 90]);

        $this->assertSame(
            '2030-01-05 12:30:00',
            $this->occupancy->occupancyEnd($f['serviceLine'])->format('Y-m-d H:i:s')
        );
    }

    public function test_overtime_rolls_forward_with_time_and_never_shortens_occupancy()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 10:30:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 12:00:00');
        $first = $this->occupancy->occupancyEnd($f['serviceLine']);

        Carbon::setTestNow('2030-01-05 12:20:00');
        $second = $this->occupancy->occupancyEnd($f['serviceLine']);

        $this->assertSame('2030-01-05 13:00:00', $first->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-05 13:20:00', $second->format('Y-m-d H:i:s'));
        $this->assertTrue($second->gt($first), 'The window must roll forward, never retreat.');
    }

    /* ------------------------------------------------------------------ */
    /*  Availability integration                                          */
    /* ------------------------------------------------------------------ */

    public function test_an_overtime_session_blocks_availability_for_the_rolling_window()
    {
        // Default fixture date is now + 3 days (inside the booking window).
        $f = $this->makeActiveSession();
        $date = $f['date'];

        ProviderSchedule::create([
            'id'          => (string) Str::uuid(),
            'provider_id' => $f['provider']->id,
            'day_of_week' => (int) Carbon::parse($date)->dayOfWeek,
            'open_time'   => '08:00:00',
            'close_time'  => '18:00:00',
            'is_closed'   => false,
        ]);

        // 11:10 → past original end (11:00) and derived estimate (11:05) → overtime.
        Carbon::setTestNow($date . ' 11:10:00');

        $result = app(AvailabilityEngine::class)->getAvailableSlots(
            $f['provider']->id,
            $f['location']->id,
            $date,
            $f['service']->id,
            $f['specialist']->id
        );

        $starts = $result->slots->where('available', true)->pluck('start')
            ->map(fn ($time) => Carbon::parse($time)->format('H:i:s'))->all();

        // Inside the window (10:00 → 12:10): blocked.
        $this->assertNotContains('11:30:00', $starts, 'Capacity inside the overtime window must not be offered.');
        $this->assertNotContains('12:00:00', $starts, 'Capacity inside the overtime window must not be offered.');

        // Beyond the window: offered again.
        $this->assertContains('12:30:00', $starts, 'Capacity beyond the bounded window must be offered. Status: ' . $result->status->value . '; slots: ' . implode(',', $starts));
    }

    public function test_a_completed_session_frees_availability_immediately()
    {
        $f = $this->makeActiveSession([
            'session_status' => 'completed',
            'actual_end_at'  => null,
        ]);
        $date = $f['date'];

        $f['serviceLine']->forceFill([
            'session_status' => 'completed',
            'actual_end_at'  => Carbon::parse($date . ' 10:30:00'),
        ])->save();

        ProviderSchedule::create([
            'id'          => (string) Str::uuid(),
            'provider_id' => $f['provider']->id,
            'day_of_week' => (int) Carbon::parse($date)->dayOfWeek,
            'open_time'   => '08:00:00',
            'close_time'  => '18:00:00',
            'is_closed'   => false,
        ]);

        Carbon::setTestNow($date . ' 10:35:00');

        $result = app(AvailabilityEngine::class)->getAvailableSlots(
            $f['provider']->id,
            $f['location']->id,
            $date,
            $f['service']->id,
            $f['specialist']->id
        );

        $this->assertContains(
            '11:00:00',
            $result->slots->where('available', true)->pluck('start')
                ->map(fn ($time) => Carbon::parse($time)->format('H:i:s'))->all(),
            'Released capacity after completion must be bookable. Status: ' . $result->status->value . '; slots: ' . implode(',', $result->slots->pluck('start')->all())
        );
    }

    /* ------------------------------------------------------------------ */
    /*  Correction 4 — professional scope + restricted conflict info      */
    /* ------------------------------------------------------------------ */

    public function test_revised_estimate_is_detected_as_a_conflict_for_a_final_booking_check()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 10:10:00');

        $account = $this->specialistActor($f['specialist']);

        // The professional now expects to run until 11:45.
        $this->revisionRequest($account, $f['serviceLine'], [
            'expected_finish_at' => '2030-01-05 11:45:00',
        ])->assertStatus(200);

        $conflictService = app(BookingConflictService::class);

        // 11:00–11:30 overlaps the revised expectation → conflict.
        $this->assertTrue(
            $conflictService->hasIntervalConflict(
                $f['specialist']->id,
                $f['location']->id,
                Carbon::parse('2030-01-05 11:00:00'),
                Carbon::parse('2030-01-05 11:30:00')
            ),
            'Final validation must honour the revised expected finish.'
        );

        // 11:45 onwards is free again.
        $this->assertFalse(
            $conflictService->hasIntervalConflict(
                $f['specialist']->id,
                $f['location']->id,
                Carbon::parse('2030-01-05 11:45:00'),
                Carbon::parse('2030-01-05 12:45:00')
            ),
            'Capacity beyond the revised expectation must remain bookable.'
        );
    }

    public function test_global_specialist_conflict_check_blocks_another_workplace_without_returning_booking_details()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time' => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
            'expected_finish_at' => '2030-01-05 11:45:00',
        ], ['date' => '2030-01-05']);

        $otherProvider = Provider::factory()->create();
        SpecialistAssignment::factory()->create([
            'specialist_id' => $f['specialist']->id,
            'provider_id' => $otherProvider->id,
            'location_id' => null,
            'status' => 'ACTIVE',
        ]);

        $conflict = app(BookingConflictService::class)->hasGlobalSpecialistConflict(
            $otherProvider->id,
            $f['specialist']->id,
            Carbon::parse('2030-01-05 11:30:00'),
            Carbon::parse('2030-01-05 12:00:00')
        );

        $this->assertTrue($conflict);
    }

    public function test_global_specialist_advisory_lock_is_shared_across_providers()
    {
        $specialistId = (string) Str::uuid();
        $firstProvider = (string) Str::uuid();
        $secondProvider = (string) Str::uuid();
        $conflicts = app(BookingConflictService::class);

        $conflicts->acquireSpecialistLock($specialistId, $firstProvider);
        // Reacquiring from another provider resolves to the same transaction lock.
        $conflicts->acquireSpecialistLock($specialistId, $secondProvider);

        config(['database.connections.flow01_lock_probe' => config('database.connections.pgsql')]);
        \DB::purge('flow01_lock_probe');
        $probe = \DB::connection('flow01_lock_probe');
        try {
            $result = $probe->selectOne(
                'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired',
                ["specialist:{$specialistId}"]
            );
            $this->assertFalse((bool) $result->acquired, 'A second transaction must observe the global Specialist lock as held.');
        } finally {
            $probe->disconnect();
            \DB::purge('flow01_lock_probe');
        }
    }

    public function test_queue_projection_cascades_estimate_delays_and_recovers_after_a_gap_without_editing_reservations()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time' => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:00:00',
            'expected_finish_at' => '2030-01-05 11:30:00',
        ], ['date' => '2030-01-05']);
        Carbon::setTestNow('2030-01-05 10:15:00');

        $makeReservation = function (string $time, string $end) use ($f) {
            $customer = Customer::factory()->create();
            $booking = Booking::create([
                'provider_id' => $f['provider']->id,
                'location_id' => $f['location']->id,
                'specialist_id' => $f['specialist']->id,
                'service_id' => $f['service']->id,
                'customer_id' => $customer->id,
                'date' => '2030-01-05',
                'time' => $time,
                'status' => 'confirmed',
            ]);
            return BookingService::create([
                'booking_id' => $booking->id,
                'service_id' => $f['service']->id,
                'start_time' => '2030-01-05 '.$time,
                'end_time' => '2030-01-05 '.$end,
                'session_status' => 'scheduled',
            ])->load(['booking', 'service']);
        };

        $next = $makeReservation('11:00:00', '12:00:00');
        $afterGap = $makeReservation('13:30:00', '14:30:00');
        $lines = BookingService::with(['booking', 'service'])
            ->whereIn('booking_id', [$f['booking']->id, $next->booking_id, $afterGap->booking_id])->get();
        $projection = app(ServiceQueueProjectionService::class)->project($lines);

        $this->assertSame('2030-01-05 11:30:00', $projection[$next->id]['projected_start']->format('Y-m-d H:i:s'));
        $this->assertSame(1800, $projection[$next->id]['expected_delay_seconds']);
        $this->assertTrue($projection[$next->id]['uncertain'], 'A scheduled projection behind a running session remains uncertain.');
        $this->assertSame('2030-01-05 13:30:00', $projection[$afterGap->id]['projected_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-05 11:00:00', $next->fresh()->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-05 12:00:00', $next->fresh()->end_time->format('Y-m-d H:i:s'));
    }

    public function test_early_completion_recovers_the_following_reservation_and_sequential_buffers_are_preserved()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time' => '2030-01-05 12:00:00',
            'started_at' => '2030-01-05 10:00:00',
            'session_status' => 'completed',
            'actual_end_at' => '2030-01-05 10:20:00',
        ], ['date' => '2030-01-05']);
        $f['service']->update(['buffer_after' => 15]);

        $nextBooking = Booking::create([
            'provider_id' => $f['provider']->id,
            'location_id' => $f['location']->id,
            'specialist_id' => $f['specialist']->id,
            'service_id' => $f['service']->id,
            'customer_id' => Customer::factory()->create()->id,
            'date' => '2030-01-05', 'time' => '10:30:00', 'status' => 'waiting',
            'waiting_since' => '2030-01-05 10:25:00',
            'payment_snapshot' => ['service_lines' => [[
                'service_id' => $f['service']->id,
                'buffer_before' => 0,
                'buffer_after' => 15,
            ]]],
        ]);
        $next = BookingService::create([
            'booking_id' => $nextBooking->id, 'service_id' => $f['service']->id,
            'start_time' => '2030-01-05 10:30:00', 'end_time' => '2030-01-05 11:30:00',
            'session_status' => 'scheduled',
        ]);

        $second = BookingService::create([
            'booking_id' => $nextBooking->id, 'service_id' => $f['service']->id,
            'start_time' => '2030-01-05 11:30:00', 'end_time' => '2030-01-05 12:30:00',
            'session_status' => 'scheduled',
        ]);
        $lines = BookingService::with(['booking', 'service'])
            ->whereIn('booking_id', [$f['booking']->id, $nextBooking->id])->get();
        $projection = app(ServiceQueueProjectionService::class)->project($lines);

        $this->assertSame('2030-01-05 10:30:00', $projection[$next->id]['projected_start']->format('Y-m-d H:i:s'));
        $this->assertSame('waiting', $projection[$next->id]['arrival_state']);
        $this->assertSame('2030-01-05 11:45:00', $projection[$second->id]['projected_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-05 12:30:00', $second->fresh()->end_time->format('Y-m-d H:i:s'));
    }

    public function test_availability_protects_projected_queue_commitments()
    {
        $date = Carbon::now()->addDays(3)->format('Y-m-d');
        $f = $this->makeActiveSession([
            'start_time' => $date.' 10:00:00',
            'end_time' => $date.' 11:00:00',
            'started_at' => $date.' 10:00:00',
            'expected_finish_at' => $date.' 11:30:00',
        ], ['date' => $date]);
        $next = Booking::create([
            'provider_id' => $f['provider']->id, 'location_id' => $f['location']->id,
            'specialist_id' => $f['specialist']->id, 'service_id' => $f['service']->id,
            'customer_id' => Customer::factory()->create()->id,
            'date' => $date, 'time' => '11:00:00', 'status' => 'confirmed',
        ]);
        BookingService::create([
            'booking_id' => $next->id, 'service_id' => $f['service']->id,
            'start_time' => $date.' 11:00:00', 'end_time' => $date.' 12:00:00',
            'session_status' => 'scheduled',
        ]);

        ProviderSchedule::create([
            'id' => (string) Str::uuid(), 'provider_id' => $f['provider']->id,
            'day_of_week' => (int) Carbon::parse($date)->dayOfWeek,
            'open_time' => '08:00:00', 'close_time' => '18:00:00', 'is_closed' => false,
        ]);
        \App\Models\LocationSchedule::create([
            'id' => (string) Str::uuid(), 'location_id' => $f['location']->id,
            'day_of_week' => Carbon::parse($date)->format('l'),
            'open_time' => '08:00:00', 'close_time' => '18:00:00', 'is_closed' => false,
        ]);

        $result = app(AvailabilityEngine::class)->getAvailableSlots(
            $f['provider']->id, $f['location']->id, $date, $f['service']->id, $f['specialist']->id
        );
        $slot = $result->slots->firstWhere('start', '12:15');

        $this->assertNotNull($slot);
        $this->assertFalse($slot['available'], 'The projected 11:30–12:30 commitment must block a new 12:15 service.');
        $this->assertSame($date.' 11:00:00', $next->fresh()->bookingServices()->first()->start_time->format('Y-m-d H:i:s'));
    }

    public function test_conflicts_outside_the_callers_scope_are_returned_as_a_restricted_indication()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 10:10:00');

        // A second, DIFFERENT provider/location where the same professional also works.
        $otherProvider = Provider::factory()->create();
        $otherLocation = Location::factory()->create(['provider_id' => $otherProvider->id]);

        SpecialistAssignment::factory()->create([
            'specialist_id' => $f['specialist']->id,
            'provider_id'   => $otherProvider->id,
            'location_id'   => $otherLocation->id,
            'status'        => 'ACTIVE',
        ]);

        $otherCustomer = Customer::factory()->create();

        $otherBooking = Booking::create([
            'provider_id'   => $otherProvider->id,
            'location_id'   => $otherLocation->id,
            'specialist_id' => $f['specialist']->id,
            'service_id'    => $f['service']->id,
            'customer_id'   => $otherCustomer->id,
            'date'          => '2030-01-05',
            'time'          => '11:15:00',
            'status'        => 'confirmed',
        ]);

        BookingService::create([
            'booking_id'     => $otherBooking->id,
            'service_id'     => $f['service']->id,
            'start_time'     => '2030-01-05 11:15:00',
            'end_time'       => '2030-01-05 12:15:00',
            'session_status' => 'scheduled',
        ]);

        $account = $this->specialistActor($f['specialist']);

        // Scope = the caller's OWN workplace only → the other workplace is restricted.
        $response = $this->actingAs($account, 'specialist')->postJson(
            "/api/v1/specialist-portal/sessions/{$f['serviceLine']->id}/expected-finish",
            ['expected_finish_at' => '2030-01-05 12:00:00']
        );

        $response->assertStatus(200);

        $conflicts = $response->json('conflicts');
        $this->assertNotEmpty($conflicts, 'The cross-workplace overlap must still be surfaced.');

        foreach ($conflicts as $conflict) {
            $this->assertSame('restricted', $conflict['scope']);
            $this->assertNull($conflict['booking_id'], 'No booking identifier may leak outside the scope.');
            $this->assertArrayNotHasKey('start_time', $conflict);
            $this->assertArrayNotHasKey('end_time', $conflict);
        }

        $encoded = json_encode($conflicts);
        $this->assertStringNotContainsString($otherBooking->id, $encoded);
        $this->assertStringNotContainsString($otherCustomer->id, $encoded);
    }

    public function test_conflicts_inside_the_callers_scope_are_returned_in_full()
    {
        $f = $this->makeActiveSession([
            'start_time' => '2030-01-05 10:00:00',
            'end_time'   => '2030-01-05 11:00:00',
            'started_at' => '2030-01-05 10:05:00',
        ], ['date' => '2030-01-05']);

        Carbon::setTestNow('2030-01-05 10:10:00');

        $customer = Customer::factory()->create();

        $later = Booking::create([
            'provider_id'   => $f['provider']->id,
            'location_id'   => $f['location']->id,
            'specialist_id' => $f['specialist']->id,
            'service_id'    => $f['service']->id,
            'customer_id'   => $customer->id,
            'date'          => '2030-01-05',
            'time'          => '11:30:00',
            'status'        => 'confirmed',
        ]);

        BookingService::create([
            'booking_id'     => $later->id,
            'service_id'     => $f['service']->id,
            'start_time'     => '2030-01-05 11:30:00',
            'end_time'       => '2030-01-05 12:30:00',
            'session_status' => 'scheduled',
        ]);

        $account = $this->specialistActor($f['specialist']);

        $response = $this->actingAs($account, 'specialist')->postJson(
            "/api/v1/specialist-portal/sessions/{$f['serviceLine']->id}/expected-finish",
            ['expected_finish_at' => '2030-01-05 12:00:00']
        );

        $response->assertStatus(200);

        $conflicts = $response->json('conflicts');
        $this->assertCount(1, $conflicts);
        $this->assertSame('authorized', $conflicts[0]['scope']);
        $this->assertSame($later->id, $conflicts[0]['booking_id']);
        $this->assertArrayHasKey('overlap_start', $conflicts[0]);
        $this->assertArrayHasKey('overlap_end', $conflicts[0]);

        // The existing appointment is never modified by the revision.
        $later->refresh();
        $this->assertSame('confirmed', $later->status);
        $this->assertSame('2030-01-05', $later->date->format('Y-m-d'));
        $this->assertSame('11:30:00', $later->time);
    }

    /* ------------------------------------------------------------------ */
    /*  Resource contract                                                 */
    /* ------------------------------------------------------------------ */

    public function test_start_response_exposes_the_revised_expected_finish_and_overtime_flag()
    {
        $f = $this->makeActiveSession([
            'session_status' => 'scheduled',
            'started_at'     => null,
        ], ['status' => 'confirmed']);

        $account = $this->specialistActor($f['specialist']);

        $start = $this->actingAs($account, 'specialist')
            ->postJson("/api/v1/specialist-portal/sessions/{$f['serviceLine']->id}/start");

        $start->assertStatus(200);
        $this->assertNotNull($start->json('expected_end_at'));
        $this->assertFalse($start->json('estimate_revised'));
        $this->assertFalse($start->json('overtime'));

        $revision = $this->revisionRequest($account, $f['serviceLine'], ['add_minutes' => 60]);
        $revision->assertStatus(200, $revision->getContent());

        $fresh = $f['serviceLine']->fresh();
        $expected = $this->occupancy->expectedFinish($fresh);

        $this->assertNotNull($fresh->expected_finish_at, $revision->getContent());
        $this->assertSame($expected->toIso8601String(), $fresh->expected_finish_at->toIso8601String());
        $this->assertNotNull($fresh->expected_finish_revised_at);
        $this->assertSame('in_progress', $fresh->session_status);
    }
}
