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
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3-C4A — Unified Organization Workforce Directory API.
 *
 * Covers GET /api/v1/organization/people/workforce:
 * - Authorization (org_owner, org_admin -> 200; org_member -> 403; unauthenticated -> 401)
 * - Unified discovery across OrganizationMembership, ProviderUser, Staff, SpecialistAssignment
 * - People without OrganizationMembership (ProviderUser-only, Specialist-only, Staff-only)
 * - Deduplication strictly by verified DB identity (no merging by matching name/email)
 * - provider_wide vs location_scoped Location representation
 * - Cross-Provider Location and cross-Organization isolation
 */
class OrganizationWorkforceDirectoryTest extends TestCase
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

    protected function createSpecialistWithAccount(string $name, ?string $email = null): array
    {
        $email = $email ?? 'spec-' . Str::random(8) . '@example.com';

        $specialist = Specialist::create([
            'name'   => $name,
            'email'  => $email,
            'phone'  => '+2567' . rand(10000000, 99999999),
            'active' => true,
        ]);

        $account = SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('secret123'),
            'is_active'     => true,
        ]);

        return [$specialist, $account];
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(401);
    }

    public function test_organization_member_receives_403(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(5)]);
        $member = User::factory()->create();
        $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(403);
    }

    public function test_organization_owner_and_admin_can_access_workforce_directory(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(5)]);
        $admin = User::factory()->create();
        $this->orgService->addMember($org, $admin, OrganizationMembership::ROLE_ADMIN);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200)
            ->assertJsonPath('organization_id', $org->id)
            ->assertJsonStructure(['organization_id', 'people']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200)
            ->assertJsonPath('organization_id', $org->id);
    }

    public function test_includes_org_members_provider_users_without_org_membership_specialists_and_staff_only(): void
    {
        $owner = User::factory()->create(['name' => 'Alice Owner']);
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Apex Group']);
        $providerA = $this->createProviderForOrg($org, 'Apex A');
        $providerB = $this->createProviderForOrg($org, 'Apex B');

        $locA = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Branch A']);
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Branch B']);

        // 1. User with Org membership ONLY
        $orgOnlyMember = User::factory()->create(['name' => 'Org Only']);
        $orgOnlyMembership = $this->orgService->addMember($org, $orgOnlyMember, OrganizationMembership::ROLE_ADMIN);

        // 2. User with ProviderUser + Staff, NO OrganizationMembership
        $providerOnlyUser = User::factory()->create(['name' => 'Bob Receptionist']);
        $pu = ProviderUser::factory()->create([
            'user_id'         => $providerOnlyUser->id,
            'provider_id'     => $providerA->id,
            'role'            => 'receptionist',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $pu->id,
            'location_id'      => $locA->id,
        ]);
        $linkedStaff = Staff::create([
            'provider_id' => $providerA->id,
            'location_id' => $locA->id,
            'user_id'     => $providerOnlyUser->id,
            'name'        => 'Bob Receptionist',
            'email'       => $providerOnlyUser->email,
            'active'      => true,
        ]);

        // 3. Specialist with SpecialistAssignment, NO OrganizationMembership
        [$specialistOnly, $specAccount] = $this->createSpecialistWithAccount('Cara Stylist');
        $assignment = SpecialistAssignment::create([
            'specialist_id'   => $specialistOnly->id,
            'provider_id'     => $providerB->id,
            'location_id'     => $locB->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);

        // 4. Staff-only profile (user_id is null)
        $staffOnly = Staff::create([
            'provider_id' => $providerB->id,
            'location_id' => $locB->id,
            'user_id'     => null,
            'name'        => 'Dan Unlinked Staff',
            'email'       => 'dan.staff@example.com',
            'active'      => true,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200);

        $people = collect($response->json('people'))->keyBy('id');

        // Org-only member
        $orgEntry = $people->get('user:' . $orgOnlyMember->id);
        $this->assertNotNull($orgEntry);
        $this->assertSame('user', $orgEntry['identity_type']);
        $this->assertSame($orgOnlyMembership->id, $orgEntry['organization_membership']['membership_id']);
        $this->assertSame('org_admin', $orgEntry['organization_membership']['role']);
        $this->assertSame([], $orgEntry['provider_access']);

        // Provider-only user (no org membership)
        $bobEntry = $people->get('user:' . $providerOnlyUser->id);
        $this->assertNotNull($bobEntry);
        $this->assertSame('user', $bobEntry['identity_type']);
        $this->assertNull($bobEntry['organization_membership']);
        $this->assertCount(1, $bobEntry['provider_access']);
        $this->assertSame($pu->id, $bobEntry['provider_access'][0]['provider_user_id']);
        $this->assertSame('receptionist', $bobEntry['provider_access'][0]['role']);
        $this->assertSame('location_scoped', $bobEntry['provider_access'][0]['authority_scope']);
        $this->assertSame([$locA->id], array_column($bobEntry['provider_access'][0]['locations'], 'id'));
        $this->assertCount(1, $bobEntry['staff_profiles']);
        $this->assertSame($linkedStaff->id, $bobEntry['staff_profiles'][0]['staff_id']);
        $this->assertSame($locA->id, $bobEntry['staff_profiles'][0]['location']['id']);

        // Specialist-only (no org membership, no fabricated provider_user_id)
        $caraEntry = $people->get('specialist:' . $specialistOnly->id);
        $this->assertNotNull($caraEntry);
        $this->assertSame('specialist', $caraEntry['identity_type']);
        $this->assertNull($caraEntry['organization_membership']);
        $this->assertSame([], $caraEntry['provider_access']);
        $this->assertCount(1, $caraEntry['specialist_assignments']);
        $this->assertSame($assignment->id, $caraEntry['specialist_assignments'][0]['assignment_id']);
        $this->assertSame('SPECIALIST', $caraEntry['specialist_assignments'][0]['role']);

        // Staff-only (no fabricated provider_user_id)
        $danEntry = $people->get('staff:' . $staffOnly->id);
        $this->assertNotNull($danEntry);
        $this->assertSame('staff_only', $danEntry['identity_type']);
        $this->assertNull($danEntry['organization_membership']);
        $this->assertSame([], $danEntry['provider_access']);
        $this->assertCount(1, $danEntry['staff_profiles']);
        $this->assertSame($staffOnly->id, $danEntry['staff_profiles'][0]['staff_id']);
    }

    public function test_deduplicates_verified_shared_identity_and_never_merges_by_name_or_email(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Merge Check Org']);
        $providerA = $this->createProviderForOrg($org, 'Branch 1');
        $providerB = $this->createProviderForOrg($org, 'Branch 2');

        // One User with OrgMembership + 2 ProviderUsers + 1 Staff profile -> MUST be 1 entry
        $multiUser = User::factory()->create(['name' => 'Shared Name', 'email' => 'shared@example.com']);
        $this->orgService->addMember($org, $multiUser, OrganizationMembership::ROLE_MEMBER);
        $puMultiA = ProviderUser::factory()->owner()->create([
            'user_id'         => $multiUser->id,
            'provider_id'     => $providerA->id,
            'role'            => 'manager',
            'authority_scope' => 'provider_wide',
        ]);
        $puMultiB = ProviderUser::factory()->create([
            'user_id'         => $multiUser->id,
            'provider_id'     => $providerB->id,
            'role'            => 'staff',
            'authority_scope' => 'location_scoped',
        ]);
        Staff::create([
            'provider_id' => $providerA->id,
            'user_id'     => $multiUser->id,
            'name'        => 'Shared Name',
            'email'       => 'shared@example.com',
            'active'      => true,
        ]);

        // Unrelated Specialist and unlinked Staff with IDENTICAL name and email -> MUST stay separate
        // (Specialist profile can share name/email without a SpecialistAccount login collision)
        $sameNameSpecialist = Specialist::create([
            'name'   => 'Shared Name',
            'email'  => 'shared@example.com',
            'phone'  => '+2567' . rand(10000000, 99999999),
            'active' => true,
        ]);
        SpecialistAssignment::create([
            'specialist_id'   => $sameNameSpecialist->id,
            'provider_id'     => $providerA->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);
        $sameNameStaffOnly = Staff::create([
            'provider_id' => $providerB->id,
            'user_id'     => null,
            'name'        => 'Shared Name',
            'email'       => 'shared@example.com',
            'active'      => true,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200);

        $people = collect($response->json('people'));
        $this->assertSame(1, $people->where('id', 'user:' . $multiUser->id)->count());
        $this->assertSame(1, $people->where('id', 'specialist:' . $sameNameSpecialist->id)->count());
        $this->assertSame(1, $people->where('id', 'staff:' . $sameNameStaffOnly->id)->count());

        $userEntry = $people->firstWhere('id', 'user:' . $multiUser->id);
        $this->assertCount(2, $userEntry['provider_access']);
        $accessByProvider = collect($userEntry['provider_access'])->keyBy('provider_id');
        $this->assertSame($puMultiA->id, $accessByProvider->get($providerA->id)['provider_user_id']);
        $this->assertSame($puMultiB->id, $accessByProvider->get($providerB->id)['provider_user_id']);
        $this->assertCount(1, $userEntry['staff_profiles']);
        $this->assertSame([], $accessByProvider->get($providerA->id)['locations']); // provider_wide
    }

    public function test_excludes_other_org_providers_people_and_cross_provider_locations(): void
    {
        $ownerA = User::factory()->create();
        $orgA = $this->orgService->createForBusinessOwner($ownerA, ['name' => 'Org A']);
        $providerA = $this->createProviderForOrg($orgA, 'Org A Salon');
        $locA = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Org A Loc']);

        $ownerB = User::factory()->create();
        $orgB = $this->orgService->createForBusinessOwner($ownerB, ['name' => 'Org B']);
        $providerB = $this->createProviderForOrg($orgB, 'Org B Salon');
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Org B Loc']);

        // Org B-only people (must never appear in Org A workforce)
        $orgBStaff = Staff::create([
            'provider_id' => $providerB->id,
            'location_id' => $locB->id,
            'user_id'     => null,
            'name'        => 'Org B Only Staff',
            'active'      => true,
        ]);
        [$orgBSpec] = $this->createSpecialistWithAccount('Org B Specialist');
        SpecialistAssignment::create([
            'specialist_id'   => $orgBSpec->id,
            'provider_id'     => $providerB->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);

        // User in Org A with corrupt cross-provider location row
        $workerA = User::factory()->create();
        $puA = ProviderUser::factory()->create([
            'user_id'         => $workerA->id,
            'provider_id'     => $providerA->id,
            'role'            => 'staff',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $puA->id,
            'location_id'      => $locA->id,
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $puA->id,
            'location_id'      => $locB->id,
        ]);

        $response = $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200)
            ->assertJsonPath('organization_id', $orgA->id);

        $people = collect($response->json('people'))->keyBy('id');
        $this->assertFalse($people->has('user:' . $ownerB->id));
        $this->assertFalse($people->has('staff:' . $orgBStaff->id));
        $this->assertFalse($people->has('specialist:' . $orgBSpec->id));

        $workerEntry = $people->get('user:' . $workerA->id);
        $this->assertNotNull($workerEntry);
        $this->assertCount(1, $workerEntry['provider_access'][0]['locations']);
        $this->assertSame($locA->id, $workerEntry['provider_access'][0]['locations'][0]['id']);
    }

    public function test_folds_onboarding_linked_staff_into_specialist_without_duplication(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Onboarding Org']);
        $provider = $this->createProviderForOrg($org, 'Onboarding Salon');
        $loc = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Main']);

        // Onboarding creates Specialist + Staff(user_id: null) + SpecialistAssignment(staff_id)
        $specialist = Specialist::create([
            'name'   => 'Elena Barber',
            'email'  => 'elena@example.com',
            'active' => true,
        ]);
        $linkedStaff = Staff::create([
            'provider_id' => $provider->id,
            'location_id' => $loc->id,
            'user_id'     => null,
            'name'        => 'Elena Barber',
            'email'       => 'elena@example.com',
            'active'      => true,
        ]);
        $assignment = SpecialistAssignment::create([
            'specialist_id'   => $specialist->id,
            'staff_id'        => $linkedStaff->id,
            'provider_id'     => $provider->id,
            'location_id'     => $loc->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);

        // Unrelated unlinked Staff-only record
        $unlinkedStaff = Staff::create([
            'provider_id' => $provider->id,
            'location_id' => $loc->id,
            'user_id'     => null,
            'name'        => 'Sam Cleaner',
            'active'      => true,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200);

        $people = collect($response->json('people'))->keyBy('id');

        // Linked Staff must NOT produce a separate staff:<id> entry
        $this->assertFalse($people->has('staff:' . $linkedStaff->id));

        // Specialist entry must exist once and contain both assignment and linked Staff profile
        $specEntry = $people->get('specialist:' . $specialist->id);
        $this->assertNotNull($specEntry);
        $this->assertSame('specialist', $specEntry['identity_type']);
        $this->assertCount(1, $specEntry['specialist_assignments']);
        $this->assertSame($assignment->id, $specEntry['specialist_assignments'][0]['assignment_id']);
        $this->assertCount(1, $specEntry['staff_profiles']);
        $this->assertSame($linkedStaff->id, $specEntry['staff_profiles'][0]['staff_id']);

        // Unlinked Staff-only record remains independent
        $this->assertTrue($people->has('staff:' . $unlinkedStaff->id));
    }

    public function test_never_merges_user_linked_staff_ambiguous_staff_id_or_cross_provider_links(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Boundary Org']);
        $providerA = $this->createProviderForOrg($org, 'Salon A');
        $providerB = $this->createProviderForOrg($org, 'Salon B');

        // 1. Staff with user_id set must stay under user:<id> even if SpecialistAssignment.staff_id points to it
        $linkedUser = User::factory()->create(['name' => 'User Staff']);
        $userStaff = Staff::create([
            'provider_id' => $providerA->id,
            'user_id'     => $linkedUser->id,
            'name'        => 'User Staff',
            'active'      => true,
        ]);
        $spec1 = Specialist::create(['name' => 'Spec One', 'active' => true]);
        SpecialistAssignment::create([
            'specialist_id'   => $spec1->id,
            'staff_id'        => $userStaff->id,
            'provider_id'     => $providerA->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);

        // 2. Ambiguous staff_id (two different specialists point to the same Staff) -> NOT merged
        $ambiguousStaff = Staff::create([
            'provider_id' => $providerA->id,
            'user_id'     => null,
            'name'        => 'Ambiguous Staff',
            'active'      => true,
        ]);
        $specA = Specialist::create(['name' => 'Spec A', 'active' => true]);
        $specB = Specialist::create(['name' => 'Spec B', 'active' => true]);
        SpecialistAssignment::create([
            'specialist_id'   => $specA->id,
            'staff_id'        => $ambiguousStaff->id,
            'provider_id'     => $providerA->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);
        SpecialistAssignment::create([
            'specialist_id'   => $specB->id,
            'staff_id'        => $ambiguousStaff->id,
            'provider_id'     => $providerA->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);

        // 3. Cross-provider staff_id link is rejected by PostgreSQL trigger enforce_assignment_integrity
        $crossStaff = Staff::create([
            'provider_id' => $providerA->id,
            'user_id'     => null,
            'name'        => 'Cross Provider Staff',
            'active'      => true,
        ]);
        $specCross = Specialist::create(['name' => 'Spec Cross', 'active' => true]);
        $crossRejected = false;
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($specCross, $crossStaff, $providerB) {
                SpecialistAssignment::create([
                    'specialist_id'   => $specCross->id,
                    'staff_id'        => $crossStaff->id,
                    'provider_id'     => $providerB->id,
                    'role'            => 'SPECIALIST',
                    'employment_type' => 'EMPLOYEE',
                    'status'          => 'ACTIVE',
                ]);
            });
        } catch (\Illuminate\Database\QueryException $e) {
            $crossRejected = str_contains($e->getMessage(), 'staff_id does not belong to provider_id');
        }
        $this->assertTrue($crossRejected, 'Database trigger must reject cross-provider staff_id');

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200);

        $people = collect($response->json('people'))->keyBy('id');

        // User-linked staff stays under user:<id>, never under specialist:<id>
        $userEntry = $people->get('user:' . $linkedUser->id);
        $this->assertNotNull($userEntry);
        $this->assertCount(1, $userEntry['staff_profiles']);
        $this->assertSame([], $people->get('specialist:' . $spec1->id)['staff_profiles']);

        // Ambiguous staff_id stays separate as staff_only
        $this->assertTrue($people->has('staff:' . $ambiguousStaff->id));
        $this->assertSame([], $people->get('specialist:' . $specA->id)['staff_profiles']);
        $this->assertSame([], $people->get('specialist:' . $specB->id)['staff_profiles']);

        // Cross-provider staff remains unmerged
        $this->assertTrue($people->has('staff:' . $crossStaff->id));
    }

    public function test_inactive_specialist_assignment_with_linked_staff_is_preserved_and_backfills_name(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Inactive Spec Org']);
        $provider = $this->createProviderForOrg($org, 'Inactive Salon');

        $specialist = Specialist::create([
            'name'   => 'Inactive Specialist',
            'email'  => 'inactive.spec@example.com',
            'active' => false,
        ]);
        $linkedStaff = Staff::create([
            'provider_id' => $provider->id,
            'user_id'     => null,
            'name'        => 'Inactive Specialist',
            'email'       => 'inactive.spec@example.com',
            'active'      => false,
        ]);
        $assignment = SpecialistAssignment::create([
            'specialist_id'   => $specialist->id,
            'staff_id'        => $linkedStaff->id,
            'provider_id'     => $provider->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'INACTIVE',
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/workforce')
            ->assertStatus(200);

        $people = collect($response->json('people'))->keyBy('id');
        $this->assertFalse($people->has('staff:' . $linkedStaff->id));

        $specEntry = $people->get('specialist:' . $specialist->id);
        $this->assertNotNull($specEntry);
        $this->assertSame('Inactive Specialist', $specEntry['name']);
        $this->assertSame('inactive.spec@example.com', $specEntry['email']);
        $this->assertCount(1, $specEntry['specialist_assignments']);
        $this->assertSame($assignment->id, $specEntry['specialist_assignments'][0]['assignment_id']);
        $this->assertSame('INACTIVE', $specEntry['specialist_assignments'][0]['status']);
        $this->assertCount(1, $specEntry['staff_profiles']);
        $this->assertFalse($specEntry['staff_profiles'][0]['active']);
    }
}
