<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Confirms that significant booking lifecycle mutations preserve the original
 * and revised values, the timestamp and the actor through the canonical
 * BookingActivity store — including the scheduling mutations (reschedule /
 * reassignment) that are not status transitions.
 */
class BookingLifecycleActivityTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $testDate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testDate = CarbonImmutable::now()->addDays(2);
    }

    public function test_single_service_reschedule_records_original_and_revised_values(): void
    {
        $provider = Provider::factory()->create(['timezone' => 'Africa/Kampala']);
        $location = Location::factory()->create(['provider_id' => $provider->id]);
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 30]);
        $customer = Customer::factory()->create();

        $booking = Booking::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'specialist_id' => null,
            'date' => $this->testDate->toDateString(),
            'time' => '10:00',
            'status' => 'confirmed',
        ]);

        $controller = new \App\Http\Controllers\Api\V1\BookingController(
            app(\App\Services\BookingService::class),
            app(\App\Services\NotificationService::class),
        );

        // A workspace-wide owner may act on any booking for the provider.
        $user = User::factory()->create(['status' => 'active']);
        ProviderUser::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'role' => 'owner',
            'authority_scope' => 'provider_wide',
        ]);
        $this->actingAs($user);

        $request = \Illuminate\Http\Request::create('/api/v1/bookings/'.$booking->id, 'PUT', [
            'time' => '11:00',
        ]);
        $request->attributes->set('provider_id', $provider->id);
        $request->attributes->set('location_id', $location->id);

        $response = $controller->update($request, $booking);
        $this->assertSame(200, $response->status());

        $activity = BookingActivity::where('booking_id', $booking->id)
            ->where('type', 'booking_rescheduled')
            ->sole();

        $this->assertSame('10:00', $activity->data['changes']['time']['from']);
        $this->assertSame('11:00', $activity->data['changes']['time']['to']);
        $this->assertSame('staff', $activity->actor_type);
        $this->assertNotNull($activity->created_at);
        $this->assertSame('11:00', $booking->fresh()->time);
    }

    public function test_reassignment_is_recorded_as_booking_updated(): void
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create(['provider_id' => $provider->id]);
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 30]);
        $customer = Customer::factory()->create();

        $booking = Booking::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'specialist_id' => null,
            'date' => $this->testDate->toDateString(),
            'time' => '10:00',
            'status' => 'confirmed',
        ]);

        $before = [
            'date' => $booking->date?->toDateString(),
            'time' => $booking->time,
            'specialist_id' => $booking->specialist_id,
            'location_id' => $booking->location_id,
        ];

        $booking->specialist_id = (string) Str::uuid();
        $activity = BookingActivity::recordLifecycleChange($booking, $before, 'staff', null);

        $this->assertNotNull($activity);
        $this->assertSame('booking_updated', $activity->type);
        $this->assertNull($activity->data['changes']['specialist_id']['from']);
        $this->assertSame($booking->specialist_id, $activity->data['changes']['specialist_id']['to']);
    }

    public function test_unchanged_booking_writes_no_activity(): void
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create(['provider_id' => $provider->id]);
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 30]);
        $customer = Customer::factory()->create();

        $booking = Booking::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'specialist_id' => null,
            'date' => $this->testDate->toDateString(),
            'time' => '10:00',
            'status' => 'confirmed',
        ]);

        $before = [
            'date' => $booking->date?->toDateString(),
            'time' => $booking->time,
            'specialist_id' => $booking->specialist_id,
            'location_id' => $booking->location_id,
        ];

        $this->assertNull(BookingActivity::recordLifecycleChange($booking, $before));
        $this->assertSame(0, BookingActivity::where('booking_id', $booking->id)->count());
    }

    public function test_multi_service_move_records_original_and_revised_values(): void
    {
        [$provider, $location] = $this->makeProviderWithLocation();
        $first = $this->makeServiceAvailableAt($provider, $location);
        $last = $this->makeServiceAvailableAt($provider, $location);
        $last->update(['duration' => 45, 'price' => 21000]);
        $specialist = $this->makeSpecialistAt($provider, $location);

        $response = $this->postJson('/api/v1/bookings/with-account', [
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_name' => 'Ada Lovelace',
            'customer_phone' => '+256700123456',
            'customer_email' => null,
            'service_id' => [$first->id, $last->id],
            'specialist_id' => $specialist->id,
            'date' => $this->testDate->toDateString(),
            'time' => '10:00',
        ])->assertCreated();

        $booking = Booking::findOrFail($response->json('booking.id'));
        $this->assertGreaterThan(1, $booking->bookingServices()->count());

        DB::transaction(fn () => app(\App\Services\SequentialBooking::class)->move($booking, ['time' => '12:00']));

        $activity = BookingActivity::where('booking_id', $booking->id)
            ->where('type', 'booking_rescheduled')
            ->sole();

        $this->assertSame('10:00', $activity->data['changes']['time']['from']);
        $this->assertSame('12:00', $activity->data['changes']['time']['to']);
        $this->assertSame('staff', $activity->actor_type);
        $this->assertSame('12:00', $booking->fresh()->time);
    }

    private function makeProviderWithLocation(): array
    {
        $provider = Provider::factory()->create(['timezone' => 'Africa/Kampala']);
        $location = Location::factory()->primary()->create(['provider_id' => $provider->id]);

        return [$provider, $location];
    }

    private function makeServiceAvailableAt(Provider $provider, Location $location): Service
    {
        $service = Service::factory()->create([
            'provider_id' => $provider->id,
            'duration' => 30,
            'price' => 50000,
        ]);

        DB::table('location_service')->insert([
            'location_id' => $location->id,
            'service_id' => $service->id,
            'is_available' => true,
            'online_booking_enabled' => true,
            'min_booking_notice_override' => 0,
        ]);

        return $service;
    }

    private function makeSpecialistAt(Provider $provider, Location $location): Specialist
    {
        $specialist = Specialist::factory()->create();

        $assignment = SpecialistAssignment::factory()->create([
            'location_id' => $location->id,
            'provider_id' => $provider->id,
            'specialist_id' => $specialist->id,
            'status' => 'ACTIVE',
        ]);

        foreach (DB::table('location_service')
                     ->where('location_id', $location->id)
                     ->pluck('service_id') as $serviceId) {
            DB::table('specialist_service')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'specialist_id' => $specialist->id,
                'service_id' => $serviceId,
                'skill_level' => 'intermediate',
                'is_primary' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->insertSchedules($provider, $location, $assignment);

        return $specialist;
    }

    private function insertSchedules(Provider $provider, Location $location, SpecialistAssignment $assignment): void
    {
        DB::table('provider_schedules')->insert([
            'id' => (string) Str::uuid(),
            'provider_id' => $provider->id,
            'day_of_week' => $this->testDate->dayOfWeek,
            'status' => 'ACTIVE',
            'open_time' => '08:00:00',
            'close_time' => '20:00:00',
        ]);

        DB::table('location_schedules')->insert([
            'id' => (string) Str::uuid(),
            'location_id' => $location->id,
            'day_of_week' => $this->testDate->format('l'),
            'is_closed' => false,
            'open_time' => '08:00:00',
            'close_time' => '20:00:00',
        ]);

        DB::table('assignment_schedules')->insert([
            'id' => (string) Str::uuid(),
            'assignment_id' => $assignment->id,
            'day_of_week' => $this->testDate->format('l'),
            'status' => 'ACTIVE',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
        ]);
    }
}
