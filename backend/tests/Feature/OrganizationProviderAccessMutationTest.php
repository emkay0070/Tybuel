<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\ProviderUser;
use App\Models\ProviderUserLocation;
use App\Models\Staff;
use App\Models\User;
use App\Services\OrganizationService;
use App\Services\ProviderUserAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3-C4B — Backend Workforce Access-Management Operations.
 *
 * Covers:
 * - POST   /api/v1/organization/providers/{provider}/users
 * - PATCH  /api/v1/organization/providers/{provider}/users/{providerUser}
 * - PUT    /api/v1/organization/providers/{provider}/users/{providerUser}/locations
 * - DELETE /api/v1/organization/providers/{provider}/users/{providerUser}
 * - Option A eligibility, last Provider owner protection, same-Provider Location integrity,
 *   cross-Organization isolation, and real tybuel_app (NOBYPASSRLS) execution.
 */
class OrganizationProviderAccessMutationTest extends TestCase
{
    use RefreshDatabase;

    protected OrganizationService $orgService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgService = app(OrganizationService::class);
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

    public function test_authorization_requires_organization_owner_or_admin(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Auth Org']);
        $provider = $this->createProviderForOrg($org, 'Auth Salon');

        $admin = User::factory()->create();
        $this->orgService->addMember($org, $admin, OrganizationMembership::ROLE_ADMIN);

        // Provider manager who is only org_member must NOT be allowed
        $providerManager = User::factory()->create();
        $this->orgService->addMember($org, $providerManager, OrganizationMembership::ROLE_MEMBER);
        $managerPu = ProviderUser::factory()->create([
            'user_id'         => $providerManager->id,
            'provider_id'     => $provider->id,
            'role'            => 'manager',
            'authority_scope' => 'provider_wide',
        ]);

        $targetUser = User::factory()->create();
        $this->orgService->addMember($org, $targetUser, OrganizationMembership::ROLE_MEMBER);

        // Unauthenticated -> 401
        $this->postJson("/api/v1/organization/providers/{$provider->id}/users", [
            'user_id'         => $targetUser->id,
            'role'            => 'staff',
            'authority_scope' => 'provider_wide',
        ])->assertStatus(401);

        // org_member (even if Provider manager) -> 403
        $this->actingAs($providerManager, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$provider->id}/users", [
                'user_id'         => $targetUser->id,
                'role'            => 'staff',
                'authority_scope' => 'provider_wide',
            ])->assertStatus(403);

        $this->actingAs($providerManager, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$provider->id}/users/{$managerPu->id}", [
                'role' => 'staff',
            ])->assertStatus(403);

        // org_admin -> 201
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$provider->id}/users", [
                'user_id'         => $targetUser->id,
                'role'            => 'staff',
                'authority_scope' => 'provider_wide',
            ])->assertStatus(201);
    }

    public function test_grant_enforces_option_a_eligibility_and_same_provider_locations(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Grant Org']);
        $providerA = $this->createProviderForOrg($org, 'Salon A');
        $providerB = $this->createProviderForOrg($org, 'Salon B');
        $locA = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Loc A']);
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Loc B']);

        // Non-member User -> rejected (422)
        $outsider = User::factory()->create();
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$providerA->id}/users", [
                'user_id'         => $outsider->id,
                'role'            => 'staff',
                'authority_scope' => 'provider_wide',
            ])->assertStatus(422);

        // Suspended member -> rejected (422)
        $suspended = User::factory()->create();
        $suspendedMembership = $this->orgService->addMember($org, $suspended, OrganizationMembership::ROLE_MEMBER);
        $suspendedMembership->update(['status' => OrganizationMembership::STATUS_SUSPENDED]);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$providerA->id}/users", [
                'user_id'         => $suspended->id,
                'role'            => 'staff',
                'authority_scope' => 'provider_wide',
            ])->assertStatus(422);

        // Active member with provider_wide + location_ids -> rejected (422)
        $member = User::factory()->create();
        $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$providerA->id}/users", [
                'user_id'         => $member->id,
                'role'            => 'manager',
                'authority_scope' => 'provider_wide',
                'location_ids'    => [$locA->id],
            ])->assertStatus(422);

        // Active member with cross-provider location_ids -> rejected (422)
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$providerA->id}/users", [
                'user_id'         => $member->id,
                'role'            => 'manager',
                'authority_scope' => 'location_scoped',
                'location_ids'    => [$locB->id],
            ])->assertStatus(422);

        // Valid grant (location_scoped + locA) -> 201, does not create Staff
        $staffCountBefore = Staff::count();
        $res = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$providerA->id}/users", [
                'user_id'         => $member->id,
                'role'            => 'manager',
                'authority_scope' => 'location_scoped',
                'location_ids'    => [$locA->id],
            ])->assertStatus(201)
            ->assertJsonPath('provider_user.role', 'manager')
            ->assertJsonPath('provider_user.authority_scope', 'location_scoped')
            ->assertJsonPath('provider_user.locations.0.id', $locA->id);

        $this->assertSame($staffCountBefore, Staff::count());

        // Duplicate grant -> rejected (422)
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/providers/{$providerA->id}/users", [
                'user_id'         => $member->id,
                'role'            => 'staff',
                'authority_scope' => 'provider_wide',
            ])->assertStatus(422);

        $this->assertDatabaseHas('provider_users', [
            'id'              => $res->json('provider_user.id'),
            'user_id'         => $member->id,
            'provider_id'     => $providerA->id,
            'role'            => 'manager',
            'authority_scope' => 'location_scoped',
        ]);
    }

    public function test_update_role_and_scope_clears_stale_locations_and_protects_last_owner(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Update Org']);
        $provider = $this->createProviderForOrg($org, 'Update Salon');
        $loc1 = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Loc 1']);
        $loc2 = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Loc 2']);

        $soleOwnerPu = ProviderUser::factory()->owner()->create([
            'user_id'     => $owner->id,
            'provider_id' => $provider->id,
        ]);

        // Cannot demote sole Provider owner
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$provider->id}/users/{$soleOwnerPu->id}", [
                'role' => 'manager',
            ])->assertStatus(422);

        // Add second owner -> demoting first owner is now allowed
        $secondOwner = User::factory()->create();
        $this->orgService->addMember($org, $secondOwner, OrganizationMembership::ROLE_MEMBER);
        $secondOwnerPu = ProviderUser::factory()->owner()->create([
            'user_id'     => $secondOwner->id,
            'provider_id' => $provider->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$provider->id}/users/{$soleOwnerPu->id}", [
                'role' => 'manager',
            ])->assertStatus(200)
            ->assertJsonPath('provider_user.role', 'manager');

        // Switch manager from provider_wide -> location_scoped with loc1
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$provider->id}/users/{$soleOwnerPu->id}", [
                'authority_scope' => 'location_scoped',
                'location_ids'    => [$loc1->id],
            ])->assertStatus(200)
            ->assertJsonPath('provider_user.authority_scope', 'location_scoped')
            ->assertJsonCount(1, 'provider_user.locations');

        // Sync locations to loc2 via PUT .../locations
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/organization/providers/{$provider->id}/users/{$soleOwnerPu->id}/locations", [
                'location_ids' => [$loc2->id],
            ])->assertStatus(200)
            ->assertJsonPath('provider_user.locations.0.id', $loc2->id);

        // Switch back to provider_wide -> must clear stale ProviderUserLocation rows
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$provider->id}/users/{$soleOwnerPu->id}", [
                'authority_scope' => 'provider_wide',
            ])->assertStatus(200)
            ->assertJsonPath('provider_user.authority_scope', 'provider_wide')
            ->assertJsonCount(0, 'provider_user.locations');

        $this->assertSame(
            0,
            ProviderUserLocation::where('provider_user_id', $soleOwnerPu->id)->count()
        );

        // PUT .../locations on provider_wide user -> rejected (422)
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/organization/providers/{$provider->id}/users/{$secondOwnerPu->id}/locations", [
                'location_ids' => [$loc1->id],
            ])->assertStatus(422);
    }

    public function test_revoke_protects_last_owner_and_preserves_org_membership_and_staff(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Revoke Org']);
        $provider = $this->createProviderForOrg($org, 'Revoke Salon');
        $loc = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Main']);

        $soleOwnerPu = ProviderUser::factory()->owner()->create([
            'user_id'     => $owner->id,
            'provider_id' => $provider->id,
        ]);

        // Cannot revoke sole Provider owner
        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/providers/{$provider->id}/users/{$soleOwnerPu->id}")
            ->assertStatus(422);

        $staffUser = User::factory()->create();
        $staffMembership = $this->orgService->addMember($org, $staffUser, OrganizationMembership::ROLE_MEMBER);
        $staffPu = ProviderUser::factory()->create([
            'user_id'         => $staffUser->id,
            'provider_id'     => $provider->id,
            'role'            => 'staff',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $staffPu->id,
            'location_id'      => $loc->id,
        ]);
        $staffProfile = Staff::create([
            'provider_id' => $provider->id,
            'user_id'     => $staffUser->id,
            'name'        => $staffUser->name,
            'active'      => true,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/providers/{$provider->id}/users/{$staffPu->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('provider_users', ['id' => $staffPu->id]);
        $this->assertDatabaseMissing('provider_user_locations', ['provider_user_id' => $staffPu->id]);
        $this->assertDatabaseHas('organization_memberships', ['id' => $staffMembership->id]);
        $this->assertDatabaseHas('staff', ['id' => $staffProfile->id]);
        $this->assertDatabaseHas('users', ['id' => $staffUser->id]);
    }

    public function test_cross_organization_provider_or_provider_user_returns_404(): void
    {
        $ownerA = User::factory()->create();
        $orgA = $this->orgService->createForBusinessOwner($ownerA, ['name' => 'Org A']);
        $this->createProviderForOrg($orgA, 'Salon A');

        $ownerB = User::factory()->create();
        $orgB = $this->orgService->createForBusinessOwner($ownerB, ['name' => 'Org B']);
        $providerB = $this->createProviderForOrg($orgB, 'Salon B');
        $puB = ProviderUser::factory()->owner()->create([
            'user_id'     => $ownerB->id,
            'provider_id' => $providerB->id,
        ]);

        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->patchJson("/api/v1/organization/providers/{$providerB->id}/users/{$puB->id}", [
                'role' => 'staff',
            ])->assertStatus(404);

        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->deleteJson("/api/v1/organization/providers/{$providerB->id}/users/{$puB->id}")
            ->assertStatus(404);
    }

    public function test_provider_user_access_service_executes_under_tybuel_app_rls_context(): void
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

        $typeId = $adminConn->table('provider_types')->value('id');
        if (!$typeId) {
            $this->markTestSkipped('No provider_types available in tybuel database.');
        }

        $orgId = (string) Str::uuid();
        $providerId = (string) Str::uuid();
        $locId = (string) Str::uuid();
        $ownerUserId = null;
        $memberUserId = null;

        try {
            $ownerUserId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Owner',
                'email'      => 'rls-c4b-owner-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $memberUserId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Member',
                'email'      => 'rls-c4b-member-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $adminConn->table('organizations')->insert([
                'id'            => $orgId,
                'name'          => 'RLS C4B Org',
                'slug'          => 'rls-c4b-org-' . Str::random(6),
                'type'          => 'business',
                'status'        => 'active',
                'owner_user_id' => $ownerUserId,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
            $adminConn->table('organization_memberships')->insert([
                [
                    'id'              => (string) Str::uuid(),
                    'organization_id' => $orgId,
                    'user_id'         => $ownerUserId,
                    'role'            => 'org_owner',
                    'status'          => 'active',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ],
                [
                    'id'              => (string) Str::uuid(),
                    'organization_id' => $orgId,
                    'user_id'         => $memberUserId,
                    'role'            => 'org_member',
                    'status'          => 'active',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ],
            ]);
            $adminConn->table('providers')->insert([
                'id'               => $providerId,
                'organization_id'  => $orgId,
                'display_name'     => 'RLS C4B Salon',
                'slug'             => 'rls-c4b-salon-' . Str::random(6),
                'provider_type_id' => $typeId,
                'status'           => 'active',
                'active'           => true,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
            $adminConn->table('locations')->insert([
                'id'          => $locId,
                'provider_id' => $providerId,
                'name'        => 'RLS Branch',
                'slug'        => 'rls-branch-' . Str::random(6),
                'is_primary'  => true,
                'is_active'   => true,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();
            $rlsConn->statement("SELECT set_config('app.current_organization_id', ?, true)", [$orgId]);

            try {
                $org = Organization::findOrFail($orgId);
                $provider = Provider::findOrFail($providerId);
                $service = app(ProviderUserAccessService::class);

                $pu = $service->grantAccess($org, $provider, (int) $memberUserId, 'staff', 'location_scoped', [$locId]);
                $this->assertSame('staff', $pu->role);
                $this->assertCount(1, $pu->locationAuthorities);

                $updated = $service->updateAccess($provider, $pu, 'manager', 'provider_wide');
                $this->assertSame('manager', $updated->role);
                $this->assertSame('provider_wide', $updated->authority_scope);
                $this->assertCount(0, $updated->locationAuthorities);

                $service->revokeAccess($provider, $updated);
                $this->assertNull(ProviderUser::find($pu->id));
            } finally {
                if ($rlsConn->transactionLevel() > 0) {
                    $rlsConn->rollBack();
                }
                DB::setDefaultConnection($previousDefault);
            }
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('locations')->where('id', $locId)->delete();
            $adminConn->table('providers')->where('id', $providerId)->delete();
            $adminConn->table('organization_memberships')->where('organization_id', $orgId)->delete();
            $adminConn->table('organizations')->where('id', $orgId)->delete();
            if ($ownerUserId) {
                $adminConn->table('users')->where('id', $ownerUserId)->delete();
            }
            if ($memberUserId) {
                $adminConn->table('users')->where('id', $memberUserId)->delete();
            }
        }
    }

    public function test_last_provider_owner_cannot_switch_to_location_scoped_with_zero_locations(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Owner Scope Org']);
        $providerA = $this->createProviderForOrg($org, 'Scope Salon A');
        $providerB = $this->createProviderForOrg($org, 'Scope Salon B');
        $locA = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Loc A']);
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Loc B']);

        $soleOwnerPu = ProviderUser::factory()->owner()->create([
            'user_id'         => $owner->id,
            'provider_id'     => $providerA->id,
            'authority_scope' => 'provider_wide',
        ]);

        // Last owner switching to location_scoped with zero locations -> rejected (422)
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}", [
                'authority_scope' => 'location_scoped',
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}", [
                'authority_scope' => 'location_scoped',
                'location_ids'    => [],
            ])->assertStatus(422);

        // Cross-provider Location IDs remain rejected (422)
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}", [
                'authority_scope' => 'location_scoped',
                'location_ids'    => [$locB->id],
            ])->assertStatus(422);

        // Last owner switching to location_scoped with a valid same-Provider Location -> allowed (200)
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}", [
                'authority_scope' => 'location_scoped',
                'location_ids'    => [$locA->id],
            ])->assertStatus(200)
            ->assertJsonPath('provider_user.authority_scope', 'location_scoped')
            ->assertJsonPath('provider_user.locations.0.id', $locA->id);

        // Non-owner can still be switched to location_scoped with zero locations
        $staff = User::factory()->create();
        $this->orgService->addMember($org, $staff, OrganizationMembership::ROLE_MEMBER);
        $staffPu = ProviderUser::factory()->create([
            'user_id'         => $staff->id,
            'provider_id'     => $providerA->id,
            'role'            => 'staff',
            'authority_scope' => 'provider_wide',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/providers/{$providerA->id}/users/{$staffPu->id}", [
                'authority_scope' => 'location_scoped',
                'location_ids'    => [],
            ])->assertStatus(200)
            ->assertJsonPath('provider_user.authority_scope', 'location_scoped')
            ->assertJsonCount(0, 'provider_user.locations');
    }

    public function test_last_provider_owner_cannot_clear_all_locations_via_sync_locations(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Sync Owner Org']);
        $providerA = $this->createProviderForOrg($org, 'Sync Salon A');
        $providerB = $this->createProviderForOrg($org, 'Sync Salon B');
        $locA1 = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Loc A1']);
        $locA2 = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Loc A2']);
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Loc B']);

        $soleOwnerPu = ProviderUser::factory()->create([
            'user_id'         => $owner->id,
            'provider_id'     => $providerA->id,
            'role'            => 'owner',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $soleOwnerPu->id,
            'location_id'      => $locA1->id,
        ]);

        // Last owner cannot clear all Location assignments via syncLocations([])
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}/locations", [
                'location_ids' => [],
            ])->assertStatus(422);

        $this->assertDatabaseHas('provider_user_locations', [
            'provider_user_id' => $soleOwnerPu->id,
            'location_id'      => $locA1->id,
        ]);

        // Cross-provider Location IDs remain rejected
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}/locations", [
                'location_ids' => [$locB->id],
            ])->assertStatus(422);

        // Last owner can replace assignments with another valid same-Provider Location
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/organization/providers/{$providerA->id}/users/{$soleOwnerPu->id}/locations", [
                'location_ids' => [$locA2->id],
            ])->assertStatus(200)
            ->assertJsonCount(1, 'provider_user.locations')
            ->assertJsonPath('provider_user.locations.0.id', $locA2->id);

        // Non-owner can still clear all Location assignments
        $staff = User::factory()->create();
        $this->orgService->addMember($org, $staff, OrganizationMembership::ROLE_MEMBER);
        $staffPu = ProviderUser::factory()->create([
            'user_id'         => $staff->id,
            'provider_id'     => $providerA->id,
            'role'            => 'staff',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $staffPu->id,
            'location_id'      => $locA1->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/organization/providers/{$providerA->id}/users/{$staffPu->id}/locations", [
                'location_ids' => [],
            ])->assertStatus(200)
            ->assertJsonCount(0, 'provider_user.locations');
    }
}
