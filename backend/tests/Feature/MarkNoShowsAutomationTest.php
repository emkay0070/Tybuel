<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as BookingServiceModel;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Provider;
use App\Models\Service;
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
    private function makeOrganizationWithBooking(string $time = '08:00:00', ?Carbon $startedAt = null): array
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
            'date' => '2026-12-25',
            'time' => $time,
            'status' => 'confirmed',
        ]);

        $line = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse("2026-12-25 {$time}", 'UTC'),
            'end_time' => Carbon::parse("2026-12-25 {$time}", 'UTC')->addMinutes(30),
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
            $this->assertSame('no_show', $booking->fresh()->status, 'Each organization booking must be resolved.');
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
}
