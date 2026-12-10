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
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3-C2 — Organization-wide Provider Access Read API.
 *
 * Focused coverage for GET /api/v1/organization/people/provider-access:
 * - Authorization (org_owner, org_admin allowed; org_member -> 403; unauthenticated -> 401)
 * - User ProviderUser operational access association
 * - Specialist SpecialistAssignment association
 * - provider_wide vs location_scoped Location representation
 * - Cross-Organization and cross-Provider isolation
 */
class OrganizationPeopleProviderAccessTest extends TestCase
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

    protected function createSpecialistAccount(string $name = 'Test Specialist'): array
    {
        $email = 'spec-' . Str::random(8) . '@example.com';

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
        $response = $this->getJson('/api/v1/organization/people/provider-access');

        $response->assertStatus(401);
    }

    public function test_organization_member_cannot_read_provider_access(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(5)]);
        $member = User::factory()->create();
        $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        $response = $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/organization/people/provider-access');

        $response->assertStatus(403);
    }

    public function test_organization_owner_and_admin_can_read_provider_access_summary(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Org ' . Str::random(5)]);
        $admin = User::factory()->create();
        $this->orgService->addMember($org, $admin, OrganizationMembership::ROLE_ADMIN);

        $ownerResponse = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/provider-access');
        $ownerResponse->assertStatus(200)
            ->assertJsonPath('organization_id', $org->id)
            ->assertJsonStructure(['organization_id', 'people']);

        $adminResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/organization/people/provider-access');
        $adminResponse->assertStatus(200)
            ->assertJsonPath('organization_id', $org->id);
    }

    public function test_associates_user_provider_access_with_provider_wide_and_location_scoped_authorities(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Apex Group']);
        $providerA = $this->createProviderForOrg($org, 'Apex Downtown');
        $providerB = $this->createProviderForOrg($org, 'Apex Uptown');

        $locA1 = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Downtown Main']);
        $locA2 = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Downtown Annex']);
        $locB1 = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Uptown Main']);

        // Owner has provider_wide access on providerA (must NOT fabricate locations)
        ProviderUser::factory()->owner()->create([
            'user_id'         => $owner->id,
            'provider_id'     => $providerA->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
        ]);

        // Staff member has location_scoped access on providerB (only locB1)
        $staff = User::factory()->create();
        $staffMembership = $this->orgService->addMember($org, $staff, OrganizationMembership::ROLE_MEMBER);
        $staffPu = ProviderUser::factory()->create([
            'user_id'         => $staff->id,
            'provider_id'     => $providerB->id,
            'role'            => 'manager',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $staffPu->id,
            'location_id'      => $locB1->id,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/provider-access');

        $response->assertStatus(200);
        $people = collect($response->json('people'))->keyBy('membership_id');

        $ownerMembership = OrganizationMembership::where('organization_id', $org->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();

        $ownerEntry = $people->get($ownerMembership->id);
        $this->assertNotNull($ownerEntry);
        $this->assertCount(1, $ownerEntry['provider_access']);
        $this->assertSame($providerA->id, $ownerEntry['provider_access'][0]['provider_id']);
        $this->assertSame('owner', $ownerEntry['provider_access'][0]['role']);
        $this->assertSame('provider_wide', $ownerEntry['provider_access'][0]['authority_scope']);
        $this->assertSame([], $ownerEntry['provider_access'][0]['locations']);
        $this->assertSame([], $ownerEntry['specialist_assignments']);

        $staffEntry = $people->get($staffMembership->id);
        $this->assertNotNull($staffEntry);
        $this->assertCount(1, $staffEntry['provider_access']);
        $this->assertSame($providerB->id, $staffEntry['provider_access'][0]['provider_id']);
        $this->assertSame('manager', $staffEntry['provider_access'][0]['role']);
        $this->assertSame('location_scoped', $staffEntry['provider_access'][0]['authority_scope']);
        $this->assertCount(1, $staffEntry['provider_access'][0]['locations']);
        $this->assertSame($locB1->id, $staffEntry['provider_access'][0]['locations'][0]['id']);
        $this->assertSame('Uptown Main', $staffEntry['provider_access'][0]['locations'][0]['name']);
        $this->assertSame([], $staffEntry['specialist_assignments']);
    }

    public function test_associates_specialist_assignments_separately_from_provider_users(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Spec Org']);
        $provider = $this->createProviderForOrg($org, 'Spec Studio');

        [$specialist, $specialistAccount] = $this->createSpecialistAccount('Maya Stylist');
        $specMembership = $this->orgService->addMember($org, $specialistAccount, OrganizationMembership::ROLE_MEMBER);

        SpecialistAssignment::create([
            'specialist_id'   => $specialist->id,
            'provider_id'     => $provider->id,
            'role'            => 'SENIOR_SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
            'is_primary'      => true,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/organization/people/provider-access');

        $response->assertStatus(200);
        $people = collect($response->json('people'))->keyBy('membership_id');

        $specEntry = $people->get($specMembership->id);
        $this->assertNotNull($specEntry);
        $this->assertSame([], $specEntry['provider_access']);
        $this->assertCount(1, $specEntry['specialist_assignments']);
        $this->assertSame($provider->id, $specEntry['specialist_assignments'][0]['provider_id']);
        $this->assertSame('Spec Studio', $specEntry['specialist_assignments'][0]['provider_name']);
        $this->assertSame('SENIOR_SPECIALIST', $specEntry['specialist_assignments'][0]['role']);
        $this->assertSame('ACTIVE', $specEntry['specialist_assignments'][0]['status']);
    }

    public function test_excludes_other_organization_providers_and_cross_provider_locations(): void
    {
        $ownerA = User::factory()->create();
        $orgA = $this->orgService->createForBusinessOwner($ownerA, ['name' => 'Org A']);
        $providerA = $this->createProviderForOrg($orgA, 'Org A Salon');
        $locA = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Org A Loc']);

        $ownerB = User::factory()->create();
        $orgB = $this->orgService->createForBusinessOwner($ownerB, ['name' => 'Org B']);
        $providerB = $this->createProviderForOrg($orgB, 'Org B Salon');
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Org B Loc']);

        // Shared user belongs to both Org A and Org B, with ProviderUser in both
        $sharedUser = User::factory()->create();
        $membershipA = $this->orgService->addMember($orgA, $sharedUser, OrganizationMembership::ROLE_MEMBER);
        $this->orgService->addMember($orgB, $sharedUser, OrganizationMembership::ROLE_MEMBER);

        $puA = ProviderUser::factory()->create([
            'user_id'         => $sharedUser->id,
            'provider_id'     => $providerA->id,
            'role'            => 'staff',
            'authority_scope' => 'location_scoped',
        ]);
        ProviderUserLocation::create([
            'provider_user_id' => $puA->id,
            'location_id'      => $locA->id,
        ]);
        // Corrupt/cross-provider location row must NEVER leak
        ProviderUserLocation::create([
            'provider_user_id' => $puA->id,
            'location_id'      => $locB->id,
        ]);

        // ProviderUser in Org B must NEVER appear when querying Org A
        ProviderUser::factory()->create([
            'user_id'         => $sharedUser->id,
            'provider_id'     => $providerB->id,
            'role'            => 'manager',
            'authority_scope' => 'provider_wide',
        ]);

        // Shared specialist with assignments in both Org A and Org B
        [$specialist, $specialistAccount] = $this->createSpecialistAccount('Shared Spec');
        $specMembershipA = $this->orgService->addMember($orgA, $specialistAccount, OrganizationMembership::ROLE_MEMBER);
        $this->orgService->addMember($orgB, $specialistAccount, OrganizationMembership::ROLE_MEMBER);

        SpecialistAssignment::create([
            'specialist_id'   => $specialist->id,
            'provider_id'     => $providerA->id,
            'role'            => 'SPECIALIST',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);
        SpecialistAssignment::create([
            'specialist_id'   => $specialist->id,
            'provider_id'     => $providerB->id,
            'role'            => 'MANAGER',
            'employment_type' => 'EMPLOYEE',
            'status'          => 'ACTIVE',
        ]);

        $response = $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->getJson('/api/v1/organization/people/provider-access');

        $response->assertStatus(200)
            ->assertJsonPath('organization_id', $orgA->id);

        $people = collect($response->json('people'))->keyBy('membership_id');

        $userEntry = $people->get($membershipA->id);
        $this->assertNotNull($userEntry);
        $this->assertCount(1, $userEntry['provider_access']);
        $this->assertSame($providerA->id, $userEntry['provider_access'][0]['provider_id']);
        $this->assertCount(1, $userEntry['provider_access'][0]['locations']);
        $this->assertSame($locA->id, $userEntry['provider_access'][0]['locations'][0]['id']);

        $specEntry = $people->get($specMembershipA->id);
        $this->assertNotNull($specEntry);
        $this->assertCount(1, $specEntry['specialist_assignments']);
        $this->assertSame($providerA->id, $specEntry['specialist_assignments'][0]['provider_id']);
        $this->assertSame('SPECIALIST', $specEntry['specialist_assignments'][0]['role']);
    }
}
