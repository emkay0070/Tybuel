<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Booking;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\ProviderUserLocation;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ProviderUserAuthorityService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class FrontDeskOperationalAuthorityTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['pgsql'];

    private function workspace(string $role = 'receptionist', string $scope = 'provider_wide'): array
    {
        $provider = Provider::factory()->create();
        $location = Location::factory()->create(['provider_id' => $provider->id, 'is_primary' => true]);
        $user = User::factory()->create(['status' => 'active']);
        $membership = ProviderUser::factory()->create([
            'user_id' => $user->id,
            'provider_id' => $provider->id,
            'role' => $role,
            'authority_scope' => $scope,
        ]);

        return compact('provider', 'location', 'user', 'membership');
    }

    private function api(array $workspace)
    {
        return $this->withToken($workspace['user']->createToken('fd-authority-test')->plainTextToken)
            ->withHeaders([
                'X-Provider-Id' => $workspace['provider']->id,
                'X-Location-Id' => $workspace['location']->id,
            ]);
    }

    public function test_authority_matrix_separates_front_desk_operations_from_finance_and_configuration(): void
    {
        $frontDesk = $this->workspace();
        $owner = $this->workspace('owner');
        $authority = app(ProviderUserAuthorityService::class);

        foreach (['manage_bookings', 'operate_floor', 'view_operational_team', 'assign_professional', 'record_booking_payment', 'view_payment_receipts'] as $capability) {
            $this->assertTrue($authority->canPerformAction($frontDesk['membership'], $capability), $capability);
        }
        foreach (['refund_booking_payment', 'manage_payment_methods', 'view_financial_reports', 'manage_financial_records', 'manage_staff'] as $capability) {
            $this->assertFalse($authority->canPerformAction($frontDesk['membership'], $capability), $capability);
        }
        $this->assertTrue($authority->canPerformAction($owner['membership'], 'refund_booking_payment'));
        $this->assertTrue($authority->canPerformAction($owner['membership'], 'view_financial_reports'));
        $this->assertTrue($authority->canPerformAction($owner['membership'], 'manage_payment_methods'));
    }

    public function test_receptionist_can_record_a_payment_for_their_location(): void
    {
        $workspace = $this->workspace();

        $this->api($workspace)->postJson('/api/v1/payments/salon/manual', [
            'location_id' => $workspace['location']->id,
            'amount' => 25000,
            'payment_method' => 'cash',
        ])->assertCreated()->assertJsonPath('success', true);

        $this->assertDatabaseHas('transactions', [
            'provider_id' => $workspace['provider']->id,
            'type' => 'payment',
            'status' => 'completed',
        ]);
    }

    public function test_receptionist_cannot_refund_or_administer_payment_methods(): void
    {
        $workspace = $this->workspace();
        $method = PaymentMethod::factory()->forProvider($workspace['provider'])->cash()->create();
        $transaction = Transaction::create([
            'provider_id' => $workspace['provider']->id,
            'payment_method_id' => $method->id,
            'type' => 'payment',
            'status' => 'completed',
            'gross_amount' => 5000,
            'gateway_fee' => 0,
            'platform_fee' => 0,
            'tax_amount' => 0,
            'net_amount' => 5000,
            'currency' => 'UGX',
            'internal_reference' => 'FD-REFUND-' . uniqid(),
            'provider_reference' => 'FD-REF-' . uniqid(),
            'paid_at' => now(),
            'metadata' => ['location_id' => $workspace['location']->id],
        ]);

        $this->api($workspace)->postJson('/api/v1/payments/salon/refund', [
            'transaction_id' => $transaction->id,
            'amount' => 1000,
        ])->assertForbidden();
        $this->api($workspace)->postJson('/api/v1/payment-methods', [
            'provider' => 'cash', 'type' => 'cash', 'display_name' => 'Till cash',
        ])->assertForbidden();
        $this->api($workspace)->putJson('/api/v1/payment-methods/' . $method->id, [
            'display_name' => 'Changed',
        ])->assertForbidden();
        $this->api($workspace)->deleteJson('/api/v1/payment-methods/' . $method->id)->assertForbidden();
        $this->api($workspace)->postJson('/api/v1/payment-methods/' . $method->id . '/verify-credentials', [
            'merchant_id' => 'merchant', 'api_key' => 'opaque-test-value',
        ])->assertForbidden();

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'status' => 'completed']);
        $this->assertDatabaseHas('payment_methods', ['id' => $method->id, 'is_active' => true]);
    }

    public function test_payment_method_operational_response_never_includes_merchant_secrets(): void
    {
        $owner = $this->workspace('owner');
        $method = PaymentMethod::factory()->forProvider($owner['provider'])->create([
            'api_key' => 'test-secret-key',
            'api_secret' => 'test-secret-value',
            'api_subscription_key' => 'test-subscription-secret',
            'webhook_secret' => 'test-webhook-secret',
        ]);

        $response = $this->api($owner)->getJson('/api/v1/payment-methods')->assertOk();
        $body = $response->getContent();
        foreach (['test-secret-key', 'test-secret-value', 'test-subscription-secret', 'test-webhook-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame((string) $method->id, (string) $response->json('0.id'));
    }

    public function test_receptionist_roster_path_is_available_while_compensation_team_endpoint_is_restricted(): void
    {
        $frontDesk = $this->workspace();
        $owner = $this->workspace('owner');
        Staff::factory()->create([
            'provider_id' => $frontDesk['provider']->id,
            'location_id' => $frontDesk['location']->id,
            'name' => 'Roster Professional',
            'active' => true,
        ]);
        $paymentMethod = PaymentMethod::factory()->forProvider($frontDesk['provider'])->cash()->create();
        Transaction::create([
            'provider_id' => $frontDesk['provider']->id,
            'payment_method_id' => $paymentMethod->id,
            'type' => 'payment',
            'status' => 'completed',
            'gross_amount' => 15000,
            'gateway_fee' => 0,
            'platform_fee' => 0,
            'tax_amount' => 0,
            'net_amount' => 15000,
            'currency' => 'UGX',
            'internal_reference' => 'FD-RECORD-' . uniqid(),
            'provider_reference' => 'FD-RECORD-REF-' . uniqid(),
            'paid_at' => now(),
            'metadata' => ['location_id' => $frontDesk['location']->id],
        ]);

        $directory = $this->api($frontDesk)->getJson('/api/v1/staff?directory=1')->assertOk();
        $directoryBody = $directory->getContent();
        $this->assertStringContainsString('Roster Professional', $directoryBody);
        foreach (['compensation', 'payable', 'salary', 'commission'] as $privateField) {
            $this->assertStringNotContainsString('"' . $privateField . '"', $directoryBody);
        }
        $this->api($frontDesk)->getJson('/api/v1/records/financial')->assertForbidden();
        $feed = $this->api($frontDesk)->getJson('/api/v1/records')->assertOk();
        $this->assertNotContains('financial', collect($feed->json('data'))->pluck('record_type')->all());
        $this->api($frontDesk)->getJson('/api/v1/providers/' . $frontDesk['provider']->id . '/team')->assertForbidden();

        $this->api($owner)->getJson('/api/v1/providers/' . $owner['provider']->id . '/team')
            ->assertOk()
            ->assertJsonStructure(['provider_id', 'team', 'total']);
    }

    public function test_location_scoped_receptionist_cannot_operate_another_location(): void
    {
        $workspace = $this->workspace('receptionist', 'location_scoped');
        $otherLocation = Location::factory()->create(['provider_id' => $workspace['provider']->id]);

        ProviderUserLocation::create([
            'provider_user_id' => $workspace['membership']->id,
            'location_id' => $workspace['location']->id,
        ]);

        $this->withToken($workspace['user']->createToken('fd-scope-test')->plainTextToken)
            ->withHeaders(['X-Provider-Id' => $workspace['provider']->id, 'X-Location-Id' => $otherLocation->id])
            ->postJson('/api/v1/payments/salon/manual', [
                'location_id' => $otherLocation->id,
                'amount' => 12000,
                'payment_method' => 'cash',
            ])->assertForbidden();
    }

    public function test_employee_floor_queue_and_pulse_are_limited_to_owned_work(): void
    {
        $workspace = $this->workspace('staff');
        $employeeStaff = Staff::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'user_id' => $workspace['user']->id,
            'active' => true,
        ]);
        $employeeProfessional = Specialist::factory()->create(['active' => true]);
        SpecialistAssignment::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'staff_id' => $employeeStaff->id,
            'specialist_id' => $employeeProfessional->id,
            'status' => 'ACTIVE',
        ]);

        $otherStaff = Staff::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'active' => true,
        ]);
        $otherProfessional = Specialist::factory()->create(['active' => true]);
        SpecialistAssignment::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'staff_id' => $otherStaff->id,
            'specialist_id' => $otherProfessional->id,
            'status' => 'ACTIVE',
        ]);

        $service = Service::factory()->create(['provider_id' => $workspace['provider']->id]);
        $mine = Booking::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'specialist_id' => $employeeProfessional->id,
            'service_id' => $service->id,
            'status' => 'arrived',
            'date' => now()->toDateString(),
        ]);
        $theirs = Booking::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'specialist_id' => $otherProfessional->id,
            'service_id' => $service->id,
            'status' => 'arrived',
            'date' => now()->toDateString(),
        ]);

        $queue = $this->api($workspace)->getJson('/api/v1/floor/queue')->assertOk();
        $queueIds = collect($queue->json('queue'))->pluck('id')->all();
        $this->assertContains($mine->id, $queueIds);
        $this->assertNotContains($theirs->id, $queueIds);

        $pulse = $this->api($workspace)->getJson('/api/v1/pulse')->assertOk();
        $this->assertStringNotContainsString((string) $theirs->id, $pulse->getContent());
    }

    public function test_receptionist_assignment_rejects_a_professional_without_an_active_provider_location_assignment(): void
    {
        $workspace = $this->workspace();
        $current = Specialist::factory()->create(['active' => true]);
        $ineligible = Specialist::factory()->create(['active' => true]);
        SpecialistAssignment::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'specialist_id' => $current->id,
            'status' => 'ACTIVE',
        ]);
        $booking = Booking::factory()->create([
            'provider_id' => $workspace['provider']->id,
            'location_id' => $workspace['location']->id,
            'specialist_id' => $current->id,
            'date' => now()->addDay()->toDateString(),
            'status' => 'confirmed',
        ]);

        $this->api($workspace)->putJson('/api/v1/bookings/' . $booking->id, [
            'specialist_id' => $ineligible->id,
        ])->assertUnprocessable();

        $this->assertSame($current->id, $booking->fresh()->specialist_id);
    }
}
