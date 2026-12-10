<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3-B1 — Safe Organization membership mutation.
 *
 * Focused coverage for:
 * - PATCH /v1/organization/members/{membershipId}/role (update-only role change)
 * - DELETE /v1/organization/members/{membershipId} (membership-UUID revocation)
 * - Designated Owner protection (User and Specialist principals)
 * - Tenant isolation (cross-Organization membership UUID -> 404)
 * - The PostgreSQL identifier-cast regression the membership-UUID keying fixes
 *   (the legacy cross-type `id OR user_id OR specialist_account_id` predicate).
 *
 * All actors are Users with the relevant Organization authority so the tests
 * exercise the API surface (not the Specialist auth guard).
 */
class OrganizationMembershipMutationTest extends TestCase
{
    use RefreshDatabase;

    protected OrganizationService $orgService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgService = app(OrganizationService::class);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    protected function createSpecialistAccount(string $name = 'Test Specialist', ?string $email = null): SpecialistAccount
    {
        $email = $email ?? 'spec-' . Str::random(8) . '@example.com';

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

    /**
     * @return array{0: Organization, 1: User}
     */
    protected function orgWithOwner(): array
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, [
            'name' => 'Mutation Test Org ' . Str::random(6),
        ]);

        return [$org, $owner];
    }

    protected function ownerMembership(Organization $org, User $owner): OrganizationMembership
    {
        return OrganizationMembership::where('organization_id', $org->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();
    }

    // =========================================================================
    // 1-3. ROLE CHANGES (User and Specialist, both directions)
    // =========================================================================

    public function test_user_role_change_member_to_admin(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $response = $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_admin']);

        $response->assertStatus(200)->assertJsonPath('membership.role', 'org_admin');
        $this->assertEquals(OrganizationMembership::ROLE_ADMIN, $membership->fresh()->role);
    }

    public function test_user_role_change_admin_to_member(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_ADMIN);

        $response = $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_member']);

        $response->assertStatus(200)->assertJsonPath('membership.role', 'org_member');
        $this->assertEquals(OrganizationMembership::ROLE_MEMBER, $membership->fresh()->role);
    }

    public function test_specialist_role_change_both_directions(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $specialist = $this->createSpecialistAccount();
        $membership = $this->orgService->addMember($org, $specialist, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_admin'])
            ->assertStatus(200)
            ->assertJsonPath('membership.role', 'org_admin');

        $this->assertEquals('org_admin', $membership->fresh()->role);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_member'])
            ->assertStatus(200)
            ->assertJsonPath('membership.role', 'org_member');

        $this->assertEquals('org_member', $membership->fresh()->role);
    }

    // =========================================================================
    // 4-5. ROLE VALIDATION
    // =========================================================================

    public function test_org_owner_role_is_rejected(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_owner'])
            ->assertStatus(422);

        $this->assertEquals('org_member', $membership->fresh()->role);
    }

    public function test_invalid_role_is_rejected(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'superuser'])
            ->assertStatus(422);

        $this->assertEquals('org_member', $membership->fresh()->role);
    }

    public function test_non_uuid_membership_identifier_is_rejected(): void
    {
        [$org, $owner] = $this->orgWithOwner();

        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization/members/not-a-uuid/role', ['role' => 'org_admin'])
            ->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/organization/members/not-a-uuid')
            ->assertStatus(422);

        $this->assertTrue(true);
    }

    // =========================================================================
    // 6-7. DESIGNATED OWNER PROTECTION (User and Specialist)
    // =========================================================================

    public function test_designated_user_owner_cannot_be_demoted_or_removed(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $ownerUserMembership = $this->ownerMembership($org, $owner);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$ownerUserMembership->id}/role", ['role' => 'org_member'])
            ->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$ownerUserMembership->id}")
            ->assertStatus(422);

        $this->assertEquals('org_owner', $ownerUserMembership->fresh()->role);
        $this->assertDatabaseHas('organization_memberships', ['id' => $ownerUserMembership->id]);
    }

    public function test_designated_specialist_owner_cannot_be_demoted_or_removed(): void
    {
        $specialist = $this->createSpecialistAccount();
        $specOrg = $this->orgService->createPersonalForSpecialistPrincipal($specialist, [
            'name' => 'Specialist Owned Org ' . Str::random(6),
        ]);

        // A User admin actor inside the specialist-owned Organization.
        $adminActor = User::factory()->create();
        $this->orgService->addMember($specOrg, $adminActor, OrganizationMembership::ROLE_ADMIN);

        $ownerSpecialistMembership = OrganizationMembership::where('organization_id', $specOrg->id)
            ->where('specialist_account_id', $specialist->id)
            ->firstOrFail();

        $this->actingAs($adminActor, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$ownerSpecialistMembership->id}/role", ['role' => 'org_admin'])
            ->assertStatus(422);

        $this->actingAs($adminActor, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$ownerSpecialistMembership->id}")
            ->assertStatus(422);

        $this->assertEquals('org_owner', $ownerSpecialistMembership->fresh()->role);
        $this->assertDatabaseHas('organization_memberships', ['id' => $ownerSpecialistMembership->id]);
    }

    // =========================================================================
    // 8-9. REVOCATION (User and Specialist) — identifier-cast regression
    // =========================================================================

    public function test_ordinary_user_membership_can_be_revoked(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$membership->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('organization_memberships', ['id' => $membership->id]);
    }

    public function test_ordinary_specialist_membership_can_be_revoked(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $specialist = $this->createSpecialistAccount();
        $membership = $this->orgService->addMember($org, $specialist, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$membership->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('organization_memberships', ['id' => $membership->id]);
    }

    // =========================================================================
    // 10-12. AUTHORIZATION AND TENANT ISOLATION
    // =========================================================================

    public function test_non_admin_cannot_mutate_memberships(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $nonAdmin = User::factory()->create();
        $this->orgService->addMember($org, $nonAdmin, OrganizationMembership::ROLE_MEMBER);

        $target = User::factory()->create();
        $targetMembership = $this->orgService->addMember($org, $target, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($nonAdmin, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$targetMembership->id}/role", ['role' => 'org_admin'])
            ->assertStatus(403);

        $this->actingAs($nonAdmin, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$targetMembership->id}")
            ->assertStatus(403);

        $this->assertEquals('org_member', $targetMembership->fresh()->role);
    }

    public function test_unauthenticated_mutation_requires_authentication(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $this->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_admin'])
            ->assertStatus(401);

        $this->deleteJson("/api/v1/organization/members/{$membership->id}")
            ->assertStatus(401);

        $this->assertEquals('org_member', $membership->fresh()->role);
    }

    public function test_cross_organization_membership_uuid_returns_404(): void
    {
        [$orgA, $ownerA] = $this->orgWithOwner();
        [$orgB] = $this->orgWithOwner();

        $memberB = User::factory()->create();
        $membershipB = $this->orgService->addMember($orgB, $memberB, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($ownerA, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membershipB->id}/role", ['role' => 'org_admin'])
            ->assertStatus(404);

        $this->actingAs($ownerA, 'sanctum')
            ->deleteJson("/api/v1/organization/members/{$membershipB->id}")
            ->assertStatus(404);

        $this->assertEquals('org_member', $membershipB->fresh()->role);
        $this->assertDatabaseHas('organization_memberships', ['id' => $membershipB->id]);
    }

    // =========================================================================
    // 13-14. UPDATE-ONLY SEMANTICS
    // =========================================================================

    public function test_role_change_preserves_status_and_accepted_at(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $acceptedAt = $membership->fresh()->accepted_at;
        $this->assertNotNull($acceptedAt);
        $this->assertEquals('active', $membership->fresh()->status);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_admin'])
            ->assertStatus(200);

        $fresh = $membership->fresh();
        $this->assertEquals('org_admin', $fresh->role);
        $this->assertEquals('active', $fresh->status);
        $this->assertEquals($member->id, $fresh->user_id);
        $this->assertNull($fresh->specialist_account_id);
        $this->assertEquals($acceptedAt->toDateTimeString(), $fresh->accepted_at->toDateTimeString());
    }

    public function test_role_update_does_not_create_a_membership(): void
    {
        [$org, $owner] = $this->orgWithOwner();
        $member = User::factory()->create();
        $membership = $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $before = OrganizationMembership::where('organization_id', $org->id)->count();

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/organization/members/{$membership->id}/role", ['role' => 'org_admin'])
            ->assertStatus(200);

        $after = OrganizationMembership::where('organization_id', $org->id)->count();
        $this->assertEquals($before, $after);
    }

    // =========================================================================
    // 15. ADD-MEMBER PATH MUST NOT DEMOTE THE DESIGNATED OWNER
    // =========================================================================

    public function test_add_member_endpoint_cannot_demote_designated_owner(): void
    {
        [$org, $owner] = $this->orgWithOwner();

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/members', [
                'user_id' => $owner->id,
                'role'    => 'org_member',
            ]);

        $response->assertStatus(422);

        $ownerUserMembership = $this->ownerMembership($org, $owner);
        $this->assertEquals('org_owner', $ownerUserMembership->role);
    }

    // =========================================================================
    // 17. OWNER IDENTITY INDICATOR (User and Specialist)
    // =========================================================================

    public function test_members_endpoint_exposes_authoritative_is_designated_owner(): void
    {
        [$org, $owner] = $this->orgWithOwner();

        $userMember = User::factory()->create();
        $this->orgService->addMember($org, $userMember, OrganizationMembership::ROLE_MEMBER);

        $specialist = $this->createSpecialistAccount();
        $this->orgService->addMember($org, $specialist, OrganizationMembership::ROLE_ADMIN);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/members');

        $response->assertStatus(200);
        $members = collect($response->json('members'));

        $ownerRow = $members->first(fn ($m) => (string) ($m['user_id'] ?? '') === (string) $owner->id);
        $specRow = $members->first(fn ($m) => (string) ($m['specialist_account_id'] ?? '') === (string) $specialist->id);
        $memberRow = $members->first(fn ($m) => (string) ($m['user_id'] ?? '') === (string) $userMember->id);

        $this->assertTrue($ownerRow['is_designated_owner'], 'Designated User owner must be flagged');
        $this->assertFalse($memberRow['is_designated_owner'], 'Ordinary User member must not be flagged');
        $this->assertFalse($specRow['is_designated_owner'], 'Non-owner specialist must not be flagged');
    }

    public function test_members_endpoint_flags_specialist_designated_owner(): void
    {
        $specialist = $this->createSpecialistAccount();
        $specOrg = $this->orgService->createPersonalForSpecialistPrincipal($specialist, [
            'name' => 'Spec Owner Indicator Org ' . Str::random(6),
        ]);

        $adminActor = User::factory()->create();
        $this->orgService->addMember($specOrg, $adminActor, OrganizationMembership::ROLE_ADMIN);

        $response = $this->actingAs($adminActor, 'sanctum')
            ->getJson('/api/v1/organization/members');

        $response->assertStatus(200);
        $members = collect($response->json('members'));

        $specOwnerRow = $members->first(fn ($m) => (string) ($m['specialist_account_id'] ?? '') === (string) $specialist->id);
        $adminRow = $members->first(fn ($m) => (string) ($m['user_id'] ?? '') === (string) $adminActor->id);

        $this->assertTrue($specOwnerRow['is_designated_owner'], 'Designated Specialist owner must be flagged');
        $this->assertFalse($adminRow['is_designated_owner'], 'Ordinary User admin must not be flagged');
    }
}
