<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingService as BookingServiceModel;
use App\Models\Customer;
use App\Models\CustomerPreference;
use App\Models\Location;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\User;
use App\Services\AvailabilityEngine;
use App\Services\SessionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Psi03CancellationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;
    private Provider $provider;
    private Location $location;
    private Specialist $specialist;
    private SpecialistAssignment $assignment;
    private SpecialistAccount $account;
    private Service $service;
    private Service $longService;
    private Staff $staff;
    private Staff $otherStaff;
    private User $owner;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = Carbon::parse('2026-12-25 09:00:00');
        Carbon::setTestNow($this->now);

        $this->provider = Provider::factory()->create();
        $this->location = Location::factory()->create([
            'provider_id' => $this->provider->id,
            'is_primary' => true,
        ]);

        $this->specialist = Specialist::factory()->create([
            'name' => 'Braba',
            'active' => true,
        ]);
        $this->assignment = SpecialistAssignment::factory()->create([
            'specialist_id' => $this->specialist->id,
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'status' => 'ACTIVE',
        ]);

        $this->account = SpecialistAccount::create([
            'specialist_id' => $this->specialist->id,
            'email' => 'braba@example.com',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $this->service = Service::factory()->create([
            'provider_id' => $this->provider->id,
            'name' => 'Haircut',
            'duration' => 30,
            'buffer_before' => 0,
            'buffer_after' => 0,
            'min_booking_notice' => 0,
        ]);
        $this->longService = Service::factory()->create([
            'provider_id' => $this->provider->id,
            'name' => 'Coloring',
            'duration' => 60,
            'buffer_before' => 0,
            'buffer_after' => 0,
            'min_booking_notice' => 0,
        ]);

        DB::table('location_service')->insert([
            [
                'location_id' => $this->location->id,
                'service_id' => $this->service->id,
                'is_available' => true,
                'online_booking_enabled' => true,
                'min_booking_notice_override' => 0,
            ],
            [
                'location_id' => $this->location->id,
                'service_id' => $this->longService->id,
                'is_available' => true,
                'online_booking_enabled' => true,
                'min_booking_notice_override' => 0,
            ],
        ]);

        foreach ([$this->service, $this->longService] as $service) {
            DB::table('specialist_service')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'specialist_id' => $this->specialist->id,
                'service_id' => $service->id,
                'skill_level' => 'intermediate',
                'is_primary' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('provider_schedules')->insert([
            'id' => (string) Str::uuid(),
            'provider_id' => $this->provider->id,
            'day_of_week' => $this->now->dayOfWeek,
            'status' => 'ACTIVE',
            'open_time' => '08:00:00',
            'close_time' => '20:00:00',
        ]);
        DB::table('location_schedules')->insert([
            'id' => (string) Str::uuid(),
            'location_id' => $this->location->id,
            'day_of_week' => $this->now->format('l'),
            'is_closed' => false,
            'open_time' => '08:00:00',
            'close_time' => '20:00:00',
        ]);
        DB::table('assignment_schedules')->insert([
            'id' => (string) Str::uuid(),
            'assignment_id' => $this->assignment->id,
            'day_of_week' => $this->now->format('l'),
            'status' => 'ACTIVE',
            'start_time' => '08:00:00',
            'end_time' => '20:00:00',
        ]);

        $this->staff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'active' => true,
        ]);
        $this->otherStaff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'active' => true,
        ]);

        $this->owner = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->create([
            'user_id' => $this->owner->id,
            'provider_id' => $this->provider->id,
            'role' => 'owner',
            'authority_scope' => 'provider_wide',
        ]);
        $this->token = $this->owner->createToken('psi03')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createBooking(
        Customer $customer,
        Service $service,
        string $startTime = '10:00:00',
        string $status = 'confirmed',
        ?Staff $staff = null,
        ?string $endTime = null,
    ): array {
        $date = $this->now->toDateString();
        $endTime ??= Carbon::parse("{$date} {$startTime}")
            ->addMinutes($service->duration)
            ->format('H:i:s');

        $booking = Booking::create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'customer_id' => $customer->id,
            'specialist_id' => $this->specialist->id,
            'service_id' => $service->id,
            'staff_id' => ($staff ?? $this->staff)->id,
            'date' => $date,
            'time' => $startTime,
            'status' => $status,
            'arrived_at' => in_array($status, ['arrived', 'waiting', 'in_progress'], true) ? now() : null,
            'waiting_since' => $status === 'waiting' ? now() : null,
        ]);

        $line = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse("{$date} {$startTime}"),
            'end_time' => Carbon::parse("{$date} {$endTime}"),
            'session_status' => 'scheduled',
        ]);

        return [$booking, $line];
    }

    private function slotFor(Service $service, string $start = '10:00'): ?array
    {
        $availability = app(AvailabilityEngine::class)->getAvailableSlots(
            $this->provider->id,
            $this->location->id,
            $this->now->toDateString(),
            $service->id,
            $this->specialist->id
        );

        $slot = $availability->slots->first(fn ($row) => ($row['start'] ?? null) === $start);

        return $slot && ($slot['available'] ?? true) ? $slot : null;
    }

    private function snapshot(): array
    {
        return $this->withToken($this->token)
            ->withHeaders([
                'X-Provider-Id' => $this->provider->id,
                'X-Location-Id' => $this->location->id,
            ])
            ->getJson('/api/v1/floor/snapshot')
            ->assertOk()
            ->json();
    }

    public function test_session_cancellation_transitions_parent_and_releases_capacity(): void
    {
        $customer = Customer::factory()->create(['name' => 'Cancelled Client']);
        [$booking, $line] = $this->createBooking($customer, $this->service);

        $this->assertNull($this->slotFor($this->service), 'Booked slot must be unavailable before cancellation');

        $cancelled = app(SessionService::class)->cancelSession($line, $this->account);

        $this->assertSame('cancelled', $cancelled->session_status);
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->cancelled_at);
        $this->assertSame('specialist', $booking->fresh()->cancelled_by_actor_type);
        $this->assertSame($this->account->id, $booking->fresh()->cancelled_by_actor_id);
        $this->assertNotNull($this->slotFor($this->service), 'Cancelled slot must be available again');
    }

    public function test_partial_delivery_line_cancellation_completes_parent_and_preserves_delivered_line(): void
    {
        // PSI-04 resolves the documented partial-delivery blocker: an
        // undelivered line may now be cancelled independently, delivered
        // work is preserved, and the parent reaches a terminal state.
        $customer = Customer::factory()->create();
        [$booking, $firstLine] = $this->createBooking($customer, $this->service);
        $firstLine->update([
            'session_status' => 'completed',
            'started_at' => $this->now->copy()->subMinutes(30),
            'actual_end_at' => $this->now->copy(),
        ]);
        $booking->update(['status' => 'in_progress']);

        $secondLine = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $this->longService->id,
            'start_time' => $this->now->copy()->addHour(),
            'end_time' => $this->now->copy()->addHours(2),
            'session_status' => 'scheduled',
        ]);

        app(SessionService::class)->cancelSession($secondLine, $this->account);

        // Delivered line untouched; cancelled line terminal; parent completed.
        $this->assertSame('completed', $firstLine->fresh()->session_status);
        $this->assertSame('cancelled', $secondLine->fresh()->session_status);
        $this->assertNotNull($secondLine->fresh()->cancelled_at);
        $this->assertSame('completed', $booking->fresh()->status);
        $this->assertNotNull($firstLine->fresh()->actual_end_at);
    }

    public function test_recovery_recommends_eligible_waiting_customer_and_assigns_safely(): void
    {
        $cancelledCustomer = Customer::factory()->create(['name' => 'Cancelled Client']);
        [$cancelledBooking, $cancelledLine] = $this->createBooking($cancelledCustomer, $this->service);
        app(SessionService::class)->cancelSession($cancelledLine, $this->account);

        $andrew = Customer::factory()->create(['name' => 'Andrew Mensah']);
        [$waitingBooking, $waitingLine] = $this->createBooking(
            $andrew,
            $this->service,
            '11:00:00',
            'waiting'
        );

        $existingCustomer = Customer::factory()->create(['name' => 'Existing Client']);
        [$existingBooking, $existingLine] = $this->createBooking(
            $existingCustomer,
            $this->longService,
            '11:00:00',
            'confirmed'
        );
        $existingBefore = [
            'date' => $existingBooking->fresh()->date->toDateString(),
            'time' => $existingBooking->fresh()->time,
            'status' => $existingBooking->fresh()->status,
            'specialist_id' => $existingBooking->fresh()->specialist_id,
        ];
        $existingLineBefore = [
            'start_time' => $existingLine->fresh()->start_time->toDateTimeString(),
            'end_time' => $existingLine->fresh()->end_time->toDateTimeString(),
            'session_status' => $existingLine->fresh()->session_status,
        ];

        $snapshot = $this->snapshot();
        $this->assertCount(1, $snapshot['recovery']);
        $recommendation = $snapshot['recovery'][0];
        $this->assertSame('Andrew Mensah', $recommendation['customer']['name']);
        $this->assertSame($this->specialist->id, $recommendation['specialist']['id']);
        $this->assertSame('Braba', $recommendation['specialist']['name']);
        $this->assertSame(30, $recommendation['capacity_minutes']);
        $this->assertStringContainsString('30 minutes available with Braba', $recommendation['message']);
        $this->assertStringContainsString('Andrew', $recommendation['message']);
        $this->assertStringContainsString('haircut', strtolower($recommendation['message']));

        $response = $this->withToken($this->token)
            ->withHeaders([
                'X-Provider-Id' => $this->provider->id,
                'X-Location-Id' => $this->location->id,
            ])
            ->postJson('/api/v1/floor/recovery/'.$recommendation['id'].'/assign');

        $response->assertOk();
        $this->assertSame('Waiting customer assigned to the released slot.', $response->json('message'));

        $assigned = $waitingBooking->fresh();
        $this->assertSame('confirmed', $assigned->status);
        $this->assertSame('10:00:00', Carbon::parse($assigned->time)->format('H:i:s'));
        $this->assertSame($this->specialist->id, $assigned->specialist_id);
        $this->assertNull($assigned->waiting_since);
        $this->assertNull($assigned->queue_position);

        $assignedLine = $waitingLine->fresh();
        $this->assertSame('10:00', $assignedLine->start_time->format('H:i'));
        $this->assertSame('10:30', $assignedLine->end_time->format('H:i'));
        $this->assertSame('scheduled', $assignedLine->session_status);

        // No duplicate booking was created.
        $this->assertSame(1, Booking::where('customer_id', $andrew->id)->count());

        // Existing confirmed appointment is untouched.
        $existingAfter = $existingBooking->fresh();
        $existingLineAfter = $existingLine->fresh();
        $this->assertSame($existingBefore, [
            'date' => $existingAfter->date->toDateString(),
            'time' => $existingAfter->time,
            'status' => $existingAfter->status,
            'specialist_id' => $existingAfter->specialist_id,
        ]);
        $this->assertSame($existingLineBefore, [
            'start_time' => $existingLineAfter->start_time->toDateTimeString(),
            'end_time' => $existingLineAfter->end_time->toDateTimeString(),
            'session_status' => $existingLineAfter->session_status,
        ]);

        // Recommendation disappears after assignment and cannot be replayed.
        $after = $this->snapshot();
        $this->assertSame([], $after['recovery']);

        $replay = $this->withToken($this->token)
            ->withHeaders([
                'X-Provider-Id' => $this->provider->id,
                'X-Location-Id' => $this->location->id,
            ])
            ->postJson('/api/v1/floor/recovery/'.$recommendation['id'].'/assign');
        $replay->assertStatus(422);
    }

    public function test_ineligible_waiting_customers_are_not_recommended_and_slot_stays_available(): void
    {
        $cancelledCustomer = Customer::factory()->create();
        [$cancelledBooking, $cancelledLine] = $this->createBooking($cancelledCustomer, $this->service);
        app(SessionService::class)->cancelSession($cancelledLine, $this->account);

        // Ineligible: service too long for released 30-minute capacity.
        $tooLong = Customer::factory()->create(['name' => 'Too Long']);
        $this->createBooking($tooLong, $this->longService, '11:00:00', 'waiting');

        // Ineligible: preference conflicts with the released professional/staff.
        $preferred = Customer::factory()->create(['name' => 'Prefers Other']);
        CustomerPreference::create([
            'customer_id' => $preferred->id,
            'preferred_staff_id' => $this->otherStaff->id,
            'notification_preferences' => [],
            'booking_preferences' => [],
        ]);
        $this->createBooking($preferred, $this->service, '11:00:00', 'waiting', $this->otherStaff);

        // Ineligible: confirmed later appointment exists for the same customer.
        $hasConfirmedLater = Customer::factory()->create(['name' => 'Has Later']);
        $this->createBooking($hasConfirmedLater, $this->service, '11:00:00', 'waiting');
        $this->createBooking($hasConfirmedLater, $this->service, '15:00:00', 'confirmed');

        $snapshot = $this->snapshot();

        $this->assertSame([], $snapshot['recovery']);
        $this->assertNotNull($this->slotFor($this->service), 'Unrecommended slot must remain normally available');
    }

    public function test_existing_confirmed_booking_in_released_slot_prevents_recommendation(): void
    {
        $cancelledCustomer = Customer::factory()->create();
        [$cancelledBooking, $cancelledLine] = $this->createBooking($cancelledCustomer, $this->service);
        app(SessionService::class)->cancelSession($cancelledLine, $this->account);

        // Someone else already occupies the released time on this professional.
        $alreadyBooked = Customer::factory()->create(['name' => 'Already Booked']);
        [$existingBooking] = $this->createBooking($alreadyBooked, $this->service, '10:00:00', 'confirmed');
        $existingAfter = $existingBooking->fresh();
        $before = [
            'date' => $existingAfter->date->toDateString(),
            'time' => $existingAfter->time,
            'status' => $existingAfter->status,
            'specialist_id' => $existingAfter->specialist_id,
        ];

        $waiting = Customer::factory()->create(['name' => 'Waiting Client']);
        $this->createBooking($waiting, $this->service, '11:00:00', 'waiting');

        $snapshot = $this->snapshot();

        $this->assertSame([], $snapshot['recovery']);
        $current = $existingBooking->fresh();
        $this->assertSame($before, [
            'date' => $current->date->toDateString(),
            'time' => $current->time,
            'status' => $current->status,
            'specialist_id' => $current->specialist_id,
        ]);
    }

    public function test_dismissing_recommendation_leaves_slot_available(): void
    {
        $cancelledCustomer = Customer::factory()->create();
        [$cancelledBooking, $cancelledLine] = $this->createBooking($cancelledCustomer, $this->service);
        app(SessionService::class)->cancelSession($cancelledLine, $this->account);

        $waiting = Customer::factory()->create(['name' => 'Waiting Client']);
        [$waitingBooking] = $this->createBooking($waiting, $this->service, '11:00:00', 'waiting');

        $recommendation = $this->snapshot()['recovery'][0];

        $this->withToken($this->token)
            ->withHeaders([
                'X-Provider-Id' => $this->provider->id,
                'X-Location-Id' => $this->location->id,
            ])
            ->postJson('/api/v1/floor/recovery/'.$recommendation['id'].'/dismiss')
            ->assertOk();

        $this->assertSame([], $this->snapshot()['recovery']);
        $this->assertSame('waiting', $waitingBooking->fresh()->status);
        $this->assertNotNull($this->slotFor($this->service));
        $this->assertDatabaseHas('booking_activities', [
            'booking_id' => $cancelledBooking->id,
            'type' => 'recovery_dismissed',
        ]);
    }

    public function test_recovery_actions_require_provider_floor_authorization(): void
    {
        $cancelledCustomer = Customer::factory()->create();
        [$cancelledBooking, $cancelledLine] = $this->createBooking($cancelledCustomer, $this->service);
        app(SessionService::class)->cancelSession($cancelledLine, $this->account);

        $waiting = Customer::factory()->create(['name' => 'Waiting Client']);
        $this->createBooking($waiting, $this->service, '11:00:00', 'waiting');

        $recommendation = $this->snapshot()['recovery'][0];

        $outsider = User::factory()->create(['status' => 'active']);
        $outsiderToken = $outsider->createToken('outsider')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($outsiderToken)
            ->withHeaders([
                'X-Provider-Id' => $this->provider->id,
                'X-Location-Id' => $this->location->id,
            ])
            ->postJson('/api/v1/floor/recovery/'.$recommendation['id'].'/assign')
            ->assertForbidden();

        $this->withToken($outsiderToken)
            ->withHeaders([
                'X-Provider-Id' => $this->provider->id,
                'X-Location-Id' => $this->location->id,
            ])
            ->postJson('/api/v1/floor/recovery/'.$recommendation['id'].'/dismiss')
            ->assertForbidden();
    }
}
