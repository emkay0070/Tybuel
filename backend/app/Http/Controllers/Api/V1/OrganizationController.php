<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\OrganizationMembership;
use App\Models\ProviderUser;
use App\Models\SpecialistAccount;
use App\Models\SpecialistAssignment;
use App\Models\Staff;
use App\Models\User;
use App\Services\OrganizationContext;
use App\Services\OrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * OrganizationController exposes commercial Organization management.
 * Protected by auth.any (sanctum/specialist) and organization.context.
 */
class OrganizationController extends Controller
{
    protected OrganizationService $organizationService;
    protected OrganizationContext $organizationContext;

    public function __construct(
        OrganizationService $organizationService,
        OrganizationContext $organizationContext
    ) {
        $this->organizationService = $organizationService;
        $this->organizationContext = $organizationContext;
    }

    /**
     * Get the authenticated actor (User or SpecialistAccount).
     */
    protected function getAuthenticatedActor(): User|SpecialistAccount|null
    {
        return Auth::guard('sanctum')->user()
            ?? Auth::guard('specialist')->user()
            ?? Auth::user();
    }

    /**
     * Get the Organization for the authenticated principal's current context.
     */
    public function current(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json([
                'message' => 'No organization associated with your current context.',
            ], 404);
        }

        return response()->json([
            'organization' => $org->load(['providers.primaryLocation', 'providers.providerType']),
            'membership'   => $this->organizationContext->getMembership(),
            'context'      => $this->organizationContext->toArray(),
        ]);
    }

    /**
     * Update the current Organization's basic profile and contact information.
     * Requires Organization Owner or Admin authority.
     */
    public function update(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json([
                'message' => 'No organization associated with your current context.',
            ], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $validated = $request->validate([
            'name'        => 'sometimes|required|string|max:255',
            'email'       => 'sometimes|nullable|email|max:255',
            'phone'       => 'sometimes|nullable|string|max:50',
            'description' => 'sometimes|nullable|string|max:2000',
        ]);

        if ($validated === []) {
            return response()->json([
                'message' => 'At least one Organization profile field must be provided.',
            ], 422);
        }

        try {
            $updated = $this->organizationService->updateProfile($org, $validated);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'      => 'Organization profile updated successfully.',
            'organization' => $updated,
        ]);
    }

    /**
     * Get all operational Providers belonging to this Organization.
     */
    public function providers(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json([
                'message' => 'No organization found.',
            ], 404);
        }

        $providers = $org->providers()
            ->with(['primaryLocation', 'providerType'])
            ->get();

        return response()->json([
            'organization_id' => $org->id,
            'providers'       => $providers,
        ]);
    }

    /**
     * Get all operational Locations across this Organization's Providers.
     *
     * Scoped two ways: explicitly through the Organization's Providers (so the
     * result is correct even where the RLS session variable is absent, e.g. the
     * testing environment), and implicitly by the `locations` RLS policy
     * (`locations.provider_id → providers.organization_id`). Locations belonging
     * to another Organization can therefore never be returned.
     *
     * Read-only. Requires Organization admin authority, matching the Console.
     */
    public function locations(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $locations = Location::query()
            ->whereIn('provider_id', $org->providers()->select('id'))
            ->with(['provider.logoMedia', 'provider.providerType'])
            ->orderBy('name')
            ->get();

        return response()->json([
            'organization_id' => $org->id,
            'locations'       => $locations,
        ]);
    }

    /**
     * Create an additional Location (branch) for a Provider in this
     * Organization — the post-onboarding "Add branch" path (PR-2 D7).
     *
     * Enforced in this order:
     *   • Organization ownership (resolved from the caller's context) and
     *     explicit Provider association inside that Organization;
     *   • administrative Organization authority;
     *   • the BRANCH capability (plan limit + purchased add-on capacity),
     *     checked under the Provider row lock so concurrent creations cannot
     *     overshoot capacity;
     *   • primary-Location integrity (LocationService decides primary vs.
     *     non-primary; a caller-supplied flag is never trusted);
     *   • tenant isolation (organization.db_context + the locations RLS
     *     policy scope every row to this Organization).
     *
     * Never creates a Provider: a branch is a Location of an existing
     * Provider, exactly as the Organization → Providers → Locations model
     * defines it.
     */
    public function storeLocation(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $validated = $request->validate([
            'provider_id' => 'required|uuid|exists:providers,id',
            'name'        => 'required|string|max:120',
            // Address is required: a branch without one cannot be located by
            // a customer and would not satisfy the same primary-location
            // integrity rule enforced during onboarding.
            'address'     => 'required|string|max:255',
            'city'        => 'nullable|string|max:120',
            'country'     => 'nullable|string|max:120',
            'lat'         => 'nullable|numeric|between:-90,90',
            'lng'         => 'nullable|numeric|between:-180,180',
            'phone'       => 'nullable|string|max:40',
            'email'       => 'nullable|email',
            'timezone'    => 'nullable|string|max:64',
        ]);

        // Explicit Provider association within the active Organization: a
        // Provider belonging to another Organization can never be targeted.
        $provider = $org->providers()->whereKey($validated['provider_id'])->first();

        if (!$provider) {
            return response()->json(['message' => 'Provider not found in organization.'], 422);
        }

        $slug = $this->generateLocationSlug($provider->id, $validated['name'], $validated['city'] ?? null);

        $location = app(\App\Services\LocationService::class)->addBranch($provider, [
            'name'      => $validated['name'],
            'slug'      => $slug,
            'address'   => $validated['address'],
            'city'      => $validated['city'] ?? null,
            'country'   => $validated['country'] ?? null,
            'lat'       => $validated['lat'] ?? null,
            'lng'       => $validated['lng'] ?? null,
            'phone'     => $validated['phone'] ?? $provider->phone,
            'email'     => $validated['email'] ?? $provider->email,
            'timezone'  => $validated['timezone'] ?? 'Africa/Kampala',
            'is_active' => true,
        ]);

        if (!$location) {
            $resolver = app(\App\Services\CapabilityResolver::class);

            // Capacity exhausted: report the authoritative numbers and change
            // nothing. The intended branch is not provisioned and no
            // unauthorized capacity is granted; the caller keeps the entered
            // details and offers the existing add-on / upgrade options.
            return response()->json([
                'message'   => 'Branch limit reached for the current package.',
                'error'     => 'BRANCH_LIMIT_EXCEEDED',
                'limit'     => $resolver->limit($provider->id, 'BRANCH'),
                'current'   => $resolver->usage($provider->id, 'BRANCH'),
                'remaining' => $resolver->remaining($provider->id, 'BRANCH'),
            ], 403);
        }

        // Give the new branch the same weekly schedule as the primary
        // Location so it can accept bookings immediately instead of reading
        // as permanently closed.
        $this->copyPrimarySchedules($provider, $location);

        return response()->json([
            'message'  => 'Location created successfully',
            'location' => $location->fresh(),
        ], 201);
    }

    /**
     * Unique Location slug within the Provider (mirrors onboarding).
     */
    private function generateLocationSlug(string $providerId, string $name, ?string $city): string
    {
        $base = Str::slug(trim($name . ' ' . ($city ?? ''))) ?: 'location';
        $slug = $base;
        $counter = 1;

        while (Location::query()->where('provider_id', $providerId)->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $counter++;
        }

        return $slug;
    }

    /**
     * Copy the primary Location's weekly schedule onto a newly created branch.
     */
    private function copyPrimarySchedules(\App\Models\Provider $provider, Location $location): void
    {
        $primary = $provider->locations()->where('is_primary', true)->whereKeyNot($location->id)->first();

        if (!$primary) {
            return;
        }

        foreach (\App\Models\LocationSchedule::where('location_id', $primary->id)->get() as $schedule) {
            \App\Models\LocationSchedule::updateOrCreate(
                [
                    'location_id' => $location->id,
                    'day_of_week' => $schedule->day_of_week,
                ],
                [
                    'open_time' => $schedule->open_time,
                    'close_time' => $schedule->close_time,
                    'is_closed' => $schedule->is_closed,
                ]
            );
        }
    }

    /**
     * Get all members of this Organization (requires admin authority).
     */
    public function members(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $members = $org->memberships()
            ->with(['user:id,name,email,status', 'specialistAccount.specialist:id,name,email'])
            ->get()
            ->map(function (OrganizationMembership $membership) use ($org) {
                return array_merge($membership->toArray(), [
                    'is_designated_owner' => $membership->isDesignatedOwner($org),
                ]);
            });

        return response()->json([
            'organization_id' => $org->id,
            'members'         => $members,
        ]);
    }

    /**
     * Read-only operational Provider & Location access summary for Organization members.
     *
     * Scoped strictly to the server-resolved Organization and its owned Providers.
     * Keeps OrganizationMembership, ProviderUser, ProviderUserLocation, and
     * SpecialistAssignment independent — never infers or mutates access.
     */
    public function peopleProviderAccess(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $orgProviders = $org->providers()
            ->select(['id', 'display_name', 'slug'])
            ->get()
            ->keyBy('id');

        $memberships = $org->memberships()
            ->with(['specialistAccount:id,specialist_id'])
            ->get();

        $providerIds = $orgProviders->keys();
        $userIds = $memberships->pluck('user_id')->filter()->unique()->values();
        $specialistIds = $memberships
            ->map(fn (OrganizationMembership $m) => $m->specialistAccount?->specialist_id)
            ->filter()
            ->unique()
            ->values();

        $providerUsersByUser = ($providerIds->isNotEmpty() && $userIds->isNotEmpty())
            ? ProviderUser::query()
                ->whereIn('provider_id', $providerIds)
                ->whereIn('user_id', $userIds)
                ->with(['locationAuthorities.location:id,provider_id,name'])
                ->get()
                ->groupBy('user_id')
            : collect();

        $assignmentsBySpecialist = ($providerIds->isNotEmpty() && $specialistIds->isNotEmpty())
            ? SpecialistAssignment::query()
                ->whereIn('provider_id', $providerIds)
                ->whereIn('specialist_id', $specialistIds)
                ->get()
                ->groupBy('specialist_id')
            : collect();

        $people = $memberships->map(function (OrganizationMembership $membership) use (
            $orgProviders,
            $providerUsersByUser,
            $assignmentsBySpecialist
        ) {
            $providerAccess = [];
            if ($membership->user_id !== null) {
                $providerAccess = $providerUsersByUser
                    ->get($membership->user_id, collect())
                    ->map(function (ProviderUser $providerUser) use ($orgProviders) {
                        $provider = $orgProviders->get($providerUser->provider_id);
                        if (!$provider) {
                            return null;
                        }

                        // Provider-wide users have access to all locations of the Provider;
                        // do not fabricate ProviderUserLocation rows for them.
                        $locations = $providerUser->isProviderWide()
                            ? []
                            : $providerUser->locationAuthorities
                                ->map(fn ($auth) => $auth->location)
                                ->filter(fn ($loc) => $loc !== null && (string) $loc->provider_id === (string) $providerUser->provider_id)
                                ->map(fn ($loc) => [
                                    'id'   => $loc->id,
                                    'name' => $loc->name,
                                ])
                                ->values()
                                ->all();

                        return [
                            'provider_id'     => $provider->id,
                            'provider_name'   => $provider->display_name,
                            'provider_slug'   => $provider->slug,
                            'role'            => $providerUser->role,
                            'authority_scope' => $providerUser->authority_scope,
                            'locations'       => $locations,
                        ];
                    })
                    ->filter()
                    ->values()
                    ->all();
            }

            $specialistAssignments = [];
            $specialistId = $membership->specialistAccount?->specialist_id;
            if ($specialistId !== null) {
                $specialistAssignments = $assignmentsBySpecialist
                    ->get($specialistId, collect())
                    ->map(function (SpecialistAssignment $assignment) use ($orgProviders) {
                        $provider = $orgProviders->get($assignment->provider_id);
                        if (!$provider) {
                            return null;
                        }

                        return [
                            'provider_id'   => $provider->id,
                            'provider_name' => $provider->display_name,
                            'provider_slug' => $provider->slug,
                            'role'          => $assignment->role,
                            'status'        => $assignment->status,
                        ];
                    })
                    ->filter()
                    ->values()
                    ->all();
            }

            return [
                'membership_id'          => $membership->id,
                'provider_access'        => $providerAccess,
                'specialist_assignments' => $specialistAssignments,
            ];
        })->values()->all();

        return response()->json([
            'organization_id' => $org->id,
            'people'          => $people,
        ]);
    }

    /**
     * Unified read-only Organization Workforce Directory.
     *
     * Collects all people across the resolved Organization's governance layer
     * (OrganizationMembership) and its owned Providers (ProviderUser, Staff,
     * SpecialistAssignment), keyed strictly by verified database identity
     * (user:<id>, specialist:<id>, staff:<id>). Never merges by name or email,
     * and never infers or grants membership or access across layers.
     */
    public function workforce(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $orgProviders = $org->providers()
            ->select(['id', 'display_name', 'slug'])
            ->get()
            ->keyBy('id');

        $providerIds = $orgProviders->keys();

        $memberships = $org->memberships()
            ->with(['user:id,name,email,status', 'specialistAccount:id,specialist_id,email', 'specialistAccount.specialist:id,name,email'])
            ->get();

        $providerUsers = $providerIds->isNotEmpty()
            ? ProviderUser::query()
                ->whereIn('provider_id', $providerIds)
                ->with(['user:id,name,email,status', 'locationAuthorities.location:id,provider_id,name'])
                ->get()
            : collect();

        $staffRecords = $providerIds->isNotEmpty()
            ? Staff::query()
                ->whereIn('provider_id', $providerIds)
                ->with(['user:id,name,email,status', 'location:id,provider_id,name'])
                ->get()
            : collect();

        $specialistAssignments = $providerIds->isNotEmpty()
            ? SpecialistAssignment::query()
                ->whereIn('provider_id', $providerIds)
                ->with(['specialist:id,name,email', 'specialist.account:id,specialist_id,email'])
                ->get()
            : collect();

        $entries = [];

        $ensureEntry = function (string $key, string $identityType, ?string $name, ?string $email) use (&$entries): void {
            if (!isset($entries[$key])) {
                $entries[$key] = [
                    'id'                      => $key,
                    'identity_type'           => $identityType,
                    'name'                    => $name,
                    'email'                   => $email,
                    'organization_membership' => null,
                    'provider_access'         => [],
                    'staff_profiles'          => [],
                    'specialist_assignments'  => [],
                ];
                return;
            }

            if (empty($entries[$key]['name']) && !empty($name)) {
                $entries[$key]['name'] = $name;
            }
            if (empty($entries[$key]['email']) && !empty($email)) {
                $entries[$key]['email'] = $email;
            }
        };

        // 1. Organization memberships (User or SpecialistAccount principals)
        foreach ($memberships as $membership) {
            $membershipSummary = [
                'membership_id'       => $membership->id,
                'role'                => $membership->role,
                'status'              => $membership->status,
                'is_designated_owner' => $membership->isDesignatedOwner($org),
            ];

            if ($membership->user_id !== null) {
                $key = 'user:' . $membership->user_id;
                $ensureEntry($key, 'user', $membership->user?->name, $membership->user?->email);
                $entries[$key]['organization_membership'] = $membershipSummary;
            } elseif ($membership->specialistAccount?->specialist_id !== null) {
                $specialist = $membership->specialistAccount->specialist;
                $key = 'specialist:' . $membership->specialistAccount->specialist_id;
                $ensureEntry(
                    $key,
                    'specialist',
                    $specialist?->name,
                    $specialist?->email ?? $membership->specialistAccount->email
                );
                $entries[$key]['organization_membership'] = $membershipSummary;
            }
        }

        // 2. Provider operational access (ProviderUser -> User)
        foreach ($providerUsers as $providerUser) {
            $provider = $orgProviders->get($providerUser->provider_id);
            if (!$provider) {
                continue;
            }

            $key = 'user:' . $providerUser->user_id;
            $ensureEntry($key, 'user', $providerUser->user?->name, $providerUser->user?->email);

            $locations = $providerUser->isProviderWide()
                ? []
                : $providerUser->locationAuthorities
                    ->map(fn ($auth) => $auth->location)
                    ->filter(fn ($loc) => $loc !== null && (string) $loc->provider_id === (string) $providerUser->provider_id)
                    ->map(fn ($loc) => [
                        'id'   => $loc->id,
                        'name' => $loc->name,
                    ])
                    ->values()
                    ->all();

            $entries[$key]['provider_access'][] = [
                'provider_user_id' => $providerUser->id,
                'provider_id'      => $provider->id,
                'provider_name'    => $provider->display_name,
                'provider_slug'    => $provider->slug,
                'role'             => $providerUser->role,
                'authority_scope'  => $providerUser->authority_scope,
                'locations'        => $locations,
            ];
        }

        // 3. Specialist assignments (SpecialistAssignment -> Specialist)
        // Build unambiguous same-provider staff_id -> specialist_id lookup for
        // Staff records without a User account (e.g. onboarding-created team).
        $staffProviderById = $staffRecords->pluck('provider_id', 'id');
        $specialistIdsByStaffId = [];

        foreach ($specialistAssignments as $assignment) {
            $provider = $orgProviders->get($assignment->provider_id);
            if (!$provider) {
                continue;
            }

            if ($assignment->staff_id !== null) {
                $staffProviderId = $staffProviderById->get($assignment->staff_id);
                if ($staffProviderId !== null && (string) $staffProviderId === (string) $assignment->provider_id) {
                    $specialistIdsByStaffId[(string) $assignment->staff_id][(string) $assignment->specialist_id] = true;
                }
            }

            $specialist = $assignment->specialist;
            $key = 'specialist:' . $assignment->specialist_id;
            $ensureEntry(
                $key,
                'specialist',
                $specialist?->name,
                $specialist?->email ?? $specialist?->account?->email
            );

            $entries[$key]['specialist_assignments'][] = [
                'assignment_id' => $assignment->id,
                'provider_id'   => $provider->id,
                'provider_name' => $provider->display_name,
                'provider_slug' => $provider->slug,
                'role'          => $assignment->role,
                'status'        => $assignment->status,
            ];
        }

        $unambiguousSpecialistByStaffId = [];
        foreach ($specialistIdsByStaffId as $staffId => $specialistIdSet) {
            if (count($specialistIdSet) === 1) {
                $unambiguousSpecialistByStaffId[$staffId] = (string) array_key_first($specialistIdSet);
            }
        }

        // 4. Staff profiles:
        //    - user_id !== null -> user:<id> (never merged into Specialist)
        //    - user_id === null + unambiguous same-provider SpecialistAssignment.staff_id -> specialist:<id>
        //    - user_id === null + no unambiguous link -> staff:<id> (staff_only)
        foreach ($staffRecords as $staff) {
            $provider = $orgProviders->get($staff->provider_id);
            if (!$provider) {
                continue;
            }

            if ($staff->user_id !== null) {
                $key = 'user:' . $staff->user_id;
                $ensureEntry(
                    $key,
                    'user',
                    $staff->user?->name ?? $staff->name,
                    $staff->user?->email ?? $staff->email
                );
            } elseif (isset($unambiguousSpecialistByStaffId[(string) $staff->id])) {
                $key = 'specialist:' . $unambiguousSpecialistByStaffId[(string) $staff->id];
                $ensureEntry($key, 'specialist', $staff->name, $staff->email);
            } else {
                $key = 'staff:' . $staff->id;
                $ensureEntry($key, 'staff_only', $staff->name, $staff->email);
            }

            $location = ($staff->location !== null && (string) $staff->location->provider_id === (string) $staff->provider_id)
                ? [
                    'id'   => $staff->location->id,
                    'name' => $staff->location->name,
                ]
                : null;

            $entries[$key]['staff_profiles'][] = [
                'staff_id'      => $staff->id,
                'provider_id'   => $provider->id,
                'provider_name' => $provider->display_name,
                'provider_slug' => $provider->slug,
                'name'          => $staff->name,
                'email'         => $staff->email,
                'phone'         => $staff->phone,
                'active'        => (bool) $staff->active,
                'location'      => $location,
            ];
        }

        return response()->json([
            'organization_id' => $org->id,
            'people'          => array_values($entries),
        ]);
    }

    /**
     * Invite or add a member to the Organization.
     */
    public function addMember(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $validated = $request->validate([
            'email'                 => 'nullable|email',
            'user_id'               => 'nullable|integer|exists:users,id',
            'specialist_account_id' => 'nullable|uuid|exists:specialist_accounts,id',
            'role'                  => ['required', Rule::in([
                OrganizationMembership::ROLE_ADMIN,
                OrganizationMembership::ROLE_MEMBER,
            ])],
        ]);

        $principal = null;
        if (!empty($validated['user_id'])) {
            $principal = User::find($validated['user_id']);
        } elseif (!empty($validated['specialist_account_id'])) {
            $principal = SpecialistAccount::find($validated['specialist_account_id']);
        } elseif (!empty($validated['email'])) {
            $principal = User::where('email', $validated['email'])->first()
                ?? SpecialistAccount::where('email', $validated['email'])->first();
        }

        if (!$principal) {
            return response()->json(['message' => 'Target user or specialist not found.'], 404);
        }

        try {
            $membership = $this->organizationService->addMember(
                $org,
                $principal,
                $validated['role']
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'    => 'Member added successfully.',
            'membership' => $membership->load(['user:id,name,email,status', 'specialistAccount.specialist:id,name,email']),
        ], 201);
    }

    /**
     * Change the governance role of an existing Organization membership.
     *
     * Update-only. Resolves the membership by membership UUID within the
     * resolved Organization. Rejects the designated owner and the org_owner
     * role; ownership changes exclusively through transferOwnership().
     */
    public function updateMemberRole(Request $request, string $membershipId): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        if (!Str::isUuid($membershipId)) {
            return response()->json(['message' => 'Invalid membership identifier.'], 422);
        }

        $validated = $request->validate([
            'role' => ['required', Rule::in([
                OrganizationMembership::ROLE_ADMIN,
                OrganizationMembership::ROLE_MEMBER,
            ])],
        ]);

        // Resolve strictly by membership UUID within the resolved Organization.
        $membership = OrganizationMembership::where('organization_id', $org->id)
            ->where('id', $membershipId)
            ->first();

        if (!$membership) {
            return response()->json(['message' => 'Membership not found in organization.'], 404);
        }

        try {
            $this->organizationService->updateMembershipRole($org, $membership, $validated['role']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'    => 'Member role updated successfully.',
            'membership' => $membership->fresh()->load(['user:id,name,email,status', 'specialistAccount.specialist:id,name,email']),
        ]);
    }

    /**
     * Revoke a member from the Organization by membership UUID.
     */
    public function removeMember(Request $request, string $membershipId): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        if (!Str::isUuid($membershipId)) {
            return response()->json(['message' => 'Invalid membership identifier.'], 422);
        }

        // Resolve strictly by membership UUID within the resolved Organization.
        $membership = OrganizationMembership::where('organization_id', $org->id)
            ->where('id', $membershipId)
            ->first();

        if (!$membership) {
            return response()->json(['message' => 'Member not found in organization.'], 404);
        }

        try {
            $this->organizationService->revokeMembership($org, $membership);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Member removed successfully.']);
    }

    /**
     * Transfer designated ownership of the Organization to another active member.
     */
    public function transferOwnership(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        $actor = $this->getAuthenticatedActor();
        $callerMembership = $this->organizationContext->getMembership();
        if (!$actor || !$callerMembership || !$callerMembership->isDesignatedOwner($org)) {
            return response()->json(['message' => 'Only the designated Organization owner can transfer ownership.'], 403);
        }

        $validated = $request->validate([
            'membership_id'                   => 'nullable|uuid',
            'new_owner_user_id'               => 'nullable|integer',
            'new_owner_specialist_account_id' => 'nullable|uuid',
        ]);

        $providedTargets = array_filter([
            !empty($validated['membership_id']),
            !empty($validated['new_owner_user_id']),
            !empty($validated['new_owner_specialist_account_id']),
        ]);

        if (count($providedTargets) === 0) {
            return response()->json(['message' => 'New owner must be specified (membership_id, new_owner_user_id, or new_owner_specialist_account_id).'], 422);
        }

        if (count($providedTargets) > 1) {
            return response()->json(['message' => 'Specify only one target owner identifier.'], 422);
        }

        // Resolve strictly within the current Organization's active memberships
        // (avoids global existence probing across Organizations).
        $targetMembershipQuery = OrganizationMembership::query()
            ->where('organization_id', $org->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE);

        if (!empty($validated['membership_id'])) {
            $targetMembershipQuery->where('id', $validated['membership_id']);
        } elseif (!empty($validated['new_owner_user_id'])) {
            $targetMembershipQuery->where('user_id', $validated['new_owner_user_id']);
        } else {
            $targetMembershipQuery->where('specialist_account_id', $validated['new_owner_specialist_account_id']);
        }

        $targetMembership = $targetMembershipQuery->with(['user', 'specialistAccount'])->first();
        $newOwner = $targetMembership?->user ?? $targetMembership?->specialistAccount;

        if (!$newOwner) {
            return response()->json(['message' => 'New owner must be an active member of the Organization.'], 422);
        }

        try {
            $this->organizationService->transferOwnership($org, $actor, $newOwner);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'      => 'Organization ownership transferred successfully.',
            'organization' => $org->fresh(['memberships']),
        ]);
    }

    /**
     * Provision an additional operational Provider under the active Organization.
     * Requires Organization Owner or Admin authority and respects existing
     * commercial BRANCH capacity restrictions.
     */
    public function storeProvider(Request $request): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        $validated = $request->validate([
            'name'          => 'required|string|max:255',
            'category_slug' => 'required|string|max:120',
            'address'       => 'required|string|max:255',
            'location_name' => 'nullable|string|max:120',
            'city'          => 'nullable|string|max:120',
            'country'       => 'nullable|string|max:120',
            'phone'         => 'nullable|string|max:40',
            'email'         => 'nullable|email|max:255',
            'description'   => 'nullable|string|max:2000',
            'timezone'      => 'nullable|string|max:64',
            'opening_hours' => 'nullable|array',
        ]);

        $actor = $this->getAuthenticatedActor();
        $userActor = $actor instanceof User ? $actor : null;

        try {
            $provider = app(\App\Services\OnboardingService::class)
                ->provisionAdditionalProvider($org, $userActor, $validated);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (!$provider) {
            $existingProviderId = (string) ($org->providers()->value('id') ?? '');
            $resolver = app(\App\Services\CapabilityResolver::class);

            return response()->json([
                'message'   => 'Branch limit reached for the current package.',
                'error'     => 'BRANCH_LIMIT_EXCEEDED',
                'limit'     => $existingProviderId ? $resolver->limit($existingProviderId, 'BRANCH') : 0,
                'current'   => $existingProviderId ? $resolver->usage($existingProviderId, 'BRANCH') : 0,
                'remaining' => $existingProviderId ? $resolver->remaining($existingProviderId, 'BRANCH') : 0,
            ], 403);
        }

        return response()->json([
            'message'        => 'Business created successfully.',
            'provider'       => $provider,
            'provider_count' => $org->providers()->count(),
        ], 201);
    }

    /**
     * Authorize management of a specific Location within the resolved Organization.
     */
    protected function authorizeLocationManagement(\App\Models\Organization $org, Location $location): ?JsonResponse
    {
        if (!$org->providers()->whereKey($location->provider_id)->exists()) {
            return response()->json(['message' => 'Location not found in organization.'], 404);
        }

        if ($this->organizationContext->isAdmin()) {
            return null;
        }

        $actor = $this->getAuthenticatedActor();
        if (!$actor instanceof User) {
            return response()->json(['message' => 'Insufficient authority to manage this location.'], 403);
        }

        $providerUser = ProviderUser::query()
            ->where('user_id', $actor->id)
            ->where('provider_id', $location->provider_id)
            ->first();

        if (!$providerUser || !in_array($providerUser->role, ['owner', 'manager', 'admin'], true)) {
            return response()->json(['message' => 'Insufficient authority to manage this location.'], 403);
        }

        if ($providerUser->authority_scope === 'location_scoped') {
            $hasLocation = $providerUser->canAccessLocation($location->id);
            if (!$hasLocation) {
                return response()->json(['message' => 'You are not assigned to this location.'], 403);
            }
        }

        return null;
    }

    /**
     * Update a Location's operational details within the Organization.
     */
    public function updateLocation(Request $request, Location $location): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if ($denied = $this->authorizeLocationManagement($org, $location)) {
            return $denied;
        }

        $validated = $request->validate([
            'name'                      => 'sometimes|required|string|max:120',
            'address'                   => 'sometimes|required|string|max:255',
            'city'                      => 'sometimes|nullable|string|max:120',
            'country'                   => 'sometimes|nullable|string|max:120',
            'phone'                     => 'sometimes|nullable|string|max:40',
            'email'                     => 'sometimes|nullable|email|max:255',
            'timezone'                  => 'sometimes|nullable|string|max:64',
            'description'               => 'sometimes|nullable|string|max:2000',
            'is_active'                 => 'sometimes|boolean',
            'is_open'                   => 'sometimes|boolean',
            'accepting_online_bookings' => 'sometimes|boolean',
        ]);

        if ($validated === []) {
            return response()->json(['message' => 'At least one location field must be provided.'], 422);
        }

        $location->update($validated);

        return response()->json([
            'message'  => 'Location updated successfully.',
            'location' => $location->fresh('provider'),
        ]);
    }

    /**
     * Get weekly operating hours for a Location within the Organization.
     */
    public function locationSchedules(Request $request, Location $location): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if ($denied = $this->authorizeLocationManagement($org, $location)) {
            return $denied;
        }

        $schedules = \App\Models\LocationSchedule::query()
            ->where('location_id', $location->id)
            ->get();

        return response()->json([
            'location_id' => $location->id,
            'schedules'   => $schedules,
        ]);
    }

    /**
     * Update weekly operating hours for a Location within the Organization.
     */
    public function updateLocationSchedules(Request $request, Location $location): JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if ($denied = $this->authorizeLocationManagement($org, $location)) {
            return $denied;
        }

        $validated = $request->validate([
            'schedules'               => 'required|array|min:1|max:7',
            'schedules.*.day_of_week' => 'required|string|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday',
            'schedules.*.open_time'   => 'nullable|string|max:16',
            'schedules.*.close_time'  => 'nullable|string|max:16',
            'schedules.*.is_closed'   => 'required|boolean',
        ]);

        foreach ($validated['schedules'] as $item) {
            $isClosed = (bool) $item['is_closed'];
            \App\Models\LocationSchedule::updateOrCreate(
                [
                    'location_id' => $location->id,
                    'day_of_week' => $item['day_of_week'],
                ],
                [
                    'open_time'  => $isClosed ? null : ($item['open_time'] ?? '09:00:00'),
                    'close_time' => $isClosed ? null : ($item['close_time'] ?? '18:00:00'),
                    'is_closed'  => $isClosed,
                ]
            );
        }

        return response()->json([
            'message'   => 'Location operating hours updated.',
            'schedules' => \App\Models\LocationSchedule::where('location_id', $location->id)->get(),
        ]);
    }
}
