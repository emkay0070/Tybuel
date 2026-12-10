<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\ProviderUser;
use App\Models\ProviderUserLocation;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3-F — Ownership Transfer & Essential Governance.
 */
class OrganizationOwnershipTransferTest extends TestCase
{
    use RefreshDatabase;

    protected OrganizationService $orgService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgService = app(OrganizationService::class);
    }

    protected function createSpecialistAccount(string $name = 'Test Specialist'): SpecialistAccount
    {
        $email = 'spec-' . Str::random(8) . '@example.com';

        $specialist = Specialist::create([
            'name'   => $name,
            'email'  => $email,
            'phone'  => '+2567' . rand(10000000, 99999999),
            'active' => true,
        ]);

        return SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('secret123'),
            'is_active'     => true,
        ]);
    }

    protected function createProviderForOrg(Organization $org, string $name = 'Salon'): Provider
    {
        $type = ProviderType::byKey('salon')->first();

        return Provider::create([
            'organization_id'  => $org->id,
            'display_name'     => $name,
            'slug'             => Str::slug($name) . '-' . Str::random(6),
            'provider_type_id' => $type?->id,
            'status'           => 'active',
            'active'           => true,
        ]);
    }

    public function test_self_transfer_is_rejected_and_preserves_owner_role(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Self Transfer Org']);
        $ownerMembership = OrganizationMembership::where('organization_id', $org->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $ownerMembership->id,
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'new_owner_user_id' => $owner->id,
            ])->assertStatus(422);

        $this->assertSame($owner->id, $org->fresh()->owner_user_id);
        $this->assertSame(OrganizationMembership::ROLE_OWNER, $ownerMembership->fresh()->role);
    }

    public function test_user_to_user_transfer_updates_authorization_and_protections_without_altering_provider_access(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Gov Org']);
        $provider = $this->createProviderForOrg($org, 'Gov Salon');
        $loc = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Main']);

        $successor = User::factory()->create();
        $successorMembership = $this->orgService->addMember($org, $successor, OrganizationMembership::ROLE_MEMBER);
        $ownerMembership = OrganizationMembership::where('organization_id', $org->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();

        // Provider operational access (must remain completely unchanged)
        $ownerPu = ProviderUser::factory()->owner()->create([
            'user_id'         => $owner->id,
            'provider_id'     => $provider->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
        ]);
        $successorPu = ProviderUser::factory()->create([
            'user_id'         => $successor->id,
            'provider_id'     => $provider->id,
            'role'            => 'staff',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $successorPu->id,
            'location_id'      => $loc->id,
        ]);

        // Transfer via membership_id
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $successorMembership->id,
            ])->assertStatus(200)
            ->assertJsonPath('organization.owner_user_id', $successor->id);

        $this->assertSame($successor->id, $org->fresh()->owner_user_id);
        $this->assertSame(OrganizationMembership::ROLE_OWNER, $successorMembership->fresh()->role);
        $this->assertSame(OrganizationMembership::ROLE_ADMIN, $ownerMembership->fresh()->role);

        // Former owner loses designated-owner transfer privilege
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $ownerMembership->id,
            ])->assertStatus(403);

        // New owner cannot be demoted or removed
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$successorMembership->id}/role", [
                'role' => 'org_member',
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$successorMembership->id}")
            ->assertStatus(422);

        // Former owner can now be demoted by the new owner
        $this->actingAs($successor, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$ownerMembership->id}/role", [
                'role' => 'org_member',
            ])->assertStatus(200)
            ->assertJsonPath('membership.role', 'org_member');

        // ProviderUser roles & locations remained untouched
        $this->assertSame('owner', $ownerPu->fresh()->role);
        $this->assertSame('provider_wide', $ownerPu->fresh()->authority_scope);
        $this->assertSame('staff', $successorPu->fresh()->role);
        $this->assertSame('location_scoped', $successorPu->fresh()->authority_scope);
        $this->assertDatabaseHas('provider_user_locations', [
            'provider_user_id' => $successorPu->id,
            'location_id'      => $loc->id,
        ]);
    }

    public function test_user_to_specialist_and_specialist_to_user_transfer(): void
    {
        $userOwner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($userOwner, ['name' => 'Dual Principal Org']);
        $specialist = $this->createSpecialistAccount('Dual Specialist');
        $specMembership = $this->orgService->addMember($org, $specialist, OrganizationMembership::ROLE_ADMIN);
        $userMembership = OrganizationMembership::where('organization_id', $org->id)
            ->where('user_id', $userOwner->id)
            ->firstOrFail();

        // User -> SpecialistAccount
        $this->actingAs($userOwner, 'sanctum')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $specMembership->id,
            ])->assertStatus(200)
            ->assertJsonPath('organization.owner_specialist_account_id', $specialist->id);

        $org->refresh();
        $this->assertNull($org->owner_user_id);
        $this->assertSame($specialist->id, $org->owner_specialist_account_id);
        $this->assertSame(OrganizationMembership::ROLE_OWNER, $specMembership->fresh()->role);
        $this->assertSame(OrganizationMembership::ROLE_ADMIN, $userMembership->fresh()->role);

        // SpecialistAccount -> User (clear prior sanctum guard from this test process)
        Auth::forgetGuards();
        $this->actingAs($specialist, 'specialist')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $userMembership->id,
            ])->assertStatus(200)
            ->assertJsonPath('organization.owner_user_id', $userOwner->id);

        $org->refresh();
        $this->assertSame($userOwner->id, $org->owner_user_id);
        $this->assertNull($org->owner_specialist_account_id);
        $this->assertSame(OrganizationMembership::ROLE_OWNER, $userMembership->fresh()->role);
        $this->assertSame(OrganizationMembership::ROLE_ADMIN, $specMembership->fresh()->role);
    }

    public function test_authorization_validation_and_cross_org_isolation(): void
    {
        $ownerA = User::factory()->create();
        $orgA = $this->orgService->createForBusinessOwner($ownerA, ['name' => 'Org A']);
        $adminA = User::factory()->create();
        $adminAMembership = $this->orgService->addMember($orgA, $adminA, OrganizationMembership::ROLE_ADMIN);
        $suspendedA = User::factory()->create();
        $suspendedAMembership = $this->orgService->addMember($orgA, $suspendedA, OrganizationMembership::ROLE_MEMBER);
        $suspendedAMembership->update(['status' => OrganizationMembership::STATUS_SUSPENDED]);

        // Spoofed org_owner role string without being designated owner -> 403
        $spoofed = User::factory()->create();
        $spoofedMembership = $this->orgService->addMember($orgA, $spoofed, OrganizationMembership::ROLE_ADMIN);
        $spoofedMembership->update(['role' => OrganizationMembership::ROLE_OWNER]);

        $ownerB = User::factory()->create();
        $orgB = $this->orgService->createForBusinessOwner($ownerB, ['name' => 'Org B']);
        $memberB = User::factory()->create();
        $memberBMembership = $this->orgService->addMember($orgB, $memberB, OrganizationMembership::ROLE_MEMBER);

        // Admin cannot transfer (403)
        $this->actingAs($adminA, 'sanctum')
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $adminAMembership->id,
            ])->assertStatus(403);

        // Spoofed role string cannot transfer (403)
        $this->actingAs($spoofed, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $adminAMembership->id,
            ])->assertStatus(403);

        // Both user_id and specialist_account_id -> 422
        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->postJson('/api/v1/organization/transfer-ownership', [
                'new_owner_user_id'               => $adminA->id,
                'new_owner_specialist_account_id' => (string) Str::uuid(),
            ])->assertStatus(422);

        // Suspended member -> 422
        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $suspendedAMembership->id,
            ])->assertStatus(422);

        // Cross-org member -> 422
        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->postJson('/api/v1/organization/transfer-ownership', [
                'membership_id' => $memberBMembership->id,
            ])->assertStatus(422);
    }

    public function test_transfer_rolls_back_atomically_on_failure(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Rollback Org']);
        $successor = User::factory()->create();
        $successorMembership = $this->orgService->addMember($org, $successor, OrganizationMembership::ROLE_ADMIN);
        $ownerMembership = OrganizationMembership::where('organization_id', $org->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();

        $listenerCalled = false;
        OrganizationMembership::updating(function ($membership) use ($ownerMembership, &$listenerCalled) {
            if ((string) $membership->id === (string) $ownerMembership->id && !$listenerCalled) {
                $listenerCalled = true;
                throw new \RuntimeException('Simulated failure mid-transfer');
            }
        });

        try {
            $this->orgService->transferOwnership($org, $owner, $successor);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure mid-transfer', $e->getMessage());
        } finally {
            OrganizationMembership::flushEventListeners();
        }

        $this->assertSame($owner->id, $org->fresh()->owner_user_id);
        $this->assertSame(OrganizationMembership::ROLE_OWNER, $ownerMembership->fresh()->role);
        $this->assertSame(OrganizationMembership::ROLE_ADMIN, $successorMembership->fresh()->role);
    }

    public function test_transfer_ownership_under_tybuel_app_rls_context(): void
    {
        try {
            DB::connection('pgsql_tybuel')->getPdo();
            DB::connection('pgsql_tybuel_admin')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('pgsql_tybuel connection unavailable: ' . $e->getMessage());
        }

        $adminConn = DB::connection('pgsql_tybuel_admin');
        $rlsConn = DB::connection('pgsql_tybuel');
        $adminConn->statement('SET row_security = off');

        $orgId = (string) Str::uuid();
        $ownerId = null;
        $successorId = null;

        try {
            $ownerId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Transfer Owner',
                'email'      => 'rls-transfer-owner-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $successorId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Transfer Successor',
                'email'      => 'rls-transfer-succ-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $adminConn->table('organizations')->insert([
                'id'            => $orgId,
                'name'          => 'RLS Transfer Org',
                'slug'          => 'rls-transfer-org-' . Str::random(6),
                'type'          => 'business',
                'status'        => 'active',
                'owner_user_id' => $ownerId,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
            $adminConn->table('organization_memberships')->insert([
                [
                    'id'              => (string) Str::uuid(),
                    'organization_id' => $orgId,
                    'user_id'         => $ownerId,
                    'role'            => 'org_owner',
                    'status'          => 'active',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ],
                [
                    'id'              => (string) Str::uuid(),
                    'organization_id' => $orgId,
                    'user_id'         => $successorId,
                    'role'            => 'org_admin',
                    'status'          => 'active',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ],
            ]);

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();
            $rlsConn->statement("SELECT set_config('app.current_organization_id', ?, true)", [$orgId]);

            try {
                $org = Organization::findOrFail($orgId);
                $owner = User::findOrFail($ownerId);
                $successor = User::findOrFail($successorId);

                $this->orgService->transferOwnership($org, $owner, $successor);

                $this->assertSame($successorId, $org->fresh()->owner_user_id);
                $this->assertSame(
                    OrganizationMembership::ROLE_OWNER,
                    OrganizationMembership::where('organization_id', $orgId)->where('user_id', $successorId)->value('role')
                );
                $this->assertSame(
                    OrganizationMembership::ROLE_ADMIN,
                    OrganizationMembership::where('organization_id', $orgId)->where('user_id', $ownerId)->value('role')
                );
            } finally {
                if ($rlsConn->transactionLevel() > 0) {
                    $rlsConn->rollBack();
                }
                DB::setDefaultConnection($previousDefault);
            }
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('organization_memberships')->where('organization_id', $orgId)->delete();
            $adminConn->table('organizations')->where('id', $orgId)->delete();
            if ($ownerId) {
                $adminConn->table('users')->where('id', $ownerId)->delete();
            }
            if ($successorId) {
                $adminConn->table('users')->where('id', $successorId)->delete();
            }
        }
    }
}
