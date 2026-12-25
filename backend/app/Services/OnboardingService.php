<?php

namespace App\Services;

use App\Models\User;
use App\Models\BusinessCategory;
use App\Models\Location;
use App\Models\Specialist;
use App\Models\SpecialistAssignment;
use App\Models\Profession;
use App\Models\Staff;
use App\Models\Service;
use App\Models\PaymentMethod;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Services\MediaService;
use App\Support\RlsContext;
use App\Support\SeatLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Exception;

class OnboardingService
{
    protected MediaService $mediaService;
    protected LocationService $locationService;
    protected CapabilityResolver $capabilityResolver;

    public function __construct(
        MediaService $mediaService,
        ?LocationService $locationService = null,
        ?CapabilityResolver $capabilityResolver = null
    ) {
        $this->mediaService = $mediaService;
        $this->locationService = $locationService ?? app(LocationService::class);
        $this->capabilityResolver = $capabilityResolver ?? app(CapabilityResolver::class);
    }

    /**
     * Complete onboarding by creating all provider + location records in a
     * transaction.
     *
     * Idempotent and duplicate-safe (PR-2 D4): the principal row is locked for
     * the duration of the transaction, so concurrent completion requests are
     * serialized. A repeated request observes the records the first one
     * created and returns them instead of minting a second Organization,
     * Provider, primary Location, membership, subscription or trial record.
     */
    public function complete(User $user, array $onboardingData): Provider
    {
        // One canonical runtime connection for the whole completion: the
        // media_guard trigger and FORCE-RLS policies must see the Organization /
        // Provider rows this transaction creates, so every participating write
        // (including media uploads) shares one session and one transaction.
        $connectionName = RlsContext::connectionName();
        $previousDefault = DB::getDefaultConnection();
        DB::setDefaultConnection($connectionName);
        // Eloquent pins retrieved models to the connection they were hydrated
        // on (auth:sanctum resolves the principal on the default connection
        // before this method runs). Rebind it so its relation writes
        // (providers()->attach, status update, onboardingSession) execute on
        // the canonical session inside this transaction, not a stale one.
        $user->setConnection($connectionName);
        try {
            return DB::connection($connectionName)->transaction(function () use ($user, $onboardingData) {
            // Serialize completion for this principal. The lock is taken first
            // so a second, concurrent request cannot pass the checks below
            // while the first is still creating records.
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->first() ?? $user;

            $existingProvider = $lockedUser->providers()->first();
            if ($existingProvider) {
                // Already completed (or a concurrent request just finished):
                // replay the existing workspace, create nothing.
                return $existingProvider->load(['assignments.specialist', 'subscription', 'organization']);
            }

            $this->validateOnboardingData($onboardingData);

            \Log::info('Onboarding data:', $onboardingData);

            $businessData = $onboardingData['business'] ?? $onboardingData['salon'] ?? [];
            $walletData = $onboardingData['wallet'] ?? [];

            // Get business category from selected category slug
            $categorySlug = $businessData['category'] ?? null;
            $businessCategoryId = $this->getCategoryIdFromSlug($categorySlug);

            if (!$businessCategoryId) {
                throw new Exception('Invalid business category: ' . ($categorySlug ?? 'none'));
            }

            // Launch gate. The authoritative launch list is
            // config('onboarding.launch_business_categories'), surfaced through
            // BusinessCategory::isLaunchEnabled() (no second, hardcoded list).
            // A category may be registered and active in the database yet not be
            // offered for the current launch; such a category must not be
            // onboardable through a direct API request.
            if (!BusinessCategory::isLaunchEnabled($categorySlug)) {
                throw new Exception('Business category is not enabled for launch: ' . ($categorySlug ?? 'none'));
            }

            // Primary-location integrity (PR-2 D5). Every successfully
            // onboarded business must have a valid primary Location, so the
            // address is required up-front. Coordinates stay optional and are
            // never fabricated: they only enrich a location whose address the
            // owner actually supplied.
            $address = trim((string) ($businessData['address'] ?? ''));
            if ($address === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'salon.address' => 'A primary location address is required before onboarding can be completed.',
                ]);
            }

            // Determine provider type key from the selected business category.
            $providerType = $this->mapCategoryToProviderType($categorySlug);

            $registry = app(\App\Domain\Provider\ProviderTypeRegistry::class);

            // New onboarding creates new Providers, so the resolved type must
            // be available for registration (active) as well as supported.
            if (!$registry->isAvailableForNewRegistration($providerType)) {
                throw new \InvalidArgumentException(sprintf(
                    'Provider type "%s" is not available for new providers.',
                    $providerType
                ));
            }

            $providerTypeRecord = ProviderType::byKey($providerType)->first();

            if (!$providerTypeRecord) {
                throw new \InvalidArgumentException(sprintf(
                    'Provider type "%s" is not registered.',
                    $providerType
                ));
            }

            // Establish commercial Organization first (governance layer).
            // Duplicate protection: a principal that already owns an
            // Organization reuses it instead of minting a second one (each
            // Organization carries its own subscription and trial).
            $orgService = app(\App\Services\OrganizationService::class);
            $organization = \App\Models\Organization::query()
                ->where('owner_user_id', $lockedUser->id)
                ->whereNull('owner_specialist_account_id')
                ->first();

            if ($providerType === 'independent_specialist') {
                $organization = $organization ?? $orgService->createPersonalForSpecialistPrincipal($user, [
                    'name'  => $businessData['name'] ?? 'Independent Specialist',
                    'email' => $businessData['email'] ?? $user->email,
                    'phone' => $businessData['phone'] ?? $user->phone,
                ]);
            } else {
                $organization = $organization ?? $orgService->createForBusinessOwner($user, [
                    'name'        => $businessData['name'] ?? 'New Organization',
                    'email'       => $businessData['email'] ?? $user->email,
                    'phone'       => $businessData['phone'] ?? $user->phone,
                    'description' => $businessData['description'] ?? null,
                ]);
            }

            // Create Provider (business identity / tenant). provider_type_id is
            // canonical; the legacy type column is derived by the model.
            $provider = Provider::create([
                'organization_id'     => $organization->id,
                'provider_type_id'    => $providerTypeRecord->id,
                'status'              => 'active',
                'display_name'        => $businessData['name'] ?? 'New Business',
                'slug'                => $this->generateUniqueSlug($businessData['name'] ?? 'New Business'),
                'description'         => $businessData['description'] ?? null,
                'logo'                => null,
                'phone'               => $businessData['phone'] ?? null,
                'email'               => $businessData['email'] ?? null,
                'active'              => true,
                'business_category_id' => $businessCategoryId,
            ]);

            // Create the primary Location. The address was required above, so
            // a successfully onboarded business always has exactly one valid
            // primary Location; coordinates remain optional enrichment and are
            // never fabricated.
            $locationSlug = Str::slug(($businessData['name'] ?? 'location') . '-' . ($businessData['city'] ?? 'location'));
            if (DB::table('locations')->where('provider_id', $provider->id)->where('slug', $locationSlug)->count() > 0) {
                $locationSlug .= '-' . time();
            }

            $location = $this->locationService->createLocation($provider, [
                'name'          => $businessData['name'] ?? 'Primary Location',
                'slug'          => $locationSlug,
                'address'       => $address,
                'city'          => $businessData['city'] ?? null,
                'country'       => $businessData['country'] ?? null,
                'lat'           => $businessData['lat'] ?? null,
                'lng'           => $businessData['lng'] ?? null,
                'phone'         => $businessData['phone'] ?? null,
                'email'         => $businessData['email'] ?? null,
                'is_active'     => true,
                'opening_hours' => !empty($walletData['openingHours']) ? $walletData['openingHours'] : null,
                'timezone'      => $businessData['timezone'] ?? 'Africa/Kampala',
            ]);

            // Create canonical LocationSchedule records from opening_hours
            $this->createLocationSchedules($location, $walletData['openingHours'] ?? []);

            // Create canonical ProviderSchedule records for provider-level scheduling
            $this->createProviderSchedules($provider, $walletData['openingHours'] ?? []);

            // Create Provider booking config
            $bookingConfig = \App\Models\ProviderBookingConfig::firstOrCreate(
                ['provider_id' => $provider->id],
                [
                    'availability_policy'  => null,
                    'assignment_policy'    => null,
                    'payment_policy'       => null,
                    'cancellation_policy'  => null,
                    'approval_policy'      => null,
                    'booking_policy'       => null,
                ]
            );

            if (isset($walletData['appointmentDuration']) && !empty($walletData['appointmentDuration'])) {
                $currentBookingPolicy = $bookingConfig->booking_policy ?? [];
                $currentBookingPolicy['appointment_duration'] = (int) $walletData['appointmentDuration'];
                $bookingConfig->booking_policy = $currentBookingPolicy;
                $bookingConfig->save();
            }

            // Link user to provider as owner with provider-wide authority
            $user->providers()->attach($provider->id, [
                'id' => (string) Str::uuid(),
                'role' => 'owner',
                'authority_scope' => 'provider_wide'
            ]);
            $user->update(['status' => 'active']);

            // Upload logo
            if (!empty($businessData['logo']) && str_starts_with($businessData['logo'], 'data:image')) {
                $logoMedia = $this->mediaService->uploadFromBase64($businessData['logo'], [
                    'directory'   => 'providers/logos',
                    'provider_id' => $provider->id,
                    'alt_text'    => ($businessData['name'] ?? 'Provider') . ' logo',
                ]);
                $provider->update(['logo'=>$logoMedia->id]);
            }

            // Organization already established above and linked to provider

            // Create the trial subscription before the team is registered so
            // the provider's plan entitlements (STAFF_SEAT, BRANCH, …) are
            // resolvable by the authoritative CapabilityResolver while the team
            // is being created below. Previously the subscription was created
            // after the team, which let onboarding-created staff bypass the
            // plan's staff-seat limit entirely.
            $membershipData = $onboardingData['membership'] ?? [];
            if (!empty($membershipData)) {
                // Organization-owned trial, routed through SubscriptionService so
                // the subscription and the durable one-time trial-consumption
                // record are written identically here and on the
                // /membership/start-trial path. A brand-new Organization has
                // never consumed a trial, so eligibility always holds here.
                if (!$organization || empty($membershipData['plan_id'])) {
                    throw new Exception('A membership plan is required to start the trial during onboarding.');
                }

                app(SubscriptionService::class)->startTrialForOrganization(
                    $organization,
                    $membershipData['plan_id'],
                    SubscriptionService::TRIAL_DAYS
                );
            }

            // Register the initial team using the approved Specialist Global
            // Identity architecture:
            //   • Specialist      — the global identity (never tenant-owned:
            //                       specialists.provider_id is legacy and stays NULL).
            //   • Staff            — the provider-local operational record.
            //   • SpecialistAssignment — the canonical Specialist↔Provider
            //                       relationship, linked back to the Staff row.
            // All three are written inside the onboarding transaction whose
            // organization context was established when the Organization was
            // created, so RLS (specialist_tenant_insert, staff_tenant_isolation)
            // remains enforced.
            $teamData = $onboardingData['team'] ?? [];
            if (!empty($teamData) && is_array($teamData)) {
                // Serialize staff-seat allocation Organization-wide. STAFF_SEAT
                // quota is shared across every Provider beneath the Organization,
                // so the lock is keyed on the Organization (not the Provider) and
                // every staff-creation path contends on the same lock instead of
                // racing the seat check performed per member below.
                SeatLock::acquire($provider);

                foreach ($teamData as $teamMember) {
                    if (!is_array($teamMember)) continue;

                    // Same authoritative seat check used by StaffController:
                    // plan entitlement + purchased capacity versus eligible
                    // assignments, via CapabilityResolver. Enterprise's unlimited
                    // entitlement (-1) is honoured by canAdd(). The check runs
                    // inside the onboarding transaction and before each insert,
                    // so it is re-evaluated against the assignments created in
                    // this same transaction (no double counting, no overshoot).
                    if (!$this->capabilityResolver->canAdd($provider->id, 'STAFF_SEAT')) {
                        throw new Exception('Staff limit reached for the selected plan.');
                    }

                    $specialist = Specialist::create([
                        'name'          => $teamMember['name'] ?? 'Team Member',
                        'phone'         => $teamMember['phone'] ?? null,
                        'email'         => $teamMember['email'] ?? null,
                        'specialties'   => $teamMember['specializations'] ?? [],
                        'photo_media_id'=> null,
                        'active'        => true,
                    ]);

                    $photoMediaId = null;
                    if (!empty($teamMember['photo']) && str_starts_with($teamMember['photo'], 'data:image')) {
                        $photoMedia = $this->mediaService->uploadFromBase64($teamMember['photo'], [
                            'directory'   => 'specialists/photos',
                            'new_specialist' => $specialist,
                            'provider_id' => $provider->id,
                            'alt_text'    => $teamMember['name'] ?? 'Specialist photo',
                        ]);
                        $photoMediaId = $photoMedia->id;
                        // NOTE: photo_media_id is deliberately NOT written here.
                        // specialists RLS (specialist_assignment_select /
                        // specialist_tenant_update_unclaimed) only makes the row
                        // visible/updatable once the ACTIVE SpecialistAssignment
                        // exists, so a pre-assignment update would silently
                        // affect 0 rows and record_media_slot()'s staff-portrait
                        // branch would then fail on s.photo_media_id = m.id
                        // ("Media assignment denied"). Written below, after the
                        // assignment is created.
                    }

                    // Specialist = global identity (no tenant ownership column).
                    // Profession = the craft chosen from the DB-backed professions
                    // reference in the team step. Persisted on the canonical
                    // profession_specialist pivot (is_primary) so the specialist's
                    // craft survives onboarding. Unknown/absent ids are ignored.
                    $professionId = $teamMember['profession_id'] ?? null;
                    if ($professionId && Profession::whereKey($professionId)->exists()) {
                        $specialist->professions()->attach($professionId, ['is_primary' => true]);
                    }

                    // Staff = provider-local operational record.
                    $staff = Staff::create([
                        'provider_id'     => $provider->id,
                        'location_id'     => $location?->id,
                        'name'            => $teamMember['name'] ?? 'Team Member',
                        'phone'           => $teamMember['phone'] ?? null,
                        'email'           => $teamMember['email'] ?? null,
                        // Business-specific designation (display only); never
                        // an authorization role.
                        'job_title'       => $teamMember['job_title'] ?? null,
                        'photo'           => null,
                        'active'          => true,
                        'commission_rate' => $teamMember['commission_rate'] ?? 0,
                    ]);

                    // SpecialistAssignment = canonical relationship + local link.
                    // Two independent inputs are honoured:
                    //   • assignment_role — an explicit, canonical assignment
                    //     role chosen in the wizard. Validated strictly: an
                    //     unknown value is a contract error, never silently
                    //     reinterpreted.
                    //   • role — the legacy craft / display label (e.g.
                    //     "Stylist"), mapped to the canonical set exactly as
                    //     SpecialistController::updateAssignment does. Kept for
                    //     drafts saved before the explicit field existed.
                    $assignmentRole = array_key_exists('assignment_role', $teamMember)
                        ? $this->canonicalAssignmentRole($teamMember['assignment_role'])
                        : $this->normalizeAssignmentRole($teamMember['role'] ?? null);

                    SpecialistAssignment::create([
                        'specialist_id'   => $specialist->id,
                        'staff_id'        => $staff->id,
                        'provider_id'     => $provider->id,
                        'location_id'     => $location?->id,
                        'role'            => $assignmentRole,
                        'employment_type' => 'EMPLOYEE',
                        'commission_rate' => $teamMember['commission_rate'] ?? 0,
                        'is_primary'      => true,
                        'status'          => 'ACTIVE',
                        'starts_at'       => now(),
                    ]);
                    if ($photoMediaId) {
                        // The ACTIVE assignment now exists, so the specialists
                        // RLS policies make the row visible and updatable and
                        // the write persists (specialist sync_media trigger
                        // registers the specialist-owned usage row).
                        $specialist->update(['photo_media_id'=>$photoMediaId]);
                        DB::selectOne("select set_config('app.onboarding_portrait',?,true)",[$photoMediaId]);
                        $staff->update(['photo'=>$photoMediaId]);
                        DB::selectOne("select set_config('app.onboarding_portrait','',true)");
                    }
                }
            }

            // Create services
            $servicesData = $onboardingData['services'] ?? [];
            if (!empty($servicesData) && is_array($servicesData)) {
                foreach ($servicesData as $service) {
                    if (!is_array($service)) continue;
                    if (empty($service['enabled']) || empty($service['price'])) continue;

                    Service::create([
                        'provider_id' => $provider->id,
                        'name'        => $service['name'] ?? 'Service',
                        'description' => $service['description'] ?? null,
                        'duration'    => (int)($service['duration'] ?? 30),
                        'price'       => (int)($service['price'] ?? 0),
                        'category'    => $service['category'] ?? null,
                        'active'      => $service['enabled'] ?? true,
                    ]);
                }
            }

            // Create payment methods
            $paymentMethods = $walletData['paymentMethods'] ?? [];
            if (!empty($paymentMethods) && is_array($paymentMethods)) {
                foreach ($paymentMethods as $methodId) {
                    $displayName = match ($methodId) {
                        'mtn'    => 'MTN Mobile Money',
                        'airtel' => 'Airtel Money',
                        'card'   => 'Card',
                        default  => 'Cash',
                    };
                    // wallet.paymentMethods carries provider identifiers
                    // (cash/mtn/airtel/card); payment_methods.type must hold
                    // the canonical channel type enforced by
                    // payment_methods_type_check. The identifier stays in
                    // `provider`, matching PaymentMethodController/Transaction
                    // workflows.
                    $type = match ($methodId) {
                        'mtn', 'airtel' => 'mobile_money',
                        'card'          => 'card',
                        default         => 'cash',
                    };
                    PaymentMethod::create([
                        'provider_id'  => $provider->id,
                        'provider'     => $methodId,
                        'type'         => $type,
                        'display_name' => $displayName,
                        'is_primary'   => false,
                    ]);
                }
            }

            // Mark onboarding complete
            $user->onboardingSession()->update([
                'completed'    => true,
                'current_step' => 'completed',
            ]);

            // Specialists are no longer tenant-owned via specialists.provider_id,
            // so the team is exposed through the canonical assignment relation.
            return $provider->load(['assignments.specialist', 'subscription', 'organization']);
            });
        } finally {
            DB::setDefaultConnection($previousDefault);
        }
    }

    /**
     * Validate onboarding data structure
     */
    protected function validateOnboardingData(array $data): void
    {
        $businessData = $data['business'] ?? $data['salon'] ?? [];
        if (empty($businessData['name'])) {
            throw new Exception('Business name is required');
        }
    }

    /**
     * Generate unique slug for provider
     */
    private function generateUniqueSlug(string $name): string
    {
        $slug = Str::slug($name);
        $slug = preg_replace('/-+/', '-', $slug);
        $slug = trim($slug, '-');

        if (empty($slug)) {
            $slug = 'provider-' . time();
        }

        $originalSlug = $slug;
        $counter      = 1;

        while (Provider::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter++;
        }

        return $slug;
    }

    /**
     * Get category ID from slug
     */
    private function getCategoryIdFromSlug(?string $slug): ?string
    {
        if (!$slug) return null;
        $category = DB::table('business_categories')->where('slug', $slug)->first();
        return $category ? $category->id : null;
    }

    /**
     * Map an onboarding team-role label to the canonical assignment-role set.
     *
     * The label captured in the onboarding team step (e.g. "Stylist", "Barber",
     * "Manager") is a craft / display value, not an authorization role. It is
     * mapped to the canonical assignment roles used everywhere else
     * (OWNER, MANAGER, SENIOR_SPECIALIST, SPECIALIST, TRAINEE) so the stored
     * assignment role never diverges from the rest of the system. Unknown or
     * craft-only labels fall back to SPECIALIST.
     */
    private function normalizeAssignmentRole(?string $role): string
    {
        $normalized = strtolower(trim((string) $role));

        $roleMap = [
            'owner'             => 'OWNER',
            'manager'           => 'MANAGER',
            'senior_specialist' => 'SENIOR_SPECIALIST',
            'specialist'        => 'SPECIALIST',
            'staff'             => 'SPECIALIST',
            'receptionist'      => 'SPECIALIST',
            'trainee'           => 'TRAINEE',
        ];

        return $roleMap[$normalized] ?? 'SPECIALIST';
    }

    /**
     * Validate an explicitly submitted assignment role against the canonical
     * set. Used when the caller states the role deliberately (the wizard's
     * "role in the business" select): anything else is rejected instead of
     * being silently normalised into a different authority level.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function canonicalAssignmentRole(mixed $role): string
    {
        $canonical = ['OWNER', 'MANAGER', 'SENIOR_SPECIALIST', 'SPECIALIST', 'TRAINEE'];
        $normalized = strtoupper(trim((string) $role));

        if (!in_array($normalized, $canonical, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'team.role' => 'Invalid assignment role.',
            ]);
        }

        return $normalized;
    }

    /**
     * Map category slug to a stable Provider Type key.
     * BusinessCategory is the authoritative business-kind classification; this
     * reads provider_type from the business_categories table. The legacy
     * category-slug fallbacks are retained only as compatibility mappings for
     * environments where those categories have not been seeded yet.
     *
     * @throws \InvalidArgumentException When the category or provider type is unknown.
     */
    private function mapCategoryToProviderType(?string $categorySlug): string
    {
        if (!$categorySlug) {
            throw new \InvalidArgumentException('A business category is required to determine the provider type.');
        }

        // Read provider_type from business_categories table
        $category = DB::table('business_categories')->where('slug', $categorySlug)->first();

        if ($category && $category->provider_type) {
            $providerType = $category->provider_type;
        } else {
            // Compatibility mappings expressed as stable Provider Type keys.
            // No Provider::TYPE_* constants and no implicit salon default.
            $providerType = match ($categorySlug) {
                'spa' => 'spa',
                'beauty-school' => 'beauty_school',
                'mobile-team' => 'mobile_team',
                'independent-specialist' => 'independent_specialist',
                default => null,
            };
        }

        if (!$providerType) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown business category "%s" cannot be mapped to a provider type.',
                $categorySlug
            ));
        }

        // Validate against the registry so unknown types fail explicitly.
        app(\App\Domain\Provider\ProviderTypeRegistry::class)->for($providerType);

        return $providerType;
    }

    /**
     * Create canonical LocationSchedule records from opening_hours JSON
     * Maps frontend day IDs (monday, tuesday, etc.) to LocationSchedule day_of_week format
     */
    private function createLocationSchedules(Location $location, array $openingHours): void
    {
        $dayMap = [
            'monday' => 'Monday',
            'tuesday' => 'Tuesday',
            'wednesday' => 'Wednesday',
            'thursday' => 'Thursday',
            'friday' => 'Friday',
            'saturday' => 'Saturday',
            'sunday' => 'Sunday',
        ];

        $workingDays = array_keys($openingHours);

        foreach ($dayMap as $frontendDay => $scheduleDay) {
            if (in_array($frontendDay, $workingDays) && isset($openingHours[$frontendDay])) {
                $hours = $openingHours[$frontendDay];
                \App\Models\LocationSchedule::updateOrCreate(
                    [
                        'location_id' => $location->id,
                        'day_of_week' => $scheduleDay,
                    ],
                    [
                        'open_time' => $hours['open'] . ':00',
                        'close_time' => $hours['close'] . ':00',
                        'is_closed' => false,
                    ]
                );
            } else {
                // Mark non-working days as closed
                \App\Models\LocationSchedule::updateOrCreate(
                    [
                        'location_id' => $location->id,
                        'day_of_week' => $scheduleDay,
                    ],
                    [
                        'open_time' => null,
                        'close_time' => null,
                        'is_closed' => true,
                    ]
                );
            }
        }
    }

    /**
     * Create canonical ProviderSchedule records from opening_hours JSON
     * Maps frontend day IDs (monday, tuesday, etc.) to ProviderSchedule day_of_week integer format (0-6)
     */
    private function createProviderSchedules(Provider $provider, array $openingHours): void
    {
        $dayMap = [
            'monday' => 1,    // Carbon::MONDAY = 1
            'tuesday' => 2,
            'wednesday' => 3,
            'thursday' => 4,
            'friday' => 5,
            'saturday' => 6,
            'sunday' => 0,    // Carbon::SUNDAY = 0
        ];

        $workingDays = array_keys($openingHours);

        foreach ($dayMap as $frontendDay => $dayOfWeekInt) {
            if (in_array($frontendDay, $workingDays) && isset($openingHours[$frontendDay])) {
                $hours = $openingHours[$frontendDay];
                \App\Models\ProviderSchedule::updateOrCreate(
                    [
                        'provider_id' => $provider->id,
                        'day_of_week' => $dayOfWeekInt,
                    ],
                    [
                        'open_time' => $hours['open'] . ':00',
                        'close_time' => $hours['close'] . ':00',
                        'is_closed' => false,
                    ]
                );
            } else {
                // Mark non-working days as closed
                \App\Models\ProviderSchedule::updateOrCreate(
                    [
                        'provider_id' => $provider->id,
                        'day_of_week' => $dayOfWeekInt,
                    ],
                    [
                        'open_time' => '00:00:00',
                        'close_time' => '00:00:00',
                        'is_closed' => true,
                    ]
                );
            }
        }
    }

    /**
     * Provision an additional operational Provider inside an existing
     * Organization without creating a new Organization, subscription, or trial.
     *
     * Reuses the same category/provider-type validation, primary-location
     * integrity, schedule seeding, and booking-config initialization as
     * onboarding, while enforcing the Organization's existing BRANCH capacity
     * under an Organization row lock.
     *
     * @return Provider|null null when the Organization's BRANCH entitlement is exhausted
     */
    public function provisionAdditionalProvider(
        \App\Models\Organization $organization,
        ?User $actor,
        array $data
    ): ?Provider {
        $categorySlug = $data['category_slug'] ?? null;
        $businessCategoryId = $this->getCategoryIdFromSlug($categorySlug);

        if (!$businessCategoryId) {
            throw new \InvalidArgumentException('Invalid business category: ' . ($categorySlug ?? 'none'));
        }

        if (!BusinessCategory::isLaunchEnabled($categorySlug)) {
            throw new \InvalidArgumentException('Business category is not enabled for launch: ' . ($categorySlug ?? 'none'));
        }

        $address = trim((string) ($data['address'] ?? ''));
        if ($address === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'address' => 'A primary location address is required.',
            ]);
        }

        $providerType = $this->mapCategoryToProviderType($categorySlug);
        $registry = app(\App\Domain\Provider\ProviderTypeRegistry::class);

        if (!$registry->isAvailableForNewRegistration($providerType)) {
            throw new \InvalidArgumentException(sprintf(
                'Provider type "%s" is not available for new providers.',
                $providerType
            ));
        }

        $providerTypeRecord = ProviderType::byKey($providerType)->first();
        if (!$providerTypeRecord) {
            throw new \InvalidArgumentException(sprintf(
                'Provider type "%s" is not registered.',
                $providerType
            ));
        }

        return DB::transaction(function () use ($organization, $actor, $data, $businessCategoryId, $providerTypeRecord, $address) {
            $lockedOrg = \App\Models\Organization::query()
                ->whereKey($organization->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $existingProviderId = $lockedOrg->providers()->value('id');
            if ($existingProviderId && !$this->capabilityResolver->canAdd((string) $existingProviderId, 'BRANCH')) {
                return null;
            }

            $displayName = trim((string) ($data['name'] ?? 'New Business'));
            $provider = Provider::create([
                'organization_id'      => $lockedOrg->id,
                'provider_type_id'     => $providerTypeRecord->id,
                'business_category_id' => $businessCategoryId,
                'status'               => 'active',
                'display_name'         => $displayName,
                'slug'                 => $this->generateUniqueSlug($displayName),
                'description'          => $data['description'] ?? null,
                'phone'                => $data['phone'] ?? $lockedOrg->phone,
                'email'                => $data['email'] ?? $lockedOrg->email,
                'active'               => true,
            ]);

            $locationSlug = Str::slug($displayName . '-' . ($data['city'] ?? 'primary'));
            if (DB::table('locations')->where('provider_id', $provider->id)->where('slug', $locationSlug)->exists()) {
                $locationSlug .= '-' . time();
            }

            $openingHours = is_array($data['opening_hours'] ?? null) ? $data['opening_hours'] : [];

            $location = $this->locationService->createLocation($provider, [
                'name'          => $data['location_name'] ?? $displayName,
                'slug'          => $locationSlug,
                'address'       => $address,
                'city'          => $data['city'] ?? null,
                'country'       => $data['country'] ?? null,
                'lat'           => $data['lat'] ?? null,
                'lng'           => $data['lng'] ?? null,
                'phone'         => $data['phone'] ?? $provider->phone,
                'email'         => $data['email'] ?? $provider->email,
                'is_active'     => true,
                'opening_hours' => !empty($openingHours) ? $openingHours : null,
                'timezone'      => $data['timezone'] ?? 'Africa/Kampala',
            ]);

            $this->createLocationSchedules($location, $openingHours);
            $this->createProviderSchedules($provider, $openingHours);

            \App\Models\ProviderBookingConfig::firstOrCreate(
                ['provider_id' => $provider->id],
                [
                    'availability_policy' => null,
                    'assignment_policy'   => null,
                    'payment_policy'      => null,
                    'cancellation_policy' => null,
                    'approval_policy'     => null,
                    'booking_policy'      => null,
                ]
            );

            if ($actor instanceof User) {
                $actor->providers()->syncWithoutDetaching([
                    $provider->id => [
                        'id'              => (string) Str::uuid(),
                        'role'            => 'owner',
                        'authority_scope' => 'provider_wide',
                    ],
                ]);
            }

            $this->capabilityResolver->clearOrganizationCache($lockedOrg->id);

            return $provider->load(['primaryLocation', 'providerType', 'businessCategory']);
        });
    }
}
