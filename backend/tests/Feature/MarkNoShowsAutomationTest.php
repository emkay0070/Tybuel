<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as BookingServiceModel;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Provider;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PSI-04 Part C — backend no-show automation.
 *
 * Verifies that `bookings:mark-no-shows` processes every eligible booking
 * across MULTIPLE organizations in a single run (privileged discovery followed
 * by per-organization execution) while preserving the legacy rules:
 *   - grace period is evaluated in the business timezone,
 *   - a booking with any started session is never marked,
 *   - remaining service lines are released (cancelled + attributed),
 *   - re-running is idempotent (no double processing).
 */
class MarkNoShowsAutomationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 12:00 UTC — the 08:00 bookings below are well past the 15-minute grace.
        Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Build a provider/location/customer/service/booking/service-line tuple.
     * Each call creates a DISTINCT organization (via the Provider factory) so
     * multi-organization processing is genuinely exercised.
     *
     * @return array{0: Booking, 1: BookingServiceModel}
     */
    private function makeOrganizationWithBooking(string $time = '08:00:00', ?Carbon $startedAt = null, string $date = '2026-12-25'): array
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create([
            'provider_id' => $provider->id,
            'timezone' => 'UTC',
        ]);
        $customer = Customer::factory()->create();
        $service = Service::factory()->create([
            'provider_id' => $provider->id,
            'duration' => 30,
        ]);

        $booking = Booking::create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'date' => $date,
            'time' => $time,
            'status' => 'confirmed',
        ]);

        $line = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse("{$date} {$time}", 'UTC'),
            'end_time' => Carbon::parse("{$date} {$time}", 'UTC')->addMinutes(30),
            'session_status' => $startedAt ? 'in_progress' : 'scheduled',
            'started_at' => $startedAt,
        ]);

        return [$booking->fresh(), $line->fresh()];
    }

    public function test_marks_no_shows_across_multiple_organizations_in_one_run(): void
    {
        [$bookingA, $lineA] = $this->makeOrganizationWithBooking();
        [$bookingB, $lineB] = $this->makeOrganizationWithBooking();

        // Sanity: two distinct organizations.
        $this->assertNotSame($bookingA->provider_id, $bookingB->provider_id);
        $this->assertNotSame(
            $bookingA->location?->provider?->organization_id,
            $bookingB->location?->provider?->organization_id
        );

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        foreach ([$bookingA, $bookingB] as $booking) {
            $fresh = $booking->fresh();
            $this->assertSame('no_show', $fresh->status, 'Each organization booking must be resolved.');
            // REG-01: the canonical no-show transition must also resolve the
            // operational state so finished appointments stop being re-evaluated.
            $this->assertSame('resolved', $fresh->operational_state, 'A no-show must resolve operational_state.');
            $this->assertDatabaseHas('booking_activities', [
                'booking_id' => $booking->id,
                'type' => 'no_show_marked',
            ]);
        }

        foreach ([$lineA, $lineB] as $line) {
            $fresh = $line->fresh();
            $this->assertSame('cancelled', $fresh->session_status, 'Released capacity must be cancelled.');
            $this->assertNotNull($fresh->cancelled_at);
            $this->assertSame('system', $fresh->cancelled_by_actor_type);
        }
    }

    public function test_booking_within_grace_period_is_not_marked(): void
    {
        // 11:55 with a 15-minute grace ends at 12:10 — still within grace at 12:00.
        [$booking] = $this->makeOrganizationWithBooking('11:55:00');

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $booking->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_booking_with_started_session_is_never_marked(): void
    {
        [$booking] = $this->makeOrganizationWithBooking('08:00:00', Carbon::parse('2026-12-25 08:05:00', 'UTC'));

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $this->assertSame('confirmed', $booking->fresh()->status, 'A started session must protect the booking.');
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $booking->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_marking_is_idempotent_across_runs(): void
    {
        [$booking] = $this->makeOrganizationWithBooking();

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);
        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $this->assertSame('no_show', $booking->fresh()->status);
        $this->assertSame(
            1,
            BookingActivity::where('booking_id', $booking->id)->where('type', 'no_show_marked')->count(),
            'A second run must not double-process the booking.'
        );
    }

    public function test_repeat_runs_are_a_complete_no_op_for_a_marked_booking(): void
    {
        [$booking, $line] = $this->makeOrganizationWithBooking();

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $afterFirst = $booking->fresh();
        $lineAfterFirst = $line->fresh();
        $activityCount = BookingActivity::where('booking_id', $booking->id)->count();

        // Two further runs must not re-mark, re-cancel or re-log anything.
        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);
        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $afterRepeat = $booking->fresh();
        $this->assertSame('no_show', $afterRepeat->status);
        $this->assertSame($afterFirst->operational_state, $afterRepeat->operational_state);
        $this->assertSame(
            $afterFirst->updated_at->toDateTimeString(),
            $afterRepeat->updated_at->toDateTimeString(),
            'A repeat run must not touch the already-resolved booking row.'
        );

        $lineAfterRepeat = $line->fresh();
        $this->assertSame('cancelled', $lineAfterRepeat->session_status);
        $this->assertSame(
            $lineAfterFirst->cancelled_at->toDateTimeString(),
            $lineAfterRepeat->cancelled_at->toDateTimeString(),
            'The released service line must not be re-cancelled.'
        );

        $this->assertSame(
            $activityCount,
            BookingActivity::where('booking_id', $booking->id)->count(),
            'Repeat runs must not append any audit rows.'
        );
        $this->assertSame(
            1,
            BookingActivity::where('booking_id', $booking->id)->where('type', 'no_show_marked')->count()
        );
    }

    public function test_marking_one_booking_leaves_its_neighbour_untouched(): void
    {
        // Booking A — overdue (08:00; grace ends 08:15) and must be marked.
        [$bookingA, $lineA] = $this->makeOrganizationWithBooking('08:00:00');

        // Booking B — SAME provider/location/customer/service, but far in the
        // future, so it shares every scope dimension with A. Marking A must not
        // spill onto B.
        $bookingB = Booking::create([
            'provider_id' => $bookingA->provider_id,
            'location_id' => $bookingA->location_id,
            'customer_id' => $bookingA->customer_id,
            'service_id'  => $bookingA->service_id,
            'date'        => '2026-12-26',
            'time'        => '09:00:00',
            'status'      => 'confirmed',
        ]);
        $lineB = BookingServiceModel::create([
            'booking_id'     => $bookingB->id,
            'service_id'     => $bookingA->service_id,
            'start_time'     => Carbon::parse('2026-12-26 09:00:00', 'UTC'),
            'end_time'       => Carbon::parse('2026-12-26 09:30:00', 'UTC'),
            'session_status' => 'scheduled',
        ]);

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        // A is resolved.
        $this->assertSame('no_show', $bookingA->fresh()->status);
        $this->assertSame('cancelled', $lineA->fresh()->session_status);

        // B is completely untouched.
        $freshB = $bookingB->fresh();
        $this->assertSame('confirmed', $freshB->status);
        $this->assertSame('upcoming', $freshB->operational_state);
        $this->assertSame('scheduled', $lineB->fresh()->session_status);
        $this->assertNull($lineB->fresh()->cancelled_at);
        $this->assertNull($lineB->fresh()->cancelled_by_actor_type);
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $bookingB->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_tomorrows_appointment_is_never_marked(): void
    {
        // Now is 2026-12-25 12:00 UTC; the appointment is tomorrow morning.
        [$booking, $line] = $this->makeOrganizationWithBooking('09:00:00', null, '2026-12-26');

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $fresh = $booking->fresh();
        $this->assertSame('confirmed', $fresh->status, "Tomorrow's appointment must remain unchanged.");
        $this->assertSame('upcoming', $fresh->operational_state);
        $this->assertSame('scheduled', $line->fresh()->session_status, 'Capacity must not be released.');
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $booking->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_todays_future_appointment_is_never_marked(): void
    {
        // Now is 2026-12-25 12:00 UTC; the appointment is later today.
        [$booking] = $this->makeOrganizationWithBooking('18:00:00');

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $fresh = $booking->fresh();
        $this->assertSame('confirmed', $fresh->status, "Today's future appointment must remain unchanged.");
        $this->assertSame('upcoming', $fresh->operational_state);
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $booking->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_appointment_within_grace_window_is_not_marked(): void
    {
        // 12:00 with a 15-minute grace ends at 12:15 — still within grace at 12:00.
        [$booking] = $this->makeOrganizationWithBooking('12:00:00');

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $booking->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_overdue_appointment_is_marked_as_no_show(): void
    {
        // 11:00 with a 15-minute grace ends at 11:15 — overdue at 12:00.
        [$booking] = $this->makeOrganizationWithBooking('11:00:00');

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $fresh = $booking->fresh();
        $this->assertSame('no_show', $fresh->status, 'An eligible overdue appointment must become a no-show.');
        $this->assertSame('resolved', $fresh->operational_state);
        $this->assertDatabaseHas('booking_activities', [
            'booking_id' => $booking->id,
            'type' => 'no_show_marked',
        ]);
    }

    public function test_a_business_caused_queue_delay_does_not_mark_the_next_customer_as_a_no_show(): void
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create(['provider_id' => $provider->id, 'timezone' => 'UTC']);
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 60]);
        $specialist = Specialist::factory()->create(['active' => true]);
        SpecialistAssignment::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'specialist_id' => $specialist->id,
            'status' => 'ACTIVE',
        ]);
        $customer = Customer::factory()->create();

        $running = Booking::create([
            'provider_id' => $provider->id, 'location_id' => $location->id,
            'customer_id' => $customer->id, 'specialist_id' => $specialist->id,
            'service_id' => $service->id, 'date' => '2026-12-25',
            'time' => '10:00:00', 'status' => 'in_progress',
        ]);
        BookingServiceModel::create([
            'booking_id' => $running->id, 'service_id' => $service->id,
            'start_time' => '2026-12-25 10:00:00', 'end_time' => '2026-12-25 11:00:00',
            'started_at' => '2026-12-25 10:00:00', 'expected_finish_at' => '2026-12-25 12:30:00',
            'session_status' => 'in_progress',
        ]);

        $delayed = Booking::create([
            'provider_id' => $provider->id, 'location_id' => $location->id,
            'customer_id' => Customer::factory()->create()->id,
            'specialist_id' => $specialist->id, 'service_id' => $service->id,
            'date' => '2026-12-25', 'time' => '11:00:00', 'status' => 'confirmed',
        ]);
        BookingServiceModel::create([
            'booking_id' => $delayed->id, 'service_id' => $service->id,
            'start_time' => '2026-12-25 11:00:00', 'end_time' => '2026-12-25 12:00:00',
            'session_status' => 'scheduled',
        ]);

        $this->artisan('bookings:mark-no-shows')->assertExitCode(0);

        $this->assertSame('confirmed', $delayed->fresh()->status);
        $this->assertDatabaseMissing('booking_activities', [
            'booking_id' => $delayed->id,
            'type' => 'no_show_marked',
        ]);
    }
}
