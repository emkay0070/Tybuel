<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as BookingServiceModel;
use App\Models\Customer;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BookingService as BookingServiceClass;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EW-FINAL — Employee Ownership and Operational Lifecycle Consistency.
 *
 * Focused verification that the single shared ownership mechanism
 * ({@see \App\Services\EmployeeWorkScope}) resolves the same employee work in
 * the booking list/detail, the personal records and the authorized financial
 * records, and that the canonical service lifecycle
 * ({@see \App\Services\SessionService}) is the only way an appointment reaches
 * `in_progress` — with correct human vs automated actor attribution.
 */
class EmployeeOwnershipConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;
    private Location $location;
    private Specialist $specialist;
    private Staff $staff;
    private User $employee;
    private Customer $customer;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));

        $this->provider = Provider::factory()->create();
        $this->location = Location::factory()->create([
            'provider_id' => $this->provider->id,
            'timezone' => 'UTC',
        ]);
        $this->specialist = Specialist::factory()->create(['active' => true]);

        $this->employee = User::factory()->create(['status' => 'active']);
        $this->staff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'user_id' => $this->employee->id,
            'active' => true,
        ]);
        ProviderUser::factory()->create([
            'user_id' => $this->employee->id,
            'provider_id' => $this->provider->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        // The canonical provider-attributed employment link for this workspace.
        SpecialistAssignment::factory()->create([
            'specialist_id' => $this->specialist->id,
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'staff_id' => $this->staff->id,
            'status' => 'ACTIVE',
        ]);

        $this->customer = Customer::factory()->create();
        $this->provider->customers()->attach([
            $this->customer->id => ['id' => (string) \Illuminate\Support\Str::uuid()],
        ]);
        $this->service = Service::factory()->create([
            'provider_id' => $this->provider->id,
            'duration' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A booking attributed by `specialist_id` with a null `staff_id` — the
     * canonical attribution shape of this workspace.
     *
     * @param array<string,mixed> $overrides
     */
    private function makeOwnBooking(array $overrides = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'customer_id' => $this->customer->id,
            'service_id' => $this->service->id,
            'specialist_id' => $this->specialist->id,
            'staff_id' => null,
            'date' => '2026-12-25',
            'time' => '10:00',
            'status' => 'confirmed',
        ], $overrides));
    }

    private function makeLine(Booking $booking, string $sessionStatus = 'scheduled'): BookingServiceModel
    {
        return BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $booking->service_id,
            'start_time' => Carbon::parse('2026-12-25 10:00:00', 'UTC'),
            'end_time' => Carbon::parse('2026-12-25 10:30:00', 'UTC'),
            'session_status' => $sessionStatus,
        ]);
    }

    /** A colleague at the SAME provider who is NOT assigned to the specialist. */
    private function makeColleague(): User
    {
        $user = User::factory()->create(['status' => 'active']);
        Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'user_id' => $user->id,
            'active' => true,
        ]);
        ProviderUser::factory()->create([
            'user_id' => $user->id,
            'provider_id' => $this->provider->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        return $user;
    }

    private function headers(): array
    {
        return [
            'X-Provider-Id' => $this->provider->id,
            'X-Location-Id' => $this->location->id,
        ];
    }

    private function asEmployee(User $user)
    {
        return $this->actingAs($user, 'sanctum')->withHeaders($this->headers());
    }

    // ── 1. Shared employee ownership ────────────────────────────────────────

    public function test_specialist_attributed_employee_owns_booking_with_null_staff_id(): void
    {
        $mine = $this->makeOwnBooking();

        // A colleague's appointment for a DIFFERENT specialist must never surface.
        $otherSpecialist = Specialist::factory()->create(['active' => true]);
        $theirs = $this->makeOwnBooking(['specialist_id' => $otherSpecialist->id]);

        $this->assertNull($mine->staff_id, 'Fixtures must exercise the null staff_id attribution path');

        // Booking list.
        $list = $this->asEmployee($this->employee)->getJson('/api/v1/bookings');
        $list->assertOk();
        $ids = collect($list->json())->pluck('id')->all();
        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($theirs->id, $ids);

        // Booking detail: own resolves, colleague's is not disclosed.
        $this->asEmployee($this->employee)
            ->getJson('/api/v1/bookings/' . $mine->id)
            ->assertOk();
        $this->asEmployee($this->employee)
            ->getJson('/api/v1/bookings/' . $theirs->id)
            ->assertStatus(404);

        // Personal booking records use the SAME scope.
        $records = $this->asEmployee($this->employee)->getJson('/api/v1/records/bookings');
        $records->assertOk();
        $recordIds = array_column($records->json('data'), 'id');
        $this->assertContains($mine->id, $recordIds);
        $this->assertNotContains($theirs->id, $recordIds);

        $this->asEmployee($this->employee)
            ->getJson('/api/v1/records/bookings/' . $mine->id)
            ->assertOk();
        $this->asEmployee($this->employee)
            ->getJson('/api/v1/records/bookings/' . $theirs->id)
            ->assertStatus(404);
    }

    public function test_specialist_attributed_employee_financial_access_is_scoped_not_unrestricted(): void
    {
        $mine = $this->makeOwnBooking(['status' => 'completed']);
        $mineLine = $this->makeLine($mine, 'completed');

        $otherSpecialist = Specialist::factory()->create(['active' => true]);
        $theirs = $this->makeOwnBooking(['specialist_id' => $otherSpecialist->id, 'status' => 'completed']);
        $theirsLine = $this->makeLine($theirs, 'completed');

        $paymentMethod = PaymentMethod::factory()->create(['provider_id' => $this->provider->id]);

        $mineTxn = Transaction::factory()->create([
            'provider_id' => $this->provider->id,
            'booking_id' => $mine->id,
            'customer_id' => $this->customer->id,
            'payment_method_id' => $paymentMethod->id,
            'type' => 'payment',
            'status' => 'completed',
            'currency' => 'UGX',
            'gross_amount' => 30000,
            'paid_at' => now(),
        ]);
        $theirsTxn = Transaction::factory()->create([
            'provider_id' => $this->provider->id,
            'booking_id' => $theirs->id,
            'customer_id' => $this->customer->id,
            'payment_method_id' => $paymentMethod->id,
            'type' => 'payment',
            'status' => 'completed',
            'currency' => 'UGX',
            'gross_amount' => 90000,
            'paid_at' => now(),
        ]);

        // Financial list: own work only.
        $financial = $this->asEmployee($this->employee)->getJson('/api/v1/records/financial');
        $financial->assertOk();
        $txnIds = array_column($financial->json('data'), 'id');
        $this->assertContains($mineTxn->id, $txnIds);
        $this->assertNotContains($theirsTxn->id, $txnIds);

        // Direct financial detail — appointment ownership does NOT grant
        // unrestricted financial access.
        $this->asEmployee($this->employee)
            ->getJson('/api/v1/records/financial/' . $mineTxn->id)
            ->assertOk();
        $this->asEmployee($this->employee)
            ->getJson('/api/v1/records/financial/' . $theirsTxn->id)
            ->assertStatus(404);

        // The unified feed must not leak the colleague's booking/movement either.
        $feedIds = array_column(
            $this->asEmployee($this->employee)->getJson('/api/v1/records')->json('data'),
            'id'
        );
        $this->assertNotContains($theirsTxn->id, $feedIds);
        $this->assertNotContains($theirs->id, $feedIds);

        // A workspace-wide owner retains full provider visibility.
        $owner = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->owner()->create([
            'user_id' => $owner->id,
            'provider_id' => $this->provider->id,
        ]);
        $ownerFinancial = array_column(
            $this->actingAs($owner, 'sanctum')
                ->withHeaders(['X-Provider-Id' => $this->provider->id])
                ->getJson('/api/v1/records/financial')
                ->json('data'),
            'id'
        );
        $this->assertContains($theirsTxn->id, $ownerFinancial);

        // Sanity: the service lines exist but are irrelevant to ownership.
        $this->assertSame('completed', $mineLine->fresh()->session_status);
        $this->assertSame('completed', $theirsLine->fresh()->session_status);
    }

    public function test_colleague_and_cross_tenant_isolation(): void
    {
        $mine = $this->makeOwnBooking();

        // Colleague at the same provider: cannot see the appointment.
        $colleague = $this->makeColleague();
        $colleagueList = $this->asEmployee($colleague)->getJson('/api/v1/bookings');
        $colleagueList->assertOk();
        $this->assertNotContains($mine->id, collect($colleagueList->json())->pluck('id')->all());
        $this->asEmployee($colleague)
            ->getJson('/api/v1/bookings/' . $mine->id)
            ->assertStatus(404);

        // Cross-tenant: a user from a different provider is denied entirely.
        $outsider = User::factory()->create(['status' => 'active']);
        $otherProvider = Provider::factory()->create();
        ProviderUser::factory()->create([
            'user_id' => $outsider->id,
            'provider_id' => $otherProvider->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        $denied = $this->actingAs($outsider, 'sanctum')
            ->withHeaders($this->headers())
            ->getJson('/api/v1/bookings/' . $mine->id);
        $this->assertContains($denied->status(), [403, 404]);

        $recordsDenied = $this->actingAs($outsider, 'sanctum')
            ->withHeaders($this->headers())
            ->getJson('/api/v1/records/bookings/' . $mine->id);
        $this->assertContains($recordsDenied->status(), [403, 404]);
    }

    public function test_multi_service_appointment_visibility_is_not_execution_authorization(): void
    {
        // A multi-service appointment attributed to the employee's specialist.
        $booking = $this->makeOwnBooking();
        $first = $this->makeLine($booking);
        $second = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $booking->service_id,
            'start_time' => Carbon::parse('2026-12-25 10:30:00', 'UTC'),
            'end_time' => Carbon::parse('2026-12-25 11:00:00', 'UTC'),
            'session_status' => 'scheduled',
        ]);

        // The owner of the appointment can see it and may execute its lines.
        $this->asEmployee($this->employee)
            ->getJson('/api/v1/bookings/' . $booking->id)
            ->assertOk();
        $this->asEmployee($this->employee)
            ->postJson("/api/v1/bookings/{$booking->id}/services/{$first->id}/start")
            ->assertOk();
        $this->assertSame('in_progress', $first->fresh()->session_status);

        // A colleague is not even shown the appointment, and — even holding the
        // service-line id — is denied execution of the individual service.
        $colleague = $this->makeColleague();
        $this->assertNotContains(
            $booking->id,
            collect($this->asEmployee($colleague)->getJson('/api/v1/bookings')->json())->pluck('id')->all()
        );

        $denied = $this->asEmployee($colleague)
            ->postJson("/api/v1/bookings/{$booking->id}/services/{$second->id}/start");
        $this->assertSame(404, $denied->status());
        $this->assertSame('scheduled', $second->fresh()->session_status);
    }

    // ── 2. Canonical service lifecycle ──────────────────────────────────────

    public function test_generic_status_update_routes_service_start_through_session_service(): void
    {
        $booking = $this->makeOwnBooking();
        $line = $this->makeLine($booking);

        $response = $this->asEmployee($this->employee)
            ->patchJson('/api/v1/bookings/' . $booking->id, ['status' => 'in_progress']);

        $response->assertOk();

        // The appointment only reached in_progress because a real session began.
        $line->refresh();
        $this->assertSame('in_progress', $line->session_status);
        $this->assertNotNull($line->started_at, 'A service session must have been started, not fabricated');
        $this->assertSame('in_progress', $booking->fresh()->status);

        // The human actor is attributed, never the system.
        $activity = BookingActivity::where('booking_id', $booking->id)
            ->where('type', 'status_changed')
            ->sole();
        $this->assertSame('staff', $activity->actor_type);
        $this->assertSame((string) $this->employee->id, (string) $activity->actor_id);
    }

    public function test_generic_status_update_rejected_when_no_eligible_service_line(): void
    {
        // An appointment with no scheduled service line to start.
        $booking = $this->makeOwnBooking();
        $this->makeLine($booking, 'cancelled');

        $response = $this->asEmployee($this->employee)
            ->patchJson('/api/v1/bookings/' . $booking->id, ['status' => 'in_progress']);

        $response->assertStatus(422);
        $this->assertNotEmpty($response->json('errors.session'));

        // No fabricated start and no inconsistent state was created.
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertSame(0, BookingActivity::where('booking_id', $booking->id)
            ->where('type', 'status_changed')->count());
    }

    public function test_generic_duplicate_start_cannot_start_a_second_session(): void
    {
        $booking = $this->makeOwnBooking();
        $line = $this->makeLine($booking);

        $this->asEmployee($this->employee)
            ->patchJson('/api/v1/bookings/' . $booking->id, ['status' => 'in_progress'])
            ->assertOk();

        $originalStart = $line->fresh()->started_at;
        $this->assertNotNull($originalStart);

        // Re-issuing the generic transition is a no-op for the already-recorded
        // session: it cannot fabricate a second start or rewrite the timestamp.
        $this->asEmployee($this->employee)
            ->patchJson('/api/v1/bookings/' . $booking->id, ['status' => 'in_progress'])
            ->assertOk();

        $this->assertSame($originalStart->toDateTimeString(), $line->fresh()->started_at->toDateTimeString());
        $this->assertSame('in_progress', $booking->fresh()->status);
        $this->assertSame(1, BookingActivity::where('booking_id', $booking->id)
            ->where('type', 'status_changed')->count());
    }

    public function test_existing_inconsistent_in_progress_appointment_can_be_recovered(): void
    {
        // Simulate a legacy appointment left in_progress without a started
        // session (the recovery guard must still allow the real start).
        $booking = $this->makeOwnBooking(['status' => 'in_progress']);
        $line = $this->makeLine($booking);

        $response = $this->asEmployee($this->employee)
            ->postJson("/api/v1/bookings/{$booking->id}/services/{$line->id}/start");

        $response->assertOk();
        $this->assertSame('in_progress', $line->fresh()->session_status);
        $this->assertNotNull($line->fresh()->started_at);
        $this->assertSame('in_progress', $booking->fresh()->status);
    }

    // ── 3. Audit attribution ────────────────────────────────────────────────

    public function test_human_and_automated_transitions_record_correct_actor_attribution(): void
    {
        // Human action through the authenticated booking update path.
        $humanBooking = $this->makeOwnBooking();
        $this->asEmployee($this->employee)
            ->patchJson('/api/v1/bookings/' . $humanBooking->id, ['status' => 'arrived'])
            ->assertOk();

        $human = BookingActivity::where('booking_id', $humanBooking->id)
            ->where('type', 'status_changed')
            ->sole();
        $this->assertSame('staff', $human->actor_type);
        $this->assertSame((string) $this->employee->id, (string) $human->actor_id);

        // Automated transition (no authenticated actor) keeps system attribution.
        $automatedBooking = $this->makeOwnBooking();
        app(BookingServiceClass::class)->transitionStatus($automatedBooking, 'cancelled');

        $automated = BookingActivity::where('booking_id', $automatedBooking->id)
            ->where('type', 'status_changed')
            ->sole();
        $this->assertSame('system', $automated->actor_type);
        $this->assertNull($automated->actor_id);
    }
}
