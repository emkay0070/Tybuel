<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingActivity;
use App\Models\Customer;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\ProviderUserLocation;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * BRX — Business Records Experience.
 *
 * Proves the aggregation endpoints (a) execute against the real schema,
 * (b) surface terminal lifecycle outcomes, (c) reassemble a full record, and
 * (d) never broaden access: provider, location and own-staff scoping are all
 * enforced server-side, mirroring the source endpoints they aggregate.
 */
class RecordsExperienceTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;
    private Location $location;
    private User $owner;
    private Customer $customer;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = Provider::factory()->create();
        $this->location = Location::factory()->primary()->create(['provider_id' => $this->provider->id]);

        $this->owner = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->owner()->create([
            'user_id' => $this->owner->id,
            'provider_id' => $this->provider->id,
        ]);

        $this->customer = Customer::factory()->create();
        $this->provider->customers()->attach([
            $this->customer->id => ['id' => (string) Str::uuid()],
        ]);

        $this->service = Service::factory()->create(['provider_id' => $this->provider->id]);
    }

    /** @param array<string,mixed> $overrides */
    private function makeBooking(array $overrides = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'customer_id' => $this->customer->id,
            'service_id' => $this->service->id,
            'status' => 'completed',
            'date' => '2026-12-01',
            'time' => '10:00',
        ], $overrides));
    }

    private function asOwner()
    {
        return $this->actingAs($this->owner, 'sanctum')
            ->withHeaders(['X-Provider-Id' => $this->provider->id]);
    }

    public function test_booking_records_include_all_terminal_outcomes(): void
    {
        $completed = $this->makeBooking(['status' => 'completed']);
        $noShow = $this->makeBooking(['status' => 'no_show', 'date' => '2026-11-01']);
        $cancelled = $this->makeBooking(['status' => 'cancelled', 'date' => '2026-11-02']);

        $response = $this->asOwner()->getJson('/api/v1/records/bookings');

        $response->assertStatus(200);
        $ids = array_column($response->json('data'), 'id');

        $this->assertContains($completed->id, $ids);
        $this->assertContains($noShow->id, $ids);
        $this->assertContains($cancelled->id, $ids);
    }

    public function test_full_booking_record_exposes_lifecycle_and_financial_position(): void
    {
        $booking = $this->makeBooking([
            'status' => 'completed',
            'payment_status' => 'paid',
            'payment_snapshot' => ['currency' => 'UGX', 'totalAmount' => 50000],
        ]);

        BookingActivity::create([
            'booking_id' => $booking->id,
            'type' => 'booking_created',
            'title' => 'Booking created',
            'actor_type' => 'customer',
        ]);

        Transaction::factory()->create([
            'provider_id' => $this->provider->id,
            'booking_id' => $booking->id,
            'customer_id' => $this->customer->id,
            'payment_method_id' => PaymentMethod::factory()->create(['provider_id' => $this->provider->id])->id,
            'type' => 'payment',
            'status' => 'completed',
            'currency' => 'UGX',
            'gross_amount' => 50000,
            'net_amount' => 48500,
            'gateway_fee' => 1500,
            'paid_at' => now(),
        ]);

        $response = $this->asOwner()->getJson('/api/v1/records/bookings/' . $booking->id);

        $response->assertStatus(200);
        $response->assertJsonPath('record_type', 'booking');
        $response->assertJsonPath('id', $booking->id);
        $response->assertJsonStructure([
            'overview',
            'reservation',
            'service_execution',
            'delivery',
            'timeline',
            'financial',
            'documents',
            'actions',
        ]);

        $this->assertNotEmpty($response->json('timeline'));
        $this->assertSame('booking_created', $response->json('timeline.0.type'));
        $this->assertSame($booking->id, $response->json('financial.transactions.0.booking_id'));
    }

    public function test_unified_feed_returns_mixed_record_types(): void
    {
        $booking = $this->makeBooking(['status' => 'completed']);

        Transaction::factory()->create([
            'provider_id' => $this->provider->id,
            'booking_id' => $booking->id,
            'customer_id' => $this->customer->id,
            'payment_method_id' => PaymentMethod::factory()->create(['provider_id' => $this->provider->id])->id,
            'type' => 'payment',
            'status' => 'completed',
            'currency' => 'UGX',
            'paid_at' => now(),
        ]);

        $response = $this->asOwner()->getJson('/api/v1/records');

        $response->assertStatus(200);
        $types = array_values(array_unique(array_column($response->json('data'), 'record_type')));
        sort($types);

        $this->assertContains('booking', $types);
        $this->assertContains('financial', $types);
    }

    public function test_typed_lists_return_shared_record_row_shape(): void
    {
        // Regression: the typed list endpoints must project rows into the same
        // {record_type,title,subtitle,status,occurred_at,amount,currency} shape
        // the unified feed and the shared record list component rely on.
        $booking = $this->makeBooking(['status' => 'completed']);

        Transaction::factory()->create([
            'provider_id' => $this->provider->id,
            'booking_id' => $booking->id,
            'customer_id' => $this->customer->id,
            'payment_method_id' => PaymentMethod::factory()->create(['provider_id' => $this->provider->id])->id,
            'type' => 'payment',
            'status' => 'completed',
            'currency' => 'UGX',
            'gross_amount' => 50000,
            'paid_at' => now(),
        ]);

        $bookings = $this->asOwner()->getJson('/api/v1/records/bookings');
        $bookings->assertStatus(200);
        $bookingRow = $bookings->json('data.0');
        $this->assertSame('booking', $bookingRow['record_type']);
        $this->assertNotEmpty($bookingRow['title']);
        $this->assertNotNull($bookingRow['occurred_at']);

        $financial = $this->asOwner()->getJson('/api/v1/records/financial');
        $financial->assertStatus(200);
        $financialRow = $financial->json('data.0');
        $this->assertSame('financial', $financialRow['record_type']);
        $this->assertNotNull($financialRow['status']);
        $this->assertNotNull($financialRow['occurred_at']);
    }

    public function test_cross_provider_record_is_not_readable(): void
    {
        $otherProvider = Provider::factory()->create();
        $foreign = Booking::factory()->create(['provider_id' => $otherProvider->id]);

        $this->asOwner()
            ->getJson('/api/v1/records/bookings/' . $foreign->id)
            ->assertStatus(404);
    }

    public function test_ordinary_employee_sees_only_their_own_records(): void
    {
        $employeeUser = User::factory()->create(['status' => 'active']);
        $employeeProviderUser = ProviderUser::factory()->create([
            'user_id' => $employeeUser->id,
            'provider_id' => $this->provider->id,
            'role' => 'employee',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $employeeProviderUser->id,
            'location_id' => $this->location->id,
        ]);

        $mineStaff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'user_id' => $employeeUser->id,
        ]);
        $colleagueStaff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
        ]);

        $mine = $this->makeBooking(['staff_id' => $mineStaff->id, 'status' => 'completed']);
        $theirs = $this->makeBooking(['staff_id' => $colleagueStaff->id, 'status' => 'completed']);

        $list = $this->actingAs($employeeUser, 'sanctum')
            ->withHeaders(['X-Provider-Id' => $this->provider->id])
            ->getJson('/api/v1/records/bookings');

        $list->assertStatus(200);
        $ids = array_column($list->json('data'), 'id');
        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($theirs->id, $ids);

        $this->actingAs($employeeUser, 'sanctum')
            ->withHeaders(['X-Provider-Id' => $this->provider->id])
            ->getJson('/api/v1/records/bookings/' . $theirs->id)
            ->assertStatus(404);
    }

    public function test_ordinary_employee_financial_records_are_scoped_to_their_own_bookings(): void
    {
        $employeeUser = User::factory()->create(['status' => 'active']);
        $employeeProviderUser = ProviderUser::factory()->create([
            'user_id' => $employeeUser->id,
            'provider_id' => $this->provider->id,
            'role' => 'employee',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $employeeProviderUser->id,
            'location_id' => $this->location->id,
        ]);

        $mineStaff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
            'user_id' => $employeeUser->id,
        ]);
        $colleagueStaff = Staff::factory()->create([
            'provider_id' => $this->provider->id,
            'location_id' => $this->location->id,
        ]);

        $mine = $this->makeBooking(['staff_id' => $mineStaff->id, 'status' => 'completed']);
        $theirs = $this->makeBooking(['staff_id' => $colleagueStaff->id, 'status' => 'completed']);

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

        // A workspace-wide role still sees the whole provider's movements.
        $ownerFinancial = array_column($this->asOwner()->getJson('/api/v1/records/financial')->json('data'), 'id');
        $this->assertContains($mineTxn->id, $ownerFinancial);
        $this->assertContains($theirsTxn->id, $ownerFinancial);

        // An ordinary employee only sees movements attached to their own work.
        $employeeFinancial = $this->actingAs($employeeUser, 'sanctum')
            ->withHeaders(['X-Provider-Id' => $this->provider->id])
            ->getJson('/api/v1/records/financial');
        $employeeFinancial->assertStatus(200);
        $employeeIds = array_column($employeeFinancial->json('data'), 'id');
        $this->assertContains($mineTxn->id, $employeeIds);
        $this->assertNotContains($theirsTxn->id, $employeeIds);

        // The unified feed must not leak a colleague's booking or movement.
        $feedIds = array_column(
            $this->actingAs($employeeUser, 'sanctum')
                ->withHeaders(['X-Provider-Id' => $this->provider->id])
                ->getJson('/api/v1/records')
                ->json('data'),
            'id'
        );
        $this->assertNotContains($theirsTxn->id, $feedIds);
        $this->assertNotContains($theirs->id, $feedIds);

        // Direct detail endpoints enforce the SAME own-staff restriction as the
        // lists — a known colleague record id must not disclose anything.
        $this->actingAs($employeeUser, 'sanctum')
            ->withHeaders(['X-Provider-Id' => $this->provider->id])
            ->getJson('/api/v1/records/financial/' . $mineTxn->id)
            ->assertStatus(200);
        $this->actingAs($employeeUser, 'sanctum')
            ->withHeaders(['X-Provider-Id' => $this->provider->id])
            ->getJson('/api/v1/records/financial/' . $theirsTxn->id)
            ->assertStatus(404);

        // Workspace-wide roles keep full detail access.
        $this->asOwner()
            ->getJson('/api/v1/records/financial/' . $theirsTxn->id)
            ->assertStatus(200);
    }
}
