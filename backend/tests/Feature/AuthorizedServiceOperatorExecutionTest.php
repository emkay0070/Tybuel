<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\FloorController;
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
use App\Services\SessionOccupancyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Session lifecycle execution through the existing floor controller and
 * SessionService. Uses transactions against the configured test database;
 * this class intentionally does not migrate or reset any database.
 */
class AuthorizedServiceOperatorExecutionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['pgsql'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function context(array $lineStates = ['scheduled'], string $bookingStatus = 'confirmed'): array
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create([
            'provider_id' => $provider->id,
            'timezone' => 'UTC',
        ]);
        $specialist = Specialist::factory()->create(['active' => true]);
        $professional = User::factory()->create(['status' => 'active']);
        $staff = Staff::factory()->create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'user_id' => $professional->id,
            'active' => true,
        ]);
        ProviderUser::factory()->create([
            'user_id' => $professional->id,
            'provider_id' => $provider->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);
        SpecialistAssignment::factory()->create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'staff_id' => $staff->id,
            'status' => 'ACTIVE',
        ]);

        $customer = Customer::factory()->create();
        $services = collect($lineStates)->map(fn () => Service::factory()->create([
            'provider_id' => $provider->id,
            'duration' => 30,
        ]));
        $booking = Booking::create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'specialist_id' => $specialist->id,
            'staff_id' => $staff->id,
            'service_id' => $services->first()->id,
            'date' => '2026-12-30',
            'time' => '10:00:00',
            'status' => $bookingStatus,
        ]);

        $lines = $services->values()->map(function (Service $service, int $index) use ($booking, $lineStates) {
            $start = Carbon::parse('2026-12-30 10:00:00', 'UTC')->addMinutes($index * 30);
            $line = BookingServiceModel::create([
                'booking_id' => $booking->id,
                'service_id' => $service->id,
                'start_time' => $start,
                'end_time' => $start->copy()->addMinutes(30),
                'session_status' => $lineStates[$index],
                'started_at' => $lineStates[$index] === 'in_progress' ? Carbon::now()->subMinutes(20) : null,
            ]);

            return $line;
        });

        return compact('provider', 'location', 'specialist', 'professional', 'staff', 'booking', 'lines');
    }

    private function operator(Provider $provider, string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'role' => $role,
            'authority_scope' => 'provider_wide',
        ]);

        return $user;
    }

    private function runFloorAction(array $context, User $actor, string $action, BookingServiceModel $line, array $payload = [])
    {
        $this->actingAs($actor, 'sanctum');
        $request = Request::create('/api/v1/bookings/'.$context['booking']->id.'/services/'.$line->id.'/'.$action, 'POST', $payload);
        $request->setUserResolver(fn () => $actor);
        $request->attributes->set('provider_id', $context['provider']->id);
        $request->attributes->set('location_id', $context['location']->id);

        return app(FloorController::class)->{$action === 'start' ? 'startSession' : ($action === 'complete' ? 'completeSession' : 'endSessionEarly')}(
            $request,
            $context['booking'],
            $line->id,
        );
    }

    public function test_owner_manager_and_receptionist_can_operate_for_the_assigned_professional_without_staff_rows(): void
    {
        foreach (['owner', 'manager', 'receptionist'] as $role) {
            $completionContext = $this->context();
            $operator = $this->operator($completionContext['provider'], $role);
            $this->assertNull(Staff::where('provider_id', $completionContext['provider']->id)->where('user_id', $operator->id)->first());

            $this->assertSame(200, $this->runFloorAction($completionContext, $operator, 'start', $completionContext['lines'][0])->getStatusCode());
            $this->assertSame((string) $operator->id, (string) $completionContext['lines'][0]->fresh()->started_by_actor_id);
            $completed = $this->runFloorAction($completionContext, $operator, 'complete', $completionContext['lines'][0]);
            $this->assertSame(200, $completed->getStatusCode());
            $this->assertSame((string) $operator->id, (string) $completionContext['lines'][0]->fresh()->completed_by_actor_id);
            $this->assertSame($completionContext['specialist']->id, $completionContext['booking']->fresh()->specialist_id);
            $this->assertSame('completed', $completionContext['booking']->fresh()->status);

            $earlyContext = $this->context();
            $earlyOperator = $this->operator($earlyContext['provider'], $role);
            $this->assertSame(200, $this->runFloorAction($earlyContext, $earlyOperator, 'start', $earlyContext['lines'][0])->getStatusCode());
            $ended = $this->runFloorAction($earlyContext, $earlyOperator, 'end-early', $earlyContext['lines'][0], ['reason' => 'Customer requested an early finish']);
            $this->assertSame(200, $ended->getStatusCode());
            $this->assertSame((string) $earlyOperator->id, (string) $earlyContext['lines'][0]->fresh()->completed_by_actor_id);
            $this->assertDatabaseHas('booking_activities', [
                'booking_id' => $earlyContext['booking']->id,
                'type' => 'session_ended_early',
                'actor_id' => (string) $earlyOperator->id,
            ]);
        }
    }

    public function test_assigned_professional_can_start_and_complete_their_own_service(): void
    {
        $context = $this->context();
        $professional = $context['professional'];

        $this->assertSame(200, $this->runFloorAction($context, $professional, 'start', $context['lines'][0])->getStatusCode());
        $response = $this->runFloorAction($context, $professional, 'complete', $context['lines'][0]);

        $this->assertSame(200, $response->getStatusCode());
        $line = $context['lines'][0]->fresh();
        $this->assertSame((string) $professional->id, (string) $line->completed_by_actor_id);
        $this->assertNotNull($line->actual_end_at);
        $this->assertSame($context['specialist']->id, $context['booking']->fresh()->specialist_id);
        $this->assertDatabaseHas('booking_activities', [
            'booking_id' => $context['booking']->id,
            'type' => 'service_session_completed',
            'actor_id' => (string) $professional->id,
        ]);
    }

    public function test_unassigned_employee_cannot_complete_another_professionals_active_service(): void
    {
        $context = $this->context(['in_progress'], 'in_progress');
        $other = User::factory()->create(['status' => 'active']);
        Staff::factory()->create([
            'provider_id' => $context['provider']->id,
            'location_id' => $context['location']->id,
            'user_id' => $other->id,
            'active' => true,
        ]);
        ProviderUser::factory()->create([
            'user_id' => $other->id,
            'provider_id' => $context['provider']->id,
            'role' => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        $response = $this->runFloorAction($context, $other, 'complete', $context['lines'][0]);

        // Booking-level scope hides work that the ordinary employee is not
        // assigned to; the session service then remains protected as well.
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('in_progress', $context['lines'][0]->fresh()->session_status);
        $this->assertNull($context['lines'][0]->fresh()->actual_end_at);
    }

    public function test_multi_service_completion_keeps_parent_active_until_every_line_is_terminal(): void
    {
        $context = $this->context(['scheduled', 'scheduled']);
        $owner = $this->operator($context['provider'], 'owner');
        $receptionist = $this->operator($context['provider'], 'receptionist');
        $first = $context['lines'][0];
        $second = $context['lines'][1];

        $this->assertSame(200, $this->runFloorAction($context, $owner, 'start', $first)->getStatusCode());
        $this->assertSame(200, $this->runFloorAction($context, $owner, 'complete', $first)->getStatusCode());
        $this->assertSame('in_progress', $context['booking']->fresh()->status);
        $this->assertSame('scheduled', $second->fresh()->session_status);

        $this->assertSame(200, $this->runFloorAction($context, $receptionist, 'start', $second)->getStatusCode());
        $complete = $this->runFloorAction($context, $receptionist, 'complete', $second);
        $this->assertSame(200, $complete->getStatusCode());

        $finished = $second->fresh();
        $this->assertSame('completed', $finished->session_status);
        $this->assertNotNull($finished->actual_end_at);
        $this->assertSame($finished->actual_end_at->timestamp, app(SessionOccupancyService::class)->occupancyEnd($finished)->timestamp);
        $this->assertSame('completed', $context['booking']->fresh()->status);
        $this->assertSame((string) $receptionist->id, (string) $finished->completed_by_actor_id);
        $this->assertDatabaseHas('booking_activities', [
            'booking_id' => $context['booking']->id,
            'type' => 'status_changed',
            'actor_id' => (string) $receptionist->id,
        ]);
    }
}
