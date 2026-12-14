<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationSchedule;
use App\Models\OnboardingSession;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PR-2 implementation regression coverage for the authorized corrections:
 *
 *  - D2  authoritative completion slug + safe repeated completion
 *  - D3  typed 403 codes with recovery paths (no dead ends, no redirects
 *        into foreign workspaces)
 *  - D4  duplicate-creation protection: completion is idempotent at both the
 *        endpoint and service layer (no duplicate Org/Provider/Location/
 *        membership/subscription)
 *  - D5  primary Location is mandatory before completion; coordinates stay
 *        optional and are never fabricated
 *  - D7  post-onboarding branch creation through the canonical service with
 *        authority, ownership and BRANCH capacity enforcement
 *  - D9  canonical scene cursor: validated, persisted and resumed
 */
class Pr2CorrectionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'BusinessCategorySeeder']);

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function planWithBranchLimit(int $branches): Plan
    {
        $plan = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'PR2 Branch Plan',
            'slug'          => 'pr2-branch-plan-' . uniqid(),
            'monthly_price' => 0,
            'yearly_price'  => 0,
            'is_active'     => true,
        ]);

        PlanEntitlement::create([
            'plan_id'       => $plan->id,
            'resource_code' => 'BRANCH',
            'limit'         => $branches,
            'reset_period'  => 'never',
            'is_active'     => true,
        ]);

        return $plan;
    }

    private function grantStaffSeats(Plan $plan, int $seats): Plan
    {
        PlanEntitlement::create([
            'plan_id'       => $plan->id,
            'resource_code' => 'STAFF_SEAT',
            'limit'         => $seats,
            'reset_period'  => 'never',
            'is_active'     => true,
        ]);

        return $plan;
    }

    private function onboardingDraft(Plan $plan, bool $withAddress = true): array
    {
        $business = [
            'name'     => 'PR2 Test Salon',
            'category' => 'hair_salon',
            'phone'    => '+256700000001',
            'email'    => 'pr2-owner@example.com',
        ];

        if ($withAddress) {
            $business['address'] = '10 PR2 Test Road';
        }

        return [
            'business'   => $business,
            'membership' => ['plan_id' => $plan->id],
            'wallet'     => [
                'openingHours' => [
                    'monday'    => ['open' => '09:00', 'close' => '18:00'],
                    'tuesday'   => ['open' => '09:00', 'close' => '18:00'],
                    'wednesday' => ['open' => '09:00', 'close' => '18:00'],
                    'thursday'  => ['open' => '09:00', 'close' => '18:00'],
                    'friday'    => ['open' => '09:00', 'close' => '18:00'],
                    'saturday'  => ['open' => '10:00', 'close' => '16:00'],
                    'sunday'    => ['open' => '10:00', 'close' => '14:00'],
                ],
            ],
        ];
    }

    /**
     * Complete onboarding through the real service and return the owner.
     */
    private function onboardOwner(Plan $plan): User
    {
        $user = User::factory()->create(['status' => 'registered']);

        app(OnboardingService::class)->complete($user, $this->onboardingDraft($plan));

        return $user->fresh();
    }

    private function createOrganizationWithProvider(User $owner): array
    {
        $salonType = ProviderType::where('key', 'salon')->firstOrFail();

        $org = Organization::create([
            'id'            => (string) Str::uuid(),
            'name'          => 'PR2 Second Org',
            'slug'          => 'pr2-second-org-' . uniqid(),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => 'active',
            'owner_user_id' => $owner->id,
        ]);

        OrganizationMembership::create([
            'id'              => (string) Str::uuid(),
            'organization_id' => $org->id,
            'user_id'         => $owner->id,
            'role'            => OrganizationMembership::ROLE_OWNER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $provider = Provider::create([
            'id'                => (string) Str::uuid(),
            'organization_id'   => $org->id,
            'provider_type_id'  => $salonType->id,
            'display_name'      => 'PR2 Second Salon',
            'slug'              => 'pr2-second-salon-' . uniqid(),
            'status'            => 'active',
            'active'            => true,
        ]);

        return [$org, $provider];
    }

    // ─────────────────────────────────────────────────────────────────────
    // D2 + D4 — authoritative slug, repeated completion, no duplicates
    // ─────────────────────────────────────────────────────────────────────

    public function test_completion_returns_authoritative_slug_and_replay_creates_nothing(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $user = User::factory()->create(['status' => 'registered']);

        OnboardingSession::create([
            'user_id'      => $user->id,
            'current_step' => 'membership',
            'draft_data'   => $this->onboardingDraft($plan),
        ]);

        // First completion: 201 with the server-authoritative workspace slug.
        $first = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/onboarding/complete');

        $first->assertStatus(201);
        $slug = $first->json('slug');
        $this->assertNotEmpty($slug, 'Completion must return an authoritative slug');
        $this->assertSame(Provider::first()->slug, $slug, 'The slug must be the created Provider slug');

        // Repeated completion through the endpoint is a safe no-op (400).
        // A fresh instance models a real new request (no stale relation cache).
        $second = $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/onboarding/complete');
        $second->assertStatus(400);

        // A direct service replay (interrupted navigation double-submit) must
        // reuse the existing workspace instead of provisioning another one.
        app(OnboardingService::class)->complete($user->fresh(), $this->onboardingDraft($plan));

        $this->assertSame(1, Provider::count(), 'No duplicate Provider');
        $this->assertSame(1, Organization::count(), 'No duplicate Organization');
        $this->assertSame(1, OrganizationMembership::count(), 'No duplicate membership');
        $this->assertSame(1, Subscription::count(), 'No duplicate subscription/trial');
        $this->assertSame(1, Location::count(), 'No duplicate primary Location');
        $this->assertSame(1, Location::where('is_primary', true)->count(), 'Exactly one primary Location');
    }

    // ─────────────────────────────────────────────────────────────────────
    // D5 — address mandatory, coordinates optional and never fabricated
    // ─────────────────────────────────────────────────────────────────────

    public function test_completion_without_address_is_a_422_and_creates_nothing(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $user = User::factory()->create(['status' => 'registered']);

        OnboardingSession::create([
            'user_id'      => $user->id,
            'current_step' => 'membership',
            'draft_data'   => $this->onboardingDraft($plan, withAddress: false),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/onboarding/complete')
            ->assertStatus(422)
            ->assertJsonValidationErrors('salon.address');

        $this->assertSame(0, Provider::count());
        $this->assertSame(0, Organization::count());
        $this->assertSame(0, Location::count());
    }

    public function test_completion_with_address_but_no_coordinates_keeps_coordinates_null(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $owner = $this->onboardOwner($plan);

        $location = Location::where('provider_id', $owner->providers()->first()->id)->firstOrFail();

        $this->assertTrue($location->is_primary);
        $this->assertNull($location->lat, 'Coordinates are optional and must never be fabricated');
        $this->assertNull($location->lng, 'Coordinates are optional and must never be fabricated');
    }

    // ─────────────────────────────────────────────────────────────────────
    // D9 — canonical scene cursor: validated, persisted, resumed
    // ─────────────────────────────────────────────────────────────────────

    public function test_scene_endpoint_validates_persists_and_resumes_the_canonical_scene(): void
    {
        $user = User::factory()->create(['status' => 'registered']);

        // A canonical scene id is accepted and persisted.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/onboarding/scene', ['scene' => 'business-profile'])
            ->assertStatus(200)
            ->assertJsonPath('current_scene', 'business-profile');

        // The session read returns the same resume cursor (server-backed
        // rehydration source for the wizard). Fresh instance = new request.
        $this->actingAs($user->fresh(), 'sanctum')
            ->getJson('/api/v1/onboarding')
            ->assertStatus(200)
            ->assertJsonPath('current_scene', 'business-profile');

        // A numeric index or unknown id is never accepted as a scene.
        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/onboarding/scene', ['scene' => '3'])
            ->assertStatus(422);

        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/onboarding/scene', ['scene' => 'not-a-scene'])
            ->assertStatus(422);
    }

    public function test_scene_endpoint_rejects_writes_after_completion(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $user = User::factory()->create(['status' => 'registered']);

        OnboardingSession::create([
            'user_id'      => $user->id,
            'current_step' => 'membership',
            'draft_data'   => $this->onboardingDraft($plan),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/onboarding/complete')
            ->assertStatus(201);

        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson('/api/v1/onboarding/scene', ['scene' => 'business-profile'])
            ->assertStatus(400);
    }

    // ─────────────────────────────────────────────────────────────────────
    // D7 — post-onboarding branch creation (authority, ownership, capacity)
    // ─────────────────────────────────────────────────────────────────────

    public function test_organization_can_add_a_branch_without_creating_a_new_provider(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $owner = $this->onboardOwner($plan);
        $provider = $owner->providers()->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/locations', [
                'provider_id' => $provider->id,
                'name'        => 'Second Branch',
                'address'     => '22 Branch Avenue',
                'city'        => 'Kampala',
            ])
            ->assertStatus(201)
            ->assertJsonPath('location.is_primary', false)
            ->assertJsonPath('location.provider_id', $provider->id);

        // A branch is a Location of an existing Provider — never a new
        // Provider, never a second Organization.
        $this->assertSame(1, Provider::count(), 'No new Provider per branch');
        $this->assertSame(1, Organization::count());
        $this->assertSame(2, Location::count());

        $branch = Location::where('name', 'Second Branch')->firstOrFail();
        $this->assertFalse($branch->is_primary);
        $this->assertSame(1, Location::where('provider_id', $provider->id)->where('is_primary', true)->count());

        // The branch inherits the primary Location's weekly schedule so it
        // can accept bookings immediately.
        $primarySchedules = LocationSchedule::where('location_id', $provider->locations()->where('is_primary', true)->first()->id)->count();
        $branchSchedules = LocationSchedule::where('location_id', $branch->id)->count();
        $this->assertGreaterThan(0, $primarySchedules);
        $this->assertSame($primarySchedules, $branchSchedules, 'Branch copies the primary schedule');
    }

    public function test_branch_creation_is_rejected_at_branch_capacity_without_discarding_data(): void
    {
        // Capacity of exactly one Location: the onboarding primary consumes it.
        $plan = $this->planWithBranchLimit(1);
        $owner = $this->onboardOwner($plan);
        $provider = $owner->providers()->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/locations', [
                'provider_id' => $provider->id,
                'name'        => 'Over Capacity Branch',
                'address'     => '99 Over Capacity Road',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'BRANCH_LIMIT_EXCEEDED')
            ->assertJsonPath('limit', 1)
            ->assertJsonPath('current', 1)
            ->assertJsonPath('remaining', 0);

        // Nothing was created and no capacity was granted.
        $this->assertSame(1, Location::count(), 'No branch may be created beyond capacity');
        $this->assertSame(1, Provider::count());
    }

    public function test_branch_creation_requires_organization_admin_authority(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $owner = $this->onboardOwner($plan);
        $provider = $owner->providers()->firstOrFail();

        $member = User::factory()->create(['status' => 'active']);
        OrganizationMembership::create([
            'id'              => (string) Str::uuid(),
            'organization_id' => $owner->providers()->firstOrFail()->organization_id,
            'user_id'         => $member->id,
            'role'            => OrganizationMembership::ROLE_MEMBER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/organization/locations', [
                'provider_id' => $provider->id,
                'name'        => 'Sneaky Branch',
                'address'     => '1 Unauthorized Lane',
            ])
            ->assertStatus(403);

        $this->assertSame(1, Location::count());
    }

    public function test_branch_creation_rejects_a_provider_outside_the_organization(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $owner = $this->onboardOwner($plan);

        [$foreignOrg, $foreignProvider] = $this->createOrganizationWithProvider(
            User::factory()->create(['status' => 'active'])
        );

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/locations', [
                'provider_id' => $foreignProvider->id,
                'name'        => 'Foreign Branch',
                'address'     => '1 Cross Tenant Road',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Provider not found in organization.');

        // The foreign tenant is untouched and the caller's org gained nothing.
        $this->assertSame(0, Location::where('provider_id', $foreignProvider->id)->count(), 'No location may leak into the foreign provider');
        $this->assertSame(1, Location::where('provider_id', $owner->providers()->firstOrFail()->id)->count());
        $this->assertSame($foreignOrg->id, $foreignProvider->fresh()->organization_id);
    }

    public function test_branch_creation_requires_an_address(): void
    {
        $plan = $this->planWithBranchLimit(3);
        $owner = $this->onboardOwner($plan);
        $provider = $owner->providers()->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/locations', [
                'provider_id' => $provider->id,
                'name'        => 'Addressless Branch',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('address');

        $this->assertSame(1, Location::count());
    }

    // ─────────────────────────────────────────────────────────────────────
    // D3 — typed 403 codes with recovery paths, never into foreign workspaces
    // ─────────────────────────────────────────────────────────────────────

    public function test_onboarding_required_403_is_typed_with_a_recovery_redirect(): void
    {
        $user = User::factory()->create(['status' => 'onboarding_started']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ONBOARDING_REQUIRED')
            ->assertJsonPath('redirect', '/onboarding');
    }

    public function test_provider_context_missing_403_is_typed_with_a_recovery_redirect(): void
    {
        $user = User::factory()->create(['status' => 'active']);

        // An active account with an Organization but no workspace yet.
        $org = Organization::create([
            'id'            => (string) Str::uuid(),
            'name'          => 'PR2 No Provider Org',
            'slug'          => 'pr2-no-provider-org-' . uniqid(),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => 'active',
            'owner_user_id' => $user->id,
        ]);

        OrganizationMembership::create([
            'id'              => (string) Str::uuid(),
            'organization_id' => $org->id,
            'user_id'         => $user->id,
            'role'            => OrganizationMembership::ROLE_OWNER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PROVIDER_CONTEXT_MISSING')
            ->assertJsonPath('redirect', '/onboarding');
    }

    public function test_unauthorized_provider_access_403_is_typed_and_never_redirects(): void
    {
        $salonType = ProviderType::where('key', 'salon')->firstOrFail();
        $user = User::factory()->create(['status' => 'active']);

        $org = Organization::create([
            'id'            => (string) Str::uuid(),
            'name'          => 'PR2 Access Org',
            'slug'          => 'pr2-access-org-' . uniqid(),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => 'active',
            'owner_user_id' => $user->id,
        ]);

        OrganizationMembership::create([
            'id'              => (string) Str::uuid(),
            'organization_id' => $org->id,
            'user_id'         => $user->id,
            'role'            => OrganizationMembership::ROLE_OWNER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $ownProvider = Provider::create([
            'id'               => (string) Str::uuid(),
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'PR2 Own Salon',
            'slug'             => 'pr2-own-salon-' . uniqid(),
            'status'           => 'active',
            'active'           => true,
        ]);

        $user->providers()->attach($ownProvider->id, [
            'id'             => (string) Str::uuid(),
            'role'           => 'owner',
            'authority_scope' => 'provider_wide',
            'created_at'     => now(),
        ]);

        // An existing Provider the caller does not belong to: access denied,
        // never redirected anywhere (least surprise, no foreign workspace).
        $foreignProvider = Provider::create([
            'id'               => (string) Str::uuid(),
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'PR2 Foreign Salon',
            'slug'             => 'pr2-foreign-salon-' . uniqid(),
            'status'           => 'active',
            'active'           => true,
        ]);

        $denied = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Organization-Id' => $org->id, 'X-Provider-Id' => $foreignProvider->id])
            ->getJson('/api/v1/bookings');

        $denied->assertStatus(403)
            ->assertJsonPath('code', 'PROVIDER_ACCESS_DENIED');
        $this->assertArrayNotHasKey('redirect', $denied->json(), 'Access denial must never redirect');

        // A Provider id that does not exist at all is an invalid context —
        // also typed, also without a redirect.
        $invalid = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Organization-Id' => $org->id, 'X-Provider-Id' => (string) Str::uuid()])
            ->getJson('/api/v1/bookings');

        $invalid->assertStatus(403)
            ->assertJsonPath('code', 'PROVIDER_CONTEXT_INVALID');
        $this->assertArrayNotHasKey('redirect', $invalid->json(), 'Invalid context must never redirect');
    }

    // ─────────────────────────────────────────────────────────────────────
    // D6 — access role, profession and job title are three independent concepts
    // ─────────────────────────────────────────────────────────────────────

    public function test_staff_store_rejects_access_role_submissions_outright(): void
    {
        $plan = $this->grantStaffSeats($this->planWithBranchLimit(3), 5);
        $owner = $this->onboardOwner($plan);

        // An access role (ProviderUser.role territory) submitted to the staff
        // endpoint is a contract violation — rejected, never silently dropped
        // or normalized into something the caller did not ask for.
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/staff', [
                'name' => 'Role Smuggler',
                'role' => 'owner',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->assertSame(0, \App\Models\Staff::count());
        $this->assertSame(
            1,
            \App\Models\ProviderUser::where('provider_id', $owner->providers()->first()->id)->count(),
            'No access grant may be created or modified by a staff submission'
        );
    }

    public function test_staff_store_persists_job_title_and_profession_without_granting_access(): void
    {
        $plan = $this->grantStaffSeats($this->planWithBranchLimit(3), 5);
        $owner = $this->onboardOwner($plan);
        $provider = $owner->providers()->firstOrFail();

        $profession = \App\Models\Profession::create([
            'name'      => 'Hair Stylist',
            'slug'      => 'hair-stylist-' . uniqid(),
            'is_active' => true,
        ]);

        $providerUsersBefore = \App\Models\ProviderUser::where('provider_id', $provider->id)->count();
        $usersBefore = \App\Models\User::count();

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/staff', [
                'name'         => 'Ada Stylist',
                'job_title'    => 'Senior Stylist',
                'profession_id' => $profession->id,
            ]);

        $response->assertStatus(201);
        $this->assertSame('Senior Stylist', $response->json('job_title'), 'Free-text job title is persisted verbatim');

        // The profession creates the canonical Specialist identity + assignment
        // (SPECIALIST relationship role) — never a User, never an access role.
        $staff = \App\Models\Staff::where('provider_id', $provider->id)->firstOrFail();
        $this->assertSame('Senior Stylist', $staff->job_title);

        $assignment = \App\Models\SpecialistAssignment::where('staff_id', $staff->id)->firstOrFail();
        $this->assertSame('SPECIALIST', $assignment->role);
        $this->assertNotNull($assignment->specialist_id);

        $this->assertSame(
            $providerUsersBefore,
            \App\Models\ProviderUser::where('provider_id', $provider->id)->count(),
            'Profession must never grant provider access'
        );
        $this->assertSame($usersBefore, \App\Models\User::count(), 'No fake User account may be created from a staff placeholder');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Owner-reported follow-ups — Settings roster + Operating Hours wiring
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The Settings roster (GET /providers/{slug}/specialists) must list a
     * member added during onboarding. Global specialist identities never
     * carry the legacy `specialists.provider_id` column (it stays NULL), so
     * the listing has to resolve membership through SpecialistAssignment —
     * the same canonical predicate the Specialists page effectively uses.
     */
    public function test_provider_specialists_listing_resolves_onboarding_team_through_assignments(): void
    {
        $plan = $this->grantStaffSeats($this->planWithBranchLimit(3), 5);
        $user = User::factory()->create(['status' => 'registered']);

        $draft = $this->onboardingDraft($plan);
        $draft['team'] = [[
            'name'            => 'Classic Jade',
            'assignment_role' => 'SPECIALIST',
        ]];

        app(OnboardingService::class)->complete($user, $draft);

        $provider  = Provider::where('display_name', 'PR2 Test Salon')->firstOrFail();
        $specialist = \App\Models\Specialist::where('name', 'Classic Jade')->firstOrFail();

        // The legacy tenant-ownership column is not how membership is stored.
        $this->assertNull($specialist->provider_id);

        $response = $this->getJson("/api/v1/providers/{$provider->slug}/specialists");
        $response->assertStatus(200);

        $entry = collect($response->json('specialists'))->firstWhere('name', 'Classic Jade');
        $this->assertNotNull($entry, 'Onboarding-added team member must appear in the provider specialists listing');
        $this->assertSame('SPECIALIST', $entry['pivot']['role'] ?? null, 'Provider-scoped assignment role must be exposed for the roster');
        $this->assertTrue($entry['pivot']['active'] ?? false);
    }

    /**
     * Operating hours configured during onboarding are persisted as ACTIVE
     * ProviderSchedule rows; the Settings → Operating Hours endpoint must
     * surface them (and echo provider_id so the page can load them).
     */
    public function test_onboarding_opening_hours_are_published_through_the_schedules_endpoint(): void
    {
        $plan  = $this->grantStaffSeats($this->planWithBranchLimit(3), 5);
        $owner = $this->onboardOwner($plan);
        $provider = Provider::where('display_name', 'PR2 Test Salon')->firstOrFail();

        $this->assertSame(
            7,
            \App\Models\ProviderSchedule::where('provider_id', $provider->id)->count(),
            'Onboarding must persist one provider schedule row per day'
        );

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/providers/{$provider->id}/schedules");

        $response->assertStatus(200)
            ->assertJsonPath('provider_id', $provider->id)
            ->assertJsonPath('publish_status', 'ACTIVE');

        $monday = collect($response->json('data'))->firstWhere('day_of_week', 'Monday');
        $this->assertNotNull($monday);
        $this->assertSame('09:00:00', $monday['open_time']);
        $this->assertSame('18:00:00', $monday['close_time']);
        $this->assertFalse((bool) $monday['is_closed']);
    }
}
