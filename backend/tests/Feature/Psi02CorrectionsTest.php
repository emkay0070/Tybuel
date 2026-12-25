<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\PulseController;
use App\Models\Booking;
use App\Models\BookingService as BookingServiceModel;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Provider;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\User;
use App\Services\BookingService as BookingServiceManager;
use App\Services\SessionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Focused PSI-02 corrections coverage:
 *  - genuine cancellation timestamps + actor attribution
 *  - legacy PulseController derives active state from persisted session state
 */
class Psi02CorrectionsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_booking_cancellation_records_genuine_timestamp_and_actor(): void
    {
        $now = Carbon::parse('2026-12-25 10:00:00');
        Carbon::setTestNow($now);

        $provider = Provider::factory()->create();
        $location = Location::factory()->create(['provider_id' => $provider->id]);
        $customer = Customer::factory()->create();
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 60]);
        $actorId = (string) \Illuminate\Support\Str::uuid();

        $booking = Booking::create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'date' => $now->toDateString(),
            'time' => '11:00:00',
            'status' => 'confirmed',
        ]);

        BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse($now->toDateString() . ' 11:00:00'),
            'end_time' => Carbon::parse($now->toDateString() . ' 12:00:00'),
            'session_status' => 'scheduled',
        ]);

        $cancelled = app(BookingServiceManager::class)->transitionStatus(
            $booking,
            'cancelled',
            'staff',
            $actorId,
            'Customer requested cancellation'
        );

        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertTrue($now->equalTo($cancelled->cancelled_at));
        $this->assertSame('staff', $cancelled->cancelled_by_actor_type);
        $this->assertSame($actorId, $cancelled->cancelled_by_actor_id);

        $resource = (new \App\Http\Resources\BookingResource(
            $cancelled->load(['bookingServices.service', 'service', 'customer'])
        ))->resolve(Request::create('/api/v1/bookings', 'GET'));

        $this->assertSame($now->toIso8601String(), $resource['cancelled_at']);
    }

    public function test_session_cancellation_records_genuine_timestamp_and_actor(): void
    {
        $now = Carbon::parse('2026-12-25 10:00:00');
        Carbon::setTestNow($now);

        $provider = Provider::factory()->create();
        $location = Location::factory()->create(['provider_id' => $provider->id]);
        $specialist = Specialist::factory()->create();
        SpecialistAssignment::factory()->create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'status' => 'ACTIVE',
        ]);
        $account = SpecialistAccount::create([
            'specialist_id' => $specialist->id,
            'email' => "specialist-{$specialist->id}@example.com",
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);
        $customer = Customer::factory()->create();
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 60]);

        $booking = Booking::create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'specialist_id' => $specialist->id,
            'service_id' => $service->id,
            'date' => $now->toDateString(),
            'time' => '10:00:00',
            'status' => 'confirmed',
        ]);

        $line = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse($now->toDateString() . ' 10:00:00'),
            'end_time' => Carbon::parse($now->toDateString() . ' 11:00:00'),
            'session_status' => 'scheduled',
        ]);

        $cancelled = app(SessionService::class)->cancelSession($line, $account);

        $this->assertSame('cancelled', $cancelled->session_status);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertTrue($now->equalTo($cancelled->cancelled_at));
        $this->assertSame(SpecialistAccount::class, $cancelled->cancelled_by_actor_type);
        $this->assertSame($account->id, $cancelled->cancelled_by_actor_id);

        $resource = (new \App\Http\Resources\BookingResource(
            $booking->fresh()->load(['bookingServices.service', 'service', 'customer'])
        ))->resolve(Request::create('/api/v1/bookings', 'GET'));

        $this->assertSame($now->toIso8601String(), $resource['sessions'][0]['cancelled_at']);
    }

    public function test_legacy_pulse_uses_persisted_session_state_not_scheduled_window(): void
    {
        $now = Carbon::parse('2026-12-25 10:15:00');
        Carbon::setTestNow($now);

        $provider = Provider::factory()->create();
        $location = Location::factory()->primary()->create(['provider_id' => $provider->id]);
        $staff = Staff::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'name' => 'Alex Stylist',
        ]);
        $customer = Customer::factory()->create(['name' => 'Jane Doe']);
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 60]);

        $booking = Booking::create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'staff_id' => $staff->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'date' => $now->toDateString(),
            'time' => '10:00:00',
            'status' => 'in_progress',
        ]);

        $line = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse($now->toDateString() . ' 10:00:00'),
            'end_time' => Carbon::parse($now->toDateString() . ' 11:00:00'),
            'session_status' => 'scheduled',
        ]);

        $request = Request::create('/api/v1/pulse', 'GET');
        $request->attributes->set('provider_id', $provider->id);
        $request->attributes->set('location_id', $location->id);

        // Scheduled window covers "now", but no service session is running.
        $payload = app(PulseController::class)->index($request)->getData(true);
        $this->assertSame('Available', $payload['stations'][0]['status']);
        $this->assertSame('waiting', $payload['timeline'][0]['status']);
        $this->assertEmpty(collect($payload['notifications'])->where('id', 'start_' . $booking->id));

        // Persisted in-progress session makes the station busy.
        $line->update([
            'session_status' => 'in_progress',
            'started_at' => $now->copy()->subMinutes(5),
        ]);

        $payload = app(PulseController::class)->index($request)->getData(true);
        $this->assertSame('Busy', $payload['stations'][0]['status']);
        $this->assertSame(55, $payload['stations'][0]['minutes_remaining']);
        $this->assertSame('in_progress', $payload['timeline'][0]['status']);
        $this->assertNotEmpty(collect($payload['notifications'])->where('id', 'start_' . $booking->id));
    }
}
