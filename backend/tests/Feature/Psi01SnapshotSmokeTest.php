<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingService;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Provider;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TEMPORARY PSI-01 smoke test — verifies the additive Floor Snapshot payload:
 *   - session identity/status/started_at on queue rows
 *   - session:null for between-service appointments
 *   - top-level specialists[] floor_state entries
 *   - BookingResource.arrived_at/waiting_since/sessions
 */
class Psi01SnapshotSmokeTest extends TestCase
{
    use RefreshDatabase;

    private \App\Models\User $ownerUser;
    private Provider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = Provider::factory()->create();
        $this->ownerUser = User::factory()->create(['status' => 'active']);
        \App\Models\ProviderUser::factory()->create([
            'user_id' => $this->ownerUser->id,
            'provider_id' => $this->provider->id,
            'role' => 'owner',
            'authority_scope' => 'provider_wide',
        ]);
    }

    private function makeBooking(string $status, array $lineStates): Booking
    {
        $provider = $this->provider;
        $location = Location::where('provider_id', $provider->id)->first()
            ?? Location::factory()->create(['provider_id' => $provider->id]);
        $specialist = Specialist::factory()->create();
        SpecialistAssignment::factory()->create([
            'specialist_id' => $specialist->id,
            'provider_id' => $provider->id,
            'location_id' => $location->id,
        ]);
        $service = Service::factory()->create(['provider_id' => $provider->id, 'duration' => 30, 'price' => 50000]);
        $customer = Customer::factory()->create();

        $booking = Booking::create([
            'provider_id' => $provider->id,
            'location_id' => $location->id,
            'specialist_id' => $specialist->id,
            'service_id' => $service->id,
            'customer_id' => $customer->id,
            'date' => now()->toDateString(),
            'time' => '10:00:00',
            'status' => $status,
            'arrived_at' => $status === 'arrived' || $status === 'waiting' || $status === 'in_progress' ? now()->subMinutes(10) : null,
            'waiting_since' => $status === 'waiting' ? now()->subMinutes(5) : null,
        ]);

        foreach ($lineStates as $i => $state) {
            BookingService::create([
                'booking_id' => $booking->id,
                'service_id' => $service->id,
                'start_time' => sprintf('%02d:%02d:00', 10 + $i, 0),
                'end_time' => sprintf('%02d:%02d:00', 10 + $i, 30),
                'session_status' => $state['status'],
                'started_at' => $state['started_at'] ?? null,
                'actual_end_at' => $state['actual_end_at'] ?? null,
            ]);
        }

        return $booking;
    }

    public function test_snapshot_exposes_session_identity_and_specialist_floor_state(): void
    {
        // Active session (started 12 min ago)
        $active = $this->makeBooking('in_progress', [
            ['status' => 'in_progress', 'started_at' => now()->subMinutes(12)],
            ['status' => 'scheduled'],
        ]);
        // Between-service commitment: parent in_progress but NO line running
        $between = $this->makeBooking('in_progress', [
            ['status' => 'completed', 'started_at' => now()->subHours(1), 'actual_end_at' => now()->subMinutes(40)],
            ['status' => 'scheduled'],
        ]);
        // Waiting row
        $this->makeBooking('waiting', [['status' => 'scheduled']]);

        $token = $this->ownerUser->createToken('psi01')->plainTextToken;
        $resp = $this->withToken($token)
            ->withHeaders(['X-Provider-Id' => $this->provider->id])
            ->getJson('/api/v1/floor/snapshot');
        $resp->assertOk();

        $payload = $resp->json();

        // Structure: snapshot buckets + counts + additive specialists[]
        $this->assertArrayHasKey('snapshot', $payload);
        $this->assertArrayHasKey('counts', $payload);
        $this->assertArrayHasKey('specialists', $payload);
        $this->assertNotEmpty($payload['specialists']);
        foreach ($payload['specialists'] as $s) {
            $this->assertArrayHasKey('id', $s);
            $this->assertArrayHasKey('floor_state', $s);
            $this->assertContains($s['floor_state']['status'], ['BUSY', 'ON_BREAK', 'AVAILABLE']);
        }

        // in_progress bucket carries real session identity/status/started_at
        $liveRows = collect($payload['snapshot']['in_progress']);
        $this->assertSame(2, $liveRows->count());

        $withSession = $liveRows->first(fn ($r) => $r['id'] === $active->id);
        $this->assertNotNull($withSession);
        $this->assertNotNull($withSession['session']);
        $this->assertSame('in_progress', $withSession['session']['status']);
        $this->assertNotNull($withSession['session']['started_at']);
        $this->assertIsInt($withSession['session']['elapsed_min']);
        $this->assertGreaterThanOrEqual(11, $withSession['session']['elapsed_min']);

        // Between-service row: session must be null (not faked)
        $betweenRow = $liveRows->first(fn ($r) => $r['id'] === $between->id);
        $this->assertNotNull($betweenRow);
        $this->assertNull($betweenRow['session']);

        // Queue rows expose actionable line + real persisted timestamps
        $waitingRow = collect($payload['snapshot']['waiting'])->first();
        $this->assertNotNull($waitingRow);
        $this->assertNotNull($waitingRow['booking_service_id']);
        $this->assertNotNull($waitingRow['arrived_at']);
        $this->assertNotNull($waitingRow['waiting_since']);

        // The specialist with an active session reports BUSY floor state
        $busy = collect($payload['specialists'])->first(
            fn ($s) => $s['floor_state']['status'] === 'BUSY'
        );
        $this->assertNotNull($busy);
    }

    public function test_booking_resource_exposes_arrived_waiting_and_sessions(): void
    {
        $booking = $this->makeBooking('in_progress', [
            ['status' => 'completed', 'started_at' => now()->subHours(1), 'actual_end_at' => now()->subMinutes(40)],
            ['status' => 'in_progress', 'started_at' => now()->subMinutes(12)],
        ]);

        $resource = (new \App\Http\Resources\BookingResource($booking->load(['bookingServices.service', 'service', 'customer'])))
            ->resolve(request());

        $this->assertNotNull($resource['arrived_at']);
        $this->assertArrayHasKey('waiting_since', $resource);
        $this->assertArrayHasKey('sessions', $resource);
        $this->assertCount(2, $resource['sessions']);
        $this->assertSame('completed', $resource['sessions'][0]['status']);
        $this->assertNotNull($resource['sessions'][0]['started_at']);
        $this->assertNotNull($resource['sessions'][0]['actual_end_at']);
        $this->assertSame('in_progress', $resource['sessions'][1]['status']);
        $this->assertNotNull($resource['sessions'][1]['started_at']);
        // Backward compatibility: service_sessions still present for multi-service
        $this->assertArrayHasKey('service_sessions', $resource);
    }
}
