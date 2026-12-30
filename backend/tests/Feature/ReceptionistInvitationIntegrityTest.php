<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\Location;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\SpecialistAssignment;
use App\Models\User;
use App\Services\ProviderUserAuthorityService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ReceptionistInvitationIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['pgsql'];

    public function test_receptionist_invitation_preserves_workspace_access_without_professional_assignment(): void
    {
        $provider = Provider::factory()->create();
        Location::factory()->create([
            'provider_id' => $provider->id,
            'is_primary' => true,
        ]);

        $owner = User::factory()->create(['status' => 'active']);
        ProviderUser::factory()->create([
            'user_id' => $owner->id,
            'provider_id' => $provider->id,
            'role' => 'owner',
            'authority_scope' => 'provider_wide',
        ]);

        $this->actingAs($owner, 'sanctum');
        $created = $this->postJson('/api/v1/invitations', [
            'role' => 'receptionist',
            'email' => 'frontdesk@example.test',
        ]);

        $created->assertCreated()
            ->assertJsonPath('invitation.role', 'receptionist');

        $token = $created->json('raw_token');
        $invitation = Invitation::where('email', 'frontdesk@example.test')->firstOrFail();

        $this->getJson('/api/v1/invitations/' . $token)
            ->assertOk()
            ->assertJsonPath('role', 'receptionist');

        auth()->forgetGuards();
        $accepted = $this->postJson('/api/v1/invitations/' . $token . '/accept', [
            'name' => 'Front Desk',
            'email' => 'frontdesk@example.test',
            'password' => 'safe-test-password',
        ]);

        $accepted->assertOk()
            ->assertJsonPath('message', 'Receptionist account created successfully');

        $user = User::where('email', 'frontdesk@example.test')->firstOrFail();
        $providerUser = ProviderUser::where('user_id', $user->id)
            ->where('provider_id', $provider->id)
            ->firstOrFail();
        $this->assertSame('receptionist', $providerUser->role);
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame((string) $user->id, (string) $invitation->fresh()->accepted_user_id);

        $staff = \App\Models\Staff::where('provider_id', $provider->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
        $this->assertSame(0, SpecialistAssignment::where('staff_id', $staff->id)->count());

        $authority = app(ProviderUserAuthorityService::class);
        $this->assertTrue($authority->canPerformAction($providerUser, 'view_bookings'));
        $this->assertTrue($authority->canPerformAction($providerUser, 'operate_floor'));
        $this->assertFalse($authority->canPerformAction($providerUser, 'manage_staff'));
        $this->assertFalse($authority->canPerformAction($providerUser, 'manage_services'));
        $this->assertFalse($authority->canPerformAction($providerUser, 'manage_invitations'));
    }

    public function test_existing_manager_and_employee_invitation_roles_are_not_relabelled(): void
    {
        $provider = Provider::factory()->create();
        $manager = Invitation::factory()->create([
            'provider_id' => $provider->id,
            'role' => 'manager',
        ]);
        $employee = Invitation::factory()->create([
            'provider_id' => $provider->id,
            'role' => 'staff',
        ]);

        $this->assertSame('manager', $manager->role);
        $this->assertSame('staff', $employee->role);
    }
}
