<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Provider;
use App\Models\BusinessCategory;
use App\Models\OnboardingSession;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlanEntitlement;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\Subscription;
use App\Services\CapabilityResolver;
use App\Services\OnboardingService;
use App\Support\SeatLock;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessCategoryOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Seed business categories
        $this->artisan('db:seed', ['--class' => 'BusinessCategorySeeder']);
    }

    public function test_onboarding_persists_selected_business_category()
    {
        // Create a user
        $user = User::factory()->create();

        // Get a launch-enabled business category
        $hairSalonCategory = BusinessCategory::where('slug', 'hair_salon')->first();
        $this->assertNotNull($hairSalonCategory, 'Hair salon category should exist');

        // Simulate onboarding data with the launch-enabled category
        $onboardingData = [
            'business' => [
                'name' => 'Test Salon',
                'category' => 'hair_salon',
                'description' => 'A test salon',
                'phone' => '+1234567890',
                'email' => 'test@salon.com',
                'address' => '1 Test Street',
            ],
        ];

        // Complete onboarding
        $onboardingService = app(OnboardingService::class);
        $provider = $onboardingService->complete($user, $onboardingData);

        // Assert provider was created
        $this->assertNotNull($provider);
        $this->assertEquals('Test Salon', $provider->display_name);

        // Assert business_category_id was persisted
        $this->assertEquals($hairSalonCategory->id, $provider->business_category_id);

        // Assert the relationship works
        $this->assertNotNull($provider->businessCategory);
        $this->assertEquals('hair_salon', $provider->businessCategory->slug);
        $this->assertEquals('Hair Salon', $provider->businessCategory->name);
    }

    public function test_onboarding_fails_with_invalid_category_slug()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid business category: invalid-category');

        $user = User::factory()->create();

        $onboardingData = [
            'business' => [
                'name' => 'Test Business',
                'category' => 'invalid-category',
            ],
        ];

        $onboardingService = app(OnboardingService::class);
        $onboardingService->complete($user, $onboardingData);
    }

    public function test_onboarding_fails_with_null_category()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid business category: none');

        $user = User::factory()->create();

        $onboardingData = [
            'business' => [
                'name' => 'Test Business',
                'category' => null,
            ],
        ];

        $onboardingService = app(OnboardingService::class);
        $onboardingService->complete($user, $onboardingData);
    }

    /**
     * Launch gate: a category that is registered and active in the database
     * but NOT enabled for launch must be rejected by the onboarding completion
     * endpoint. A direct API request must not be able to onboard an unsupported
     * category.
     */
    public function test_launch_disabled_category_is_rejected_by_the_complete_endpoint()
    {
        // 'spa' is registered and active, but it is not a launch category.
        $this->assertNotNull(BusinessCategory::where('slug', 'spa')->first());

        $user = User::factory()->create();

        OnboardingSession::create([
            'user_id'      => $user->id,
            'current_step' => 'membership',
            'draft_data'   => [
                'business' => [
                    'name'     => 'Unsupported Spa',
                    'category' => 'spa',
                ],
            ],
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/onboarding/complete');

        $response->assertStatus(500)
            ->assertJsonPath('error', 'Business category is not enabled for launch: spa');

        $this->assertSame(0, Provider::count(), 'No provider may be created for a launch-disabled category');
    }

    /**
     * The launch gate must not over-block: a launch-enabled category is still
     * onboardable through the same endpoint.
     */
    public function test_launch_enabled_category_is_accepted_by_the_complete_endpoint()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(5);

        OnboardingSession::create([
            'user_id'      => $user->id,
            'current_step' => 'membership',
            'draft_data'   => [
                'business' => [
                    'name'     => 'API Salon',
                    'category' => 'hair_salon',
                    'address'  => '7 API Avenue',
                ],
                'membership' => ['plan_id' => $plan->id],
            ],
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/onboarding/complete');

        $response->assertStatus(201);
        $this->assertSame(1, Provider::count());
        $this->assertSame('hair_salon', Provider::first()->businessCategory->slug);
    }

    public function test_auth_response_includes_business_category()
    {
        // Create a user with a provider that has a business category
        $user = User::factory()->create();
        $spaCategory = BusinessCategory::where('slug', 'spa')->first();

        $provider = Provider::factory()->create([
            'business_category_id' => $spaCategory->id,
        ]);

        $user->providers()->attach($provider->id, ['id' => Str::uuid(), 'role' => 'owner']);

        // Login and get response
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertStatus(200);

        // Assert the response includes providers with businessCategory
        $responseData = $response->json();
        $this->assertArrayHasKey('user', $responseData);
        $this->assertArrayHasKey('providers', $responseData['user']);

        $providers = $responseData['user']['providers'];
        $this->assertNotEmpty($providers);

        $firstProvider = $providers[0];
        $this->assertArrayHasKey('business_category', $firstProvider);
        $this->assertEquals('spa', $firstProvider['business_category']['slug']);
    }

    public function test_provider_business_category_relationship()
    {
        $spaCategory = BusinessCategory::where('slug', 'spa')->first();

        $provider = Provider::factory()->create([
            'business_category_id' => $spaCategory->id,
        ]);

        // Test the relationship
        $this->assertNotNull($provider->businessCategory);
        $this->assertEquals($spaCategory->id, $provider->businessCategory->id);
        $this->assertEquals('spa', $provider->businessCategory->slug);
        $this->assertEquals('Therapist', $provider->businessCategory->default_specialist_label);
        $this->assertEquals('Treatment', $provider->businessCategory->default_appointment_label);
        $this->assertEquals('Guest', $provider->businessCategory->default_customer_term);
    }

    public function test_hair_salon_category_provides_correct_terminology()
    {
        $hairSalonCategory = BusinessCategory::where('slug', 'hair_salon')->first();
        $this->assertNotNull($hairSalonCategory);

        $provider = Provider::factory()->create([
            'business_category_id' => $hairSalonCategory->id,
        ]);

        $this->assertEquals('Stylist', $provider->businessCategory->default_specialist_label);
        $this->assertEquals('Stylists', $provider->businessCategory->default_specialist_plural);
        $this->assertEquals('Appointment', $provider->businessCategory->default_appointment_label);
        $this->assertEquals('Client', $provider->businessCategory->default_customer_term);
    }

    public function test_spa_category_provides_correct_terminology()
    {
        $spaCategory = BusinessCategory::where('slug', 'spa')->first();
        $this->assertNotNull($spaCategory);

        $provider = Provider::factory()->create([
            'business_category_id' => $spaCategory->id,
        ]);

        $this->assertEquals('Therapist', $provider->businessCategory->default_specialist_label);
        $this->assertEquals('Therapists', $provider->businessCategory->default_specialist_plural);
        $this->assertEquals('Treatment', $provider->businessCategory->default_appointment_label);
        $this->assertEquals('Guest', $provider->businessCategory->default_customer_term);
    }

    public function test_launch_filter_offers_only_launch_enabled_business_types()
    {
        // Every registered (active) category is still available in the database...
        $registeredSlugs = collect($this->getJson('/api/v1/business-categories')->json('data'))
            ->pluck('slug')->all();
        $this->assertContains('spa', $registeredSlugs);
        $this->assertContains('nail_studio', $registeredSlugs);

        // ...but the Business entry offers only the launch-enabled types.
        $launch = collect($this->getJson('/api/v1/business-categories?launch=1')->json('data'));

        $this->assertEqualsCanonicalizing(['hair_salon', 'barbershop'], $launch->pluck('slug')->all());
        $this->assertLessThan(count($registeredSlugs), $launch->count());

        $labels = $launch->pluck('launch_label', 'slug')->all();
        $this->assertSame('Salon', $labels['hair_salon']);
        $this->assertSame('Barbershop', $labels['barbershop']);
    }

    public function test_business_registration_is_provider_type_neutral()
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Neutral Owner',
            'email' => 'neutral.owner@example.com',
            'password' => 'password123',
            'journey' => 'business',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('journey', 'business')
            ->assertJsonPath('next_route', '/onboarding');

        // Registration must not imply a business type: no provider is created.
        $this->assertSame(0, Provider::count());
    }

    /**
     * Salon journey: Business → Salon → onboarding creates the right provider
     * type and registers staff through the Specialist Global Identity model.
     */
    public function test_salon_onboarding_journey_aligns_provider_and_staff()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(5);

        $provider = app(OnboardingService::class)->complete($user, [
            'business' => [
                'name' => 'Luxe Hair Studio',
                'category' => 'hair_salon',
                'address' => '1 Main Street',
                'city' => 'Kampala',
                'lat' => 0.3476,
                'lng' => 32.5825,
            ],
            'membership' => ['plan_id' => $plan->id],
            'services' => [
                ['name' => 'Signature Cut', 'price' => 30000, 'duration' => 45, 'enabled' => true],
            ],
            'team' => [
                ['name' => 'Ada Stylist', 'role' => 'Stylist', 'phone' => '+256700000001'],
            ],
        ]);

        // Correct business category and provider type were persisted.
        $this->assertSame('hair_salon', $provider->businessCategory->slug);
        $this->assertSame('salon', $provider->providerTypeKey());

        // Service setup survived onboarding (not reduced to profile-only).
        $this->assertSame(1, $provider->services()->count());

        // Staff registration uses the approved Specialist Global Identity model.
        $specialist = Specialist::where('name', 'Ada Stylist')->first();
        $this->assertNotNull($specialist);
        $this->assertNull($specialist->provider_id, 'Specialist is a global identity, not tenant-owned');

        $staff = Staff::where('provider_id', $provider->id)->first();
        $this->assertNotNull($staff, 'Staff is the provider-local operational record');

        $assignment = SpecialistAssignment::where('specialist_id', $specialist->id)
            ->where('provider_id', $provider->id)
            ->first();
        $this->assertNotNull($assignment, 'SpecialistAssignment is the canonical relationship');
        $this->assertSame($staff->id, $assignment->staff_id);
        $this->assertSame('ACTIVE', strtoupper($assignment->status));
        // The onboarding craft label ("Stylist") is normalized to the canonical
        // assignment role; the raw display string is never stored.
        $this->assertSame('SPECIALIST', $assignment->role);
    }

    /**
     * The onboarding team-role label is a craft / display value, never an
     * authorization role: every label is mapped to the canonical assignment
     * role set so the stored value can never diverge from the rest of the
     * system.
     */
    public function test_onboarding_normalizes_team_role_labels_to_canonical_assignment_roles()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(5);

        $provider = app(OnboardingService::class)->complete($user, [
            'business'   => ['name' => 'Role Map Studio', 'category' => 'hair_salon', 'address' => '2 Role Street'],
            'membership' => ['plan_id' => $plan->id],
            'team'       => [
                ['name' => 'The Owner', 'role' => 'Owner'],
                ['name' => 'The Manager', 'role' => 'Manager'],
                ['name' => 'The Stylist', 'role' => 'Stylist'],
                ['name' => 'The Receptionist', 'role' => 'Receptionist'],
            ],
        ]);

        $rolesBySpecialist = SpecialistAssignment::where('provider_id', $provider->id)
            ->get()
            ->mapWithKeys(fn ($assignment) => [$assignment->specialist->name => $assignment->role]);

        $this->assertSame('OWNER', $rolesBySpecialist['The Owner']);
        $this->assertSame('MANAGER', $rolesBySpecialist['The Manager']);
        $this->assertSame('SPECIALIST', $rolesBySpecialist['The Stylist']);
        $this->assertSame('SPECIALIST', $rolesBySpecialist['The Receptionist']);
    }

    /**
     * A team that fits the plan's STAFF_SEAT entitlement is accepted, and each
     * registered member consumes exactly one seat: onboarding reports the same
     * usage the entitlement layer sees (no double-counting, no double recording).
     */
    public function test_onboarding_allows_team_within_plan_seat_limit()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(3);

        $provider = app(OnboardingService::class)->complete($user, [
            'business'   => ['name' => 'Triple Seat Studio', 'category' => 'hair_salon', 'address' => '3 Seat Street'],
            'membership' => ['plan_id' => $plan->id],
            'team'       => [
                ['name' => 'Seat One', 'role' => 'Stylist'],
                ['name' => 'Seat Two', 'role' => 'Stylist'],
                ['name' => 'Seat Three', 'role' => 'Stylist'],
            ],
        ]);

        // Every registered member is one eligible assignment — no more, no less.
        $this->assertSame(3, SpecialistAssignment::where('provider_id', $provider->id)
            ->eligible()
            ->count());

        $resolver = app(CapabilityResolver::class);
        $this->assertSame(3, $resolver->usage($provider->id, 'STAFF_SEAT'));
        $this->assertSame(0, $resolver->remaining($provider->id, 'STAFF_SEAT'));
    }

    /**
     * Onboarding registers the initial team through the same STAFF_SEAT
     * entitlement gate as StaffController: a team that exceeds the plan's seat
     * allowance is rejected and the whole onboarding transaction rolls back.
     */
    public function test_onboarding_rejects_team_beyond_plan_seat_limit()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(1);

        try {
            app(OnboardingService::class)->complete($user, [
                'business'   => ['name' => 'Overbooked Studio', 'category' => 'hair_salon', 'address' => '4 Overbook Road'],
                'membership' => ['plan_id' => $plan->id],
                'team'       => [
                    ['name' => 'First Seat', 'role' => 'Stylist'],
                    ['name' => 'Second Seat', 'role' => 'Stylist'],
                ],
            ]);
            $this->fail('Expected onboarding to reject a team beyond the plan seat limit.');
        } catch (\Exception $exception) {
            $this->assertSame('Staff limit reached for the selected plan.', $exception->getMessage());
        }

        // The over-limit rejection rolls back the entire onboarding transaction.
        $this->assertSame(0, Provider::count(), 'No provider may be created when the seat limit is exceeded');
        $this->assertSame(0, Staff::count(), 'No staff record may survive the rolled-back onboarding');
        $this->assertSame(0, SpecialistAssignment::count(), 'No assignment may survive the rolled-back onboarding');
    }

    /**
     * Enterprise plans carry an unlimited STAFF_SEAT entitlement (-1). canAdd()
     * honours it, so a large initial team is accepted without a seat ceiling.
     */
    public function test_onboarding_honors_unlimited_staff_seats()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(-1);

        $provider = app(OnboardingService::class)->complete($user, [
            'business'   => ['name' => 'Unlimited Studio', 'category' => 'hair_salon', 'address' => '5 Unlimited Way'],
            'membership' => ['plan_id' => $plan->id],
            'team'       => [
                ['name' => 'Member One', 'role' => 'Stylist'],
                ['name' => 'Member Two', 'role' => 'Stylist'],
                ['name' => 'Member Three', 'role' => 'Stylist'],
                ['name' => 'Member Four', 'role' => 'Stylist'],
                ['name' => 'Member Five', 'role' => 'Stylist'],
            ],
        ]);

        $this->assertSame(5, SpecialistAssignment::where('provider_id', $provider->id)
            ->eligible()
            ->count());

        $resolver = app(CapabilityResolver::class);
        $this->assertSame(-1, $resolver->limit($provider->id, 'STAFF_SEAT'));
        $this->assertSame(-1, $resolver->remaining($provider->id, 'STAFF_SEAT'));
    }

    /**
     * Staff-seat allocation is serialized by a transaction-scoped, Organization-
     * keyed advisory lock (see App\Support\SeatLock). A second allocation for
     * the same Organization must wait for the lock instead of racing the seat
     * check, so concurrent staff creation cannot overshoot the shared limit.
     * Exercised with two connections, mirroring the established lock
     * concurrency tests.
     */
    public function test_seat_allocation_is_serialized_by_the_organization_advisory_lock()
    {
        $holderName = 'pgsql_seat_lock_holder';
        $workerName = 'pgsql_seat_lock_worker';

        foreach ([$holderName, $workerName] as $connectionName) {
            config([
                "database.connections.{$connectionName}" => config('database.connections.pgsql'),
            ]);
            DB::purge($connectionName);
        }

        $originalDefault = DB::getDefaultConnection();

        $owner = User::on($workerName)->create([
            'name'     => 'Seat Lock Owner',
            'email'    => 'seat-lock-owner-' . Str::lower(Str::random(10)) . '@example.com',
            'password' => bcrypt('secret'),
        ]);

        $organization = Organization::on($workerName)->create([
            'name'          => 'Seat Lock Org',
            'slug'          => 'seat-lock-org-' . Str::lower(Str::random(10)),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => Organization::STATUS_ACTIVE,
            'owner_user_id' => $owner->id,
        ]);

        $provider = Provider::on($workerName)->create([
            'organization_id' => $organization->id,
            'type'            => 'salon',
            'status'          => 'active',
            'display_name'    => 'Seat Lock Provider',
            'slug'            => 'seat-lock-provider-' . Str::lower(Str::random(10)),
            'email'           => 'seat-lock-' . Str::lower(Str::random(10)) . '@example.com',
            'active'          => true,
        ]);

        $lockKey = SeatLock::key($provider);
        $lockStatement = 'SELECT pg_advisory_xact_lock(hashtextextended(?::text, 0))';

        $holder = DB::connection($holderName);
        $worker = DB::connection($workerName);

        try {
            // Another transaction already holds this provider's seat-allocation lock.
            $holder->beginTransaction();
            $holder->statement($lockStatement, [$lockKey]);

            $worker->statement("SET lock_timeout = '750ms'");

            $blocked = false;
            $worker->beginTransaction();
            try {
                $worker->statement($lockStatement, [$lockKey]);
            } catch (QueryException $exception) {
                $blocked = true;
                $this->assertStringContainsString('lock timeout', strtolower($exception->getMessage()));
            } finally {
                if ($worker->transactionLevel() > 0) {
                    $worker->rollBack();
                }
            }

            $this->assertTrue($blocked, 'A concurrent seat allocation must wait on the organization advisory lock.');

            // Once the holder releases, the same lock is immediately available again.
            $holder->rollBack();
            $worker->statement('SET lock_timeout = 0');

            $acquiredAfterRelease = true;
            $worker->beginTransaction();
            try {
                $worker->statement($lockStatement, [$lockKey]);
            } catch (QueryException $exception) {
                $acquiredAfterRelease = false;
            } finally {
                if ($worker->transactionLevel() > 0) {
                    $worker->rollBack();
                }
            }

            $this->assertTrue($acquiredAfterRelease, 'The seat lock must be acquirable once released.');
        } finally {
            DB::setDefaultConnection($originalDefault);

            if ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }

            Provider::on($workerName)->where('id', $provider->id)->forceDelete();
            Organization::on($workerName)->where('id', $organization->id)->forceDelete();
            User::on($workerName)->where('id', $owner->id)->forceDelete();

            DB::purge($holderName);
            DB::purge($workerName);
        }
    }

    /**
     * Create a plan with a STAFF_SEAT entitlement, mirroring the shape used by
     * the capability resolver tests. -1 means unlimited (Enterprise).
     */
    private function createPlanWithStaffSeats(int $staffSeats): Plan
    {
        $plan = Plan::create([
            'provider_type' => 'salon',
            'name'          => 'Seat Test Plan',
            'slug'          => 'seat-test-plan-' . uniqid(),
            'monthly_price' => 0,
            'yearly_price'  => 0,
            'is_active'     => true,
        ]);

        PlanEntitlement::create([
            'plan_id'       => $plan->id,
            'resource_code' => 'STAFF_SEAT',
            'limit'         => $staffSeats,
            'reset_period'  => 'never',
            'is_active'     => true,
        ]);

        return $plan;
    }

    /**
     * Barbershop journey: same shared onboarding, distinct business category,
     * provider type still resolved from the selected category (never Salon).
     */
    public function test_barbershop_onboarding_journey_aligns_provider_and_staff()
    {
        $user = User::factory()->create();
        $plan = $this->createPlanWithStaffSeats(5);

        $provider = app(OnboardingService::class)->complete($user, [
            'business' => [
                'name' => 'Fade Factory',
                'category' => 'barbershop',
                'address' => '2 Market Road',
                'city' => 'Kampala',
                'lat' => 0.3476,
                'lng' => 32.5825,
            ],
            'membership' => ['plan_id' => $plan->id],
            'services' => [
                ['name' => 'Skin Fade', 'price' => 20000, 'duration' => 30, 'enabled' => true],
            ],
            'team' => [
                ['name' => 'Ben Barber', 'role' => 'Barber', 'phone' => '+256700000002'],
            ],
        ]);

        $this->assertSame('barbershop', $provider->businessCategory->slug);
        $this->assertSame('Barber', $provider->businessCategory->default_specialist_label);
        $this->assertSame('salon', $provider->providerTypeKey());

        $this->assertSame(1, $provider->services()->count());

        $specialist = Specialist::where('name', 'Ben Barber')->first();
        $this->assertNotNull($specialist);
        $this->assertNull($specialist->provider_id);

        $staff = Staff::where('provider_id', $provider->id)->first();
        $this->assertNotNull($staff);

        $assignment = SpecialistAssignment::where('specialist_id', $specialist->id)
            ->where('provider_id', $provider->id)
            ->first();
        $this->assertNotNull($assignment);
        $this->assertSame($staff->id, $assignment->staff_id);
    }
}
