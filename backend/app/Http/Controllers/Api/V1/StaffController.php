<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\MediaService;
use App\Services\CapabilityResolver;
use App\Support\SeatLock;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class StaffController extends Controller
{
    protected MediaService $mediaService;
    protected CapabilityResolver $capabilityResolver;

    public function __construct(MediaService $mediaService, CapabilityResolver $capabilityResolver)
    {
        $this->mediaService = $mediaService;
        $this->capabilityResolver = $capabilityResolver;
    }

    private function currentProviderId(): ?string
    {
        return $this->actor()?->currentProvider()?->id;
    }

    /**
     * Auth actor. GET /staff/{id} is registered on the public route group (no
     * auth middleware), so fall back to the Sanctum guard to resolve a Bearer
     * token — otherwise every authenticated call would read as anonymous.
     */
    private function actor(): ?\App\Models\User
    {
        return auth()->user() ?? auth()->guard('sanctum')->user();
    }

    private function staffBelongsToCurrentProvider(Staff $staff): bool
    {
        $providerId = $this->currentProviderId();

        return $providerId !== null && $staff->provider_id === $providerId;
    }

    public function index(Request $request): JsonResponse
    {
        $provider = $request->attributes->get('provider') ?? auth()->user()->currentProvider();
        if (!$provider) return response()->json(['message' => 'No provider associated with your account'], 403);

        $providerUser = \App\Models\ProviderUser::where('user_id', auth()->id())
            ->where('provider_id', $provider->id)
            ->first();

        if (!$providerUser) {
            return response()->json(['message' => 'No provider user association found'], 403);
        }

        $authority = app(\App\Services\ProviderUserAuthorityService::class);
        $canViewOperationalTeam = $authority->canPerformAction($providerUser, 'view_operational_team');
        $ownOnly = !$canViewOperationalTeam;

        $locationId = $request->attributes->get('location_id');
        $locationScope = $request->attributes->get('location_scope', 'all');

        $query = Staff::with('provider', 'location', 'user')
            ->where('provider_id', $provider->id);

        // Employee workspace bootstrapping may resolve the caller's own staff
        // and schedule rows, but must not fetch unrelated people.
        if ($ownOnly) {
            $query->where('user_id', auth()->id());
        }

        // If location_scope is 'specific' and location_id is provided, filter by that location
        // This applies to both provider_wide and location_scoped users when they explicitly request a specific location
        if ($locationScope === 'specific' && $locationId) {
            // Validate user has access to this location
            if (!$providerUser->canAccessLocation($locationId)) {
                return response()->json(['message' => 'You do not have access to this location'], 403);
            }
            $query->where('location_id', $locationId);
        }
        // Provider-wide users with no specific location request see all staff
        elseif ($providerUser->isProviderWide()) {
            // No location filtering - provider-wide access
        }
        // Location-scoped users only see staff in their permitted locations
        elseif ($providerUser->isLocationScoped()) {
            if ($locationId) {
                // Validate user has access to this location
                if (!$providerUser->canAccessLocation($locationId)) {
                    return response()->json(['message' => 'You do not have access to this location'], 403);
                }
                $query->where('location_id', $locationId);
            } else {
                // No location specified - show staff across all permitted locations
                $permittedLocationIds = $providerUser->getPermittedLocations()->pluck('id');
                $query->whereIn('location_id', $permittedLocationIds);
            }
        }

        $staff = $query->get();

        if ($request->boolean('directory') || $providerUser->role === 'receptionist' || $ownOnly) {
            return $this->directory($provider, $staff, $locationId);
        }

        // Append specialist_id from their active SpecialistAssignment for this provider.
        // This is needed by the Walk-in Modal to correctly set specialist_id on a booking.
        // All staff are returned: staff without an active assignment (receptionists,
        // managers, newly created members) are valid management records and the
        // Walk-in Modal explicitly renders them as unassignable.
        //
        // Lookup strategy (two-pass for resilience):
        //   1. Direct: match SpecialistAssignment.staff_id = staff.id (canonical, post-migration)
        //   2. Name fallback: join through Specialist.name = staff.name (handles legacy rows with null staff_id)
        $staff = $staff->map(function ($member) use ($provider) {
            // Pass 1: direct staff_id match (canonical path)
            $assignment = \App\Models\SpecialistAssignment::where('provider_id', $provider->id)
                ->whereIn('status', ['active', 'ACTIVE'])
                ->where('staff_id', $member->id)
                ->first();

            // Pass 2: name-based fallback for legacy assignments where staff_id was never backfilled
            if (!$assignment) {
                $assignment = \App\Models\SpecialistAssignment::where('provider_id', $provider->id)
                    ->whereIn('status', ['active', 'ACTIVE'])
                    ->whereNull('staff_id')
                    ->whereHas('specialist', fn($q) => $q->where('name', $member->name))
                    ->first();
            }

            $member->specialist_id = $assignment?->specialist_id;
            return $member;
        });

        return response()->json($staff);
    }

    /** Regular hours are not a guarantee of live availability. */
    private function directory($provider, $staff, ?string $locationId): JsonResponse
    {
        $assignments = \App\Models\SpecialistAssignment::where('provider_id', $provider->id)
            ->whereIn('staff_id', $staff->modelKeys())->whereIn('status', ['active', 'ACTIVE'])
            ->when($locationId, fn ($q) => $q->where(fn ($q) => $q->whereNull('location_id')->orWhere('location_id', $locationId)))
            ->get();
        $branches = \App\Models\Location::where('provider_id', $provider->id)
            ->whereIn('id', $staff->pluck('location_id')->merge($assignments->pluck('location_id'))->filter()->unique())
            ->get()->keyBy('id');
        $business = \App\Models\ProviderSchedule::where('provider_id', $provider->id)
            ->where('status', 'ACTIVE')->get()->keyBy('day_of_week');
        $local = \App\Models\LocationSchedule::whereIn('location_id', $branches->keys())->get()->groupBy('location_id');
        $personal = \App\Models\AssignmentSchedule::whereIn('assignment_id', $assignments->modelKeys())
            ->where('status', 'ACTIVE')->get()->groupBy('assignment_id');
        $skills = DB::table('specialist_service as link')->join('services as s', 's.id', '=', 'link.service_id')
            ->where('s.provider_id', $provider->id)->where('s.active', true)
            ->whereIn('link.specialist_id', $assignments->pluck('specialist_id'))
            ->select('link.specialist_id', 's.name')->get()->groupBy('specialist_id');
        $resolver = app(\App\Domain\Availability\Resolvers\ScheduleResolver::class);
        $byStaff = $assignments->groupBy('staff_id');
        $rows = [];
        foreach ($staff as $member) {
            $matches = $byStaff->get($member->id, collect());
            $assignment = $matches->count() === 1 ? $matches->first() : null;
            $branch = $branches->get($assignment?->location_id ?? $member->location_id);
            $zone = app(\App\Services\TimezoneResolverService::class)->resolveBusinessTimezoneForContext($provider, $branch);
            $hours = [];
            if ($assignment) {
                $branchDays = $local->get($branch?->id, collect())->keyBy('day_of_week');
                $personalDays = $personal->get($assignment->id, collect())->keyBy('day_of_week');
                foreach ([1,2,3,4,5,6,0] as $index) {
                    $day = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'][$index];
                    $shift = $resolver->resolve($business->get($index), $branchDays->get($day),
                        $branch?->schedule_mode ?? 'INHERIT', $personalDays->get($day), $assignment->schedule_mode ?? 'INHERIT');
                    if (!$shift) continue;
                    $hours[$day] = $shift->isClosed ? 'Closed' : ($shift->openTime && $shift->closeTime
                        ? substr($shift->openTime, 0, 5).' – '.substr($shift->closeTime, 0, 5) : 'Not set');
                    if (!$shift->isClosed && $shift->breakStart && $shift->breakEnd) {
                        $hours[$day] .= ' · Break '.substr($shift->breakStart, 0, 5).' – '.substr($shift->breakEnd, 0, 5);
                    }
                }
            }
            $rows[] = [
                ...$member->only(['id','name','active','job_title','phone','email','created_at','photo_url']),
                'specialist_id' => $assignment?->specialist_id,
                // Actual profession from the canonical registry (D): shown when
                // no business-specific job title is set — never a generic label.
                'profession' => $assignment?->specialist_id ? DB::table('profession_specialist as ps')
                    ->join('professions as p', 'p.id', '=', 'ps.profession_id')
                    ->where('ps.specialist_id', $assignment->specialist_id)
                    ->orderByDesc('ps.is_primary')
                    ->value('p.name') : null,
                'skills' => $skills->get($assignment?->specialist_id, collect())->pluck('name')->unique()->values(),
                'hours' => $hours, 'timezone' => $zone, 'location' => $branch?->name,
            ];
        }
        return response()->json($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $provider = $request->attributes->get('provider') ?? auth()->user()->currentProvider();
        if (!$provider) return response()->json(['message' => 'No provider associated with your account'], 403);
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($provider->id, auth()->id(), 'manage_staff'), 403);

        // Wrap in transaction to prevent race conditions on capacity checks
        return DB::transaction(function () use ($request, $provider) {
            // Serialize staff-seat allocation Organization-wide. STAFF_SEAT
            // quota is shared across every Provider beneath the Organization, so
            // the lock is keyed on the Organization (not the Provider) and
            // onboarding team registration and this endpoint contend on the same
            // lock instead of racing the seat check below.
            SeatLock::acquire($provider);

            // Check if provider can add more staff members (service-layer enforcement)
            // This check is inside the transaction to prevent race conditions
            if (!$this->capabilityResolver->canAdd($provider->id, 'STAFF_SEAT')) {
                $limit = $this->capabilityResolver->limit($provider->id, 'STAFF_SEAT');
                $current = $this->capabilityResolver->usage($provider->id, 'STAFF_SEAT');
                
                return response()->json([
                    'message' => 'Staff limit reached',
                    'error' => 'STAFF_LIMIT_EXCEEDED',
                    'limit' => $limit,
                    'current' => $current,
                    'remaining' => $this->capabilityResolver->remaining($provider->id, 'STAFF_SEAT'),
                ], 403);
            }

            $validated = $request->validate([
                'name' => 'required|string',
                'phone' => 'nullable|string',
                'email' => 'nullable|email',
                'specializations' => 'nullable',
                'availability' => 'nullable',
                'photo' => 'nullable|image|max:2048',
                'active' => 'sometimes|boolean',
                // Staff has no authority column by design (authority belongs
                // to ProviderUser.role). Reject an access-role submission
                // outright instead of accepting and silently dropping it.
                'role' => 'prohibited',
                'job_title' => 'nullable|string|max:80',
                // Profession comes from the canonical registry only (PR-2 D6).
                'profession_id' => 'nullable|uuid|exists:professions,id',
                'location_id' => 'nullable|uuid|exists:locations,id',
            ]);

            $data = $validated;
            // Set canonical Provider ownership
            $data['provider_id'] = $provider->id;
            // Do NOT automatically assign location_id - null is valid provider-level context

            // Set active to true by default if not provided
            if (!isset($data['active'])) {
                $data['active'] = true;
            }

            $professionId = $data['profession_id'] ?? null;
            unset($data['profession_id']);

            if ($request->hasFile('photo')) {
                $media = $this->mediaService->upload($request->file('photo'), [
                    'directory' => 'staff/photos',
                    'provider_id' => $provider->id,
                    'alt_text' => $data['name'] . ' photo',
                ]);
                $data['photo'] = $media->id;
            }

            // If specializations is a string, parse it as JSON (since frontend sends it as JSON string)
            if (isset($data['specializations']) && is_string($data['specializations'])) {
                $data['specializations'] = json_decode($data['specializations'], true);
            }

            // If availability is a string, parse it as JSON
            if (isset($data['availability']) && is_string($data['availability'])) {
                $data['availability'] = json_decode($data['availability'], true);
            }

            $staffMember = Staff::create($data);

            // Profession (PR-2 D6): a supplied profession from the canonical
            // registry creates the real Specialist identity + assignment that
            // onboarding creates — no fake User, no access role granted. The
            // assignment carries the canonical SPECIALIST relationship role;
            // authority remains exclusively in ProviderUser.role. Runs inside
            // the same locked transaction as the STAFF_SEAT check above, so
            // seat capacity cannot be overshoot by concurrent requests.
            //
            // Shared with invitation acceptance so direct creation and the
            // invite flow build the identical relationship structure, and an
            // existing identity (same verified e-mail / linked account) is
            // reused instead of duplicated.
            if ($professionId) {
                app(\App\Services\WorkforceProfessionalService::class)
                    ->ensureProfessional($staffMember, $professionId);
            }

            return response()->json($staffMember->load(['provider', 'location']), 201);
        });
    }

    public function show(Staff $staff): JsonResponse
    {
        if (!$this->staffBelongsToCurrentProvider($staff)) {
            return response()->json(['message' => 'Staff member not found'], 404);
        }

        $staff->load(['provider', 'location']);

        // Get services offered by this staff member.
        // Since staff.id ≠ specialist.id in the new architecture,
        // we resolve the Specialist identity via SpecialistAssignment.
        // staff_id is a unique FK to staff, so staff_id + provider_id is
        // sufficient — do NOT constrain by location_id, as staff.location_id
        // and assignment.location_id may legitimately differ (NULL vs set).
        $assignment = \App\Models\SpecialistAssignment::where('staff_id', $staff->id)
            ->where('provider_id', $staff->provider_id)
            ->first();

        $services = $this->assignedServices($staff, $assignment);

        // Get reviews for this staff member
        $reviews = \DB::table('reviews')
            ->leftJoin('customers', 'reviews.customer_id', '=', 'customers.id')
            ->where('reviews.staff_id', $staff->id)
            ->where('reviews.status', 'approved')
            ->select('reviews.id', 'reviews.rating', 'reviews.comment', 'customers.name as customer_name', 'reviews.created_at')
            ->orderBy('reviews.created_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($review) {
                return [
                    'id' => $review->id,
                    'rating' => $review->rating,
                    'comment' => $review->comment,
                    'author' => $review->customer_name,
                    'date' => $review->created_at,
                ];
            });

        // Get booking count
        $bookingCount = \DB::table('bookings')
            ->where('staff_id', $staff->id)
            ->where('status', '!=', 'cancelled')
            ->count();

        return response()->json([
            'id' => $staff->id,
            'user_id' => $staff->user_id,
            'name' => $staff->name,
            'phone' => $staff->phone,
            'email' => $staff->email,
            'photo' => $staff->photo,
            'photo_url' => $staff->photo_url,
            'active' => $staff->active,
            'rating' => $staff->rating ?? 0,
            'review_count' => $reviews->count(),
            'total_bookings' => $bookingCount,
            'bio' => $staff->bio,
            'experience_years' => $staff->experience_years ?? null,
            'portfolio' => $staff->portfolio,
            'provider' => $staff->provider ? [
                'id' => $staff->provider->id,
                'name' => $staff->provider->name,
                'display_name' => $staff->provider->display_name,
                'slug' => $staff->provider->slug,
                'logo' => $staff->provider->logo,
            ] : null,
            'location' => $staff->location ? [
                'id' => $staff->location->id,
                'name' => $staff->location->name,
                'address' => $staff->location->address,
            ] : null,
            'services' => $services,
            'reviews' => $reviews,
            // Team member details controls: access role (ProviderUser) and
            // professional responsibilities (SpecialistAssignment) are separate
            // dimensions and are reported independently.
            'workforce' => $this->workforcePayload($staff, $assignment),
        ]);
    }

    /**
     * Access role + professional responsibilities as two independent
     * dimensions (authority never derives from professional status).
     */
    private function workforcePayload(Staff $staff, ?\App\Models\SpecialistAssignment $assignment = null): array
    {
        $assignment = $assignment ?? \App\Models\SpecialistAssignment::where('staff_id', $staff->id)
            ->where('provider_id', $staff->provider_id)
            ->first();

        $providerUser = $staff->user_id
            ? \App\Models\ProviderUser::where('user_id', $staff->user_id)
                ->where('provider_id', $staff->provider_id)
                ->first()
            : null;

        $professionId = null;
        $professionName = null;
        if ($assignment) {
            $professionId = \DB::table('profession_specialist')
                ->where('specialist_id', $assignment->specialist_id)
                ->orderByDesc('is_primary')
                ->value('profession_id');
            if ($professionId) {
                $professionName = \DB::table('professions')->where('id', $professionId)->value('name');
            }
        }

        return [
            'access_role'       => $providerUser?->role,
            'provider_user_id'  => $providerUser?->id,
            'invitation_pending'=> !$staff->user_id,
            'professional'      => (bool) $assignment && strtoupper((string) $assignment->status) === 'ACTIVE'
                && $assignment->isEligible(),
            'specialist_id'     => $assignment?->specialist_id,
            'assignment_id'     => $assignment?->id,
            'assignment_status' => $assignment?->status,
            'profession_id'     => $professionId,
            'profession'        => $professionName,
        ];
    }

    /** Business services currently allocated to this Staff member's professional identity. */
    private function assignedServices(Staff $staff, ?\App\Models\SpecialistAssignment $assignment = null)
    {
        $assignment = $assignment ?? \App\Models\SpecialistAssignment::where('staff_id', $staff->id)
            ->where('provider_id', $staff->provider_id)
            ->first();

        if (!$assignment) {
            return collect();
        }

        return \DB::table('services')
            ->join('specialist_service', 'services.id', '=', 'specialist_service.service_id')
            ->where('specialist_service.specialist_id', $assignment->specialist_id)
            // Allocation is business-scoped: only THIS provider's services.
            ->where('services.provider_id', $staff->provider_id)
            ->where('services.active', true)
            ->select(
                'services.id',
                'services.name',
                'services.description',
                'services.price',
                'services.duration',
                'services.category',
                'services.image_path',
                'services.image_media_id',
                'specialist_service.skill_level',
                'specialist_service.price_override'
            )
            ->get()
            ->map(function ($service) {
                $service->image_url = $service->image_media_id
                    ? \App\Models\Media::publishedUrl($service->image_media_id)
                    : ($service->image_path ? \App\Models\Media::legacyImageUrl($service->image_path) : null);
                unset($service->image_path, $service->image_media_id);
                return $service;
            });
    }

    /**
     * Authority gate for the workforce management endpoints.
     *
     * - Only owners and managers may manage responsibilities (employees,
     *   receptionists and plain staff are rejected server-side).
     * - A location-scoped actor only manages staff inside their permitted
     *   locations (location restrictions stay enforced).
     *
     * @return array{0: ?JsonResponse, 1: ?\App\Models\ProviderUser} [denied, actor]
     */
    private function workforceActor(Staff $staff): array
    {
        $actor = \App\Models\ProviderUser::where('user_id', $this->actor()?->id)
            ->where('provider_id', $staff->provider_id)
            ->first();

        if (!$actor || !in_array($actor->role, ['owner', 'manager'], true)) {
            return [
                response()->json(['message' => 'Only owners and managers can manage team member responsibilities.'], 403),
                null,
            ];
        }

        if ($actor->isLocationScoped()) {
            $permitted = $actor->getPermittedLocations()->pluck('id');
            if (!$staff->location_id || !$permitted->contains($staff->location_id)) {
                return [
                    response()->json(['message' => "You do not have access to this team member's location."], 403),
                    null,
                ];
            }
        }

        return [null, $actor];
    }

    /**
     * Team member details — independent controls for:
     *  1. Workspace access role (ProviderUser.role; organization ownership and
     *     location grants are never touched here).
     *  2. Professional responsibilities (create/reactivate or deactivate the
     *     SpecialistAssignment; the global Specialist identity and all
     *     existing appointments are preserved).
     *  3. Profession, only while professional responsibilities are enabled.
     */
    public function updateWorkforce(Request $request, Staff $staff): JsonResponse
    {
        if (!$this->staffBelongsToCurrentProvider($staff)) {
            return response()->json(['message' => 'Staff member not found'], 404);
        }
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($staff->provider_id, $request->user()?->id, 'manage_staff', $staff->location_id), 403);

        [$denied, $actor] = $this->workforceActor($staff);
        if ($denied) {
            return $denied;
        }

        $validated = $request->validate([
            'access_role'   => ['sometimes', 'string', \Illuminate\Validation\Rule::in(['owner', 'manager', 'staff', 'receptionist'])],
            'professional' => 'sometimes|boolean',
            'profession_id' => 'nullable|uuid|exists:professions,id',
            'confirm_future'=> 'sometimes|boolean',
        ]);

        $provider = \App\Models\Provider::find($staff->provider_id);
        $workforce = app(\App\Services\WorkforceProfessionalService::class);

        // 1. Workspace access role — ProviderUser.role only.
        if (array_key_exists('access_role', $validated)) {
            if (!$staff->user_id) {
                return response()->json(['message' => 'This team member has not accepted an invitation yet.'], 422);
            }

            $target = \App\Models\ProviderUser::where('user_id', $staff->user_id)
                ->where('provider_id', $staff->provider_id)
                ->first();

            if (!$target) {
                return response()->json(['message' => 'No workspace access record exists for this team member yet.'], 422);
            }

            $role = $validated['access_role'];
            if ($actor->role !== 'owner') {
                // Managers cannot grant permissions beyond their own authority.
                if ($role === 'owner') {
                    return response()->json(['message' => 'Only an owner can grant the owner role.'], 403);
                }
                if ($target->role === 'owner') {
                    return response()->json(['message' => "Only an owner can change an owner's access."], 403);
                }
            }

            try {
                app(\App\Services\ProviderUserAccessService::class)
                    ->updateAccess($provider, $target, $role);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        // 2/3. Professional responsibilities + profession.
        if (array_key_exists('professional', $validated)) {
            if ($validated['professional']) {
                $workforce->ensureProfessional($staff, $validated['profession_id'] ?? null);
            } else {
                $future = $workforce->futureBookings($staff);
                if ($future && !$validated['confirm_future']) {
                    // Surface unresolved future appointments BEFORE deactivation.
                    return response()->json([
                        'message'         => 'This professional still has future appointments. Review them before removing service delivery.',
                        'code'            => 'FUTURE_BOOKINGS',
                        'future_bookings' => $future,
                    ], 409);
                }
                $workforce->deactivateProfessional($staff);
            }
        } elseif (!empty($validated['profession_id'])) {
            $active = \App\Models\SpecialistAssignment::where('staff_id', $staff->id)
                ->where('provider_id', $staff->provider_id)
                ->eligible()
                ->first();

            if (!$active) {
                return response()->json(['message' => 'Enable professional responsibilities before setting a profession.'], 422);
            }

            $specialist = \App\Models\Specialist::find($active->specialist_id);
            if ($specialist) {
                $workforce->attachProfession($specialist, $validated['profession_id']);
            }
        }

        return response()->json([
            'message'   => 'Team member updated.',
            'workforce' => $this->workforcePayload($staff),
            'services'  => $this->assignedServices($staff),
        ]);
    }

    /**
     * Team member details — Services section.
     *
     * Replaces this professional's allocations for THIS provider only
     * (canonical specialist_service relationship). Removing an allocation
     * only prevents new bookings: existing appointments, snapshots and
     * financial attribution are never touched.
     */
    public function updateServices(Request $request, Staff $staff): JsonResponse
    {
        if (!$this->staffBelongsToCurrentProvider($staff)) {
            return response()->json(['message' => 'Staff member not found'], 404);
        }
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($staff->provider_id, $request->user()?->id, 'manage_staff', $staff->location_id), 403);

        [$denied] = $this->workforceActor($staff);
        if ($denied) {
            return $denied;
        }

        $validated = $request->validate([
            'service_ids'   => 'required|array',
            'service_ids.*' => 'uuid',
        ]);

        $assignment = \App\Models\SpecialistAssignment::where('staff_id', $staff->id)
            ->where('provider_id', $staff->provider_id)
            ->eligible()
            ->first();

        if (!$assignment) {
            return response()->json([
                'message' => 'Enable professional responsibilities before assigning services.',
                'code'    => 'NO_PROFESSIONAL_ASSIGNMENT',
            ], 409);
        }

        $providerServiceIds = \App\Models\Service::where('provider_id', $staff->provider_id)->pluck('id')->all();
        $requested = array_values(array_unique(array_filter(
            $validated['service_ids'],
            fn ($id) => in_array($id, $providerServiceIds, true)
        )));

        if (count($requested) !== count(array_unique($validated['service_ids']))) {
            return response()->json(['message' => 'Services must belong to this business.'], 422);
        }

        \DB::transaction(function () use ($assignment, $providerServiceIds, $requested) {
            // Drop only this professional's rows for this provider's services;
            // allocations to other businesses are never modified.
            \DB::table('specialist_service')
                ->where('specialist_id', $assignment->specialist_id)
                ->whereIn('service_id', $providerServiceIds)
                ->whereNotIn('service_id', $requested)
                ->delete();

            $existing = \DB::table('specialist_service')
                ->where('specialist_id', $assignment->specialist_id)
                ->whereIn('service_id', $requested)
                ->pluck('service_id')
                ->all();

            foreach (array_diff($requested, $existing) as $serviceId) {
                \DB::table('specialist_service')->insert([
                    'id'             => (string) \Illuminate\Support\Str::uuid(),
                    'specialist_id'  => $assignment->specialist_id,
                    'service_id'     => $serviceId,
                    'skill_level'    => 'intermediate',
                    'is_primary'     => false,
                    'price_override' => null,
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);
            }
        });

        return response()->json([
            'message'  => 'Services updated.',
            'services' => $this->assignedServices($staff, $assignment),
        ]);
    }

    public function update(Request $request, Staff $staff): JsonResponse
    {
        if (!$this->staffBelongsToCurrentProvider($staff)) {
            return response()->json(['message' => 'Staff member not found'], 404);
        }
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($staff->provider_id, auth()->id(), 'manage_staff'), 403);

        $validated = $request->validate([
            'provider_id' => 'sometimes|uuid|exists:providers,id',
            'location_id' => 'sometimes|uuid|exists:locations,id',
            'name' => 'sometimes|string',
            'phone' => 'nullable|string',
            'email' => 'nullable|email',
            'specializations' => 'nullable',
            'availability' => 'nullable',
            'photo' => 'nullable|image|max:2048',
            'active' => 'sometimes|boolean',
            // See StaffController::store(): authority is never stored on Staff.
            'role' => 'prohibited',
            'job_title' => 'nullable|string|max:80',
        ]);

        $data = $validated;

        // Provider ownership is immutable through this endpoint.
        unset($data['provider_id']);

        if (!empty($data['location_id'])) {
            $locationBelongs = \App\Models\Location::whereKey($data['location_id'])
                ->where('provider_id', $staff->provider_id)
                ->exists();

            if (!$locationBelongs) {
                return response()->json(['message' => 'Location does not belong to this provider'], 403);
            }
        }

        if ($request->hasFile('photo')) {
            $media = $this->mediaService->upload($request->file('photo'), [
                'directory' => 'staff/photos',
                'provider_id' => $staff->provider_id,
                'alt_text' => $data['name'] ?? $staff->name . ' photo',
            ]);
            $data['photo'] = $media->id;
        }

        // If specializations is a string, parse it as JSON
        if (isset($data['specializations']) && is_string($data['specializations'])) {
            $data['specializations'] = json_decode($data['specializations'], true);
        }

        // If availability is a string, parse it as JSON
        if (isset($data['availability']) && is_string($data['availability'])) {
            $data['availability'] = json_decode($data['availability'], true);
        }

        $staff->update($data);
        return response()->json($staff->load(['provider', 'location']));
    }

    public function destroy(Staff $staff): JsonResponse
    {
        if (!$this->staffBelongsToCurrentProvider($staff)) {
            return response()->json(['message' => 'Staff member not found'], 404);
        }
        abort_unless(app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($staff->provider_id, auth()->id(), 'manage_staff'), 403);

        // Unassign only. Referenced files may be shared or held for reconciliation.
        $staff->delete();
        return response()->json(null, 204);
    }

    public function byProvider(string $provider): JsonResponse
    {
        $currentProviderId = $this->currentProviderId();

        // Accept either a provider id or slug, but only for the authenticated
        // user's provider. Prevents cross-tenant staff enumeration.
        $providerModel = \App\Models\Provider::where('id', $provider)
            ->orWhere('slug', $provider)
            ->first();

        if (!$providerModel || !$currentProviderId || $providerModel->id !== $currentProviderId) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        $staff = Staff::where('provider_id', $providerModel->id)
            ->where('active', true)
            ->get();
        return response()->json($staff);
    }
}
