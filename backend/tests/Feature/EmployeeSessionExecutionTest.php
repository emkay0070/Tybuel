<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\BookingService as BookingServiceModel;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PSI-04 Part B — employee service execution.
 *
 * An employee (staff) with an ACTIVE Specialist Assignment must be able to
 * Start / Complete / End-Early their OWN assigned session directly from the
 * Employee Workspace, and every other actor must be rejected:
 *   - a same-provider employee who is not the assigned specialist,
 *   - a user from another tenant.
 *
 * Authorization is derived from the real, currently-active Specialist
 * Assignment (provider + location + specialist + staff) — not from the staff
 * role or `operate_floor` alone.
 */
class EmployeeSessionExecutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Build the canonical employee workspace context.
     *
     * @return array<string, mixed>
     */
    private function buildContext(): array
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create([
            'provider_id' => $provider->id,
            'timezone' => 'UTC',
        ]);
        $specialist = Specialist::factory()->create(['active' => true]);

        $user = User::factory()->create(['status' => 'active']);
        $staff = Staff::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'active' => true,
        ]);
        ProviderUser::factory()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        $assignment = SpecialistAssignment::factory()->create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'staff_id' => $staff->id,
            'status' => 'ACTIVE',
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
            'specialist_id' => $specialist->id,
            'staff_id' => $staff->id,
            'service_id' => $service->id,
            'date' => '2026-12-25',
            'time' => '10:00:00',
            'status' => 'confirmed',
        ]);

        $line = BookingServiceModel::create([
            'booking_id' => $booking->id,
            'service_id' => $service->id,
            'start_time' => Carbon::parse('2026-12-25 10:00:00', 'UTC'),
            'end_time' => Carbon::parse('2026-12-25 10:30:00', 'UTC'),
            'session_status' => 'scheduled',
        ]);

        return compact('provider', 'location', 'specialist', 'user', 'staff', 'assignment', 'booking', 'line');
    }

    private function headers(Provider $provider, Location $location): array
    {
        return [
            'X-Provider-Id' => $provider->id,
            'X-Location-Id' => $location->id,
        ];
    }

    public function test_employee_starts_and_completes_their_own_assigned_session(): void
    {
        $ctx = $this->buildContext();
        $token = $ctx['user']->createToken('employee')->plainTextToken;

        $start = $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson("/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/start");

        $start->assertOk();
        $this->assertSame('in_progress', $start->json('booking_service.session_status'));
        $this->assertNotNull($start->json('booking_service.started_at'));
        $this->assertSame('in_progress', $ctx['booking']->fresh()->status);

        $complete = $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson("/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/complete");

        $complete->assertOk();
        $this->assertSame('completed', $complete->json('booking_service.session_status'));
        $this->assertSame('completed', $ctx['booking']->fresh()->status);
    }

    public function test_end_session_early_requires_a_reason_and_preserves_attribution(): void
    {
        $ctx = $this->buildContext();
        $token = $ctx['user']->createToken('employee')->plainTextToken;

        // Start the session first.
        $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson("/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/start")
            ->assertOk();

        // Missing reason is rejected before any mutation.
        $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson("/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/end-early")
            ->assertStatus(422);

        $this->assertSame('in_progress', $ctx['line']->fresh()->session_status);

        // A valid reason ends the session early.
        $response = $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson(
                "/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/end-early",
                ['reason' => 'Client requested to stop early']
            );

        $response->assertOk();
        $this->assertSame('completed', $response->json('booking_service.session_status'));
        $this->assertNotNull($ctx['line']->fresh()->actual_end_at);

        $this->assertDatabaseHas('booking_activities', [
            'booking_id' => $ctx['booking']->id,
            'type' => 'session_ended_early',
            'description' => 'Client requested to stop early',
        ]);
    }

    public function test_employee_cannot_operate_a_session_they_are_not_assigned_to(): void
    {
        $ctx = $this->buildContext();

        // A second employee at the SAME provider whose Staff record is on the
        // booking, but who is NOT the specialist's assigned staff.
        $otherUser = User::factory()->create(['status' => 'active']);
        $otherStaff = Staff::factory()->create([
            'provider_id' => $ctx['provider']->id,
            'location_id' => $ctx['location']->id,
            'user_id' => $otherUser->id,
            'active' => true,
        ]);
        ProviderUser::factory()->create([
            'user_id' => $otherUser->id,
            'provider_id' => $ctx['provider']->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        // Booking belongs to the other staff, but the Specialist Assignment is
        // still owned by the original staff.
        $ctx['booking']->update(['staff_id' => $otherStaff->id]);

        $token = $otherUser->createToken('other-employee')->plainTextToken;

        $response = $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson("/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/start");

        $response->assertStatus(422);
        $response->assertJson(['message' => 'You are not the assigned specialist for this session.']);

        $this->assertSame('scheduled', $ctx['line']->fresh()->session_status);
        $this->assertSame('confirmed', $ctx['booking']->fresh()->status);
    }

    public function test_cross_tenant_employee_cannot_operate_a_foreign_booking(): void
    {
        $ctx = $this->buildContext();

        // An unrelated user who belongs to a DIFFERENT provider.
        $outsider = User::factory()->create(['status' => 'active']);
        $otherProvider = Provider::factory()->create();
        ProviderUser::factory()->create([
            'user_id' => $outsider->id,
            'provider_id' => $otherProvider->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        $token = $outsider->createToken('outsider')->plainTextToken;

        $response = $this->withToken($token)
            ->withHeaders($this->headers($ctx['provider'], $ctx['location']))
            ->postJson("/api/v1/bookings/{$ctx['booking']->id}/services/{$ctx['line']->id}/start");

        $response->assertStatus(403);
        $response->assertJson(['code' => 'PROVIDER_ACCESS_DENIED']);

        $this->assertSame('scheduled', $ctx['line']->fresh()->session_status);
    }
}
