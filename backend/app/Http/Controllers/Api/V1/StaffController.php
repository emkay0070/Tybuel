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
        return auth()->user()?->currentProvider()?->id;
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

        $locationId = $request->attributes->get('location_id');
        $locationScope = $request->attributes->get('location_scope', 'all');

        $query = Staff::with('provider', 'location', 'user')
            ->where('provider_id', $provider->id);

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

        if ($request->boolean('directory')) {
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
            if ($professionId) {
                $specialist = \App\Models\Specialist::create([
                    'name'       => $data['name'],
                    'phone'      => $data['phone'] ?? null,
                    'email'      => $data['email'] ?? null,
                    'specialties'=> [],
                    'active'     => true,
                ]);
                $specialist->professions()->attach($professionId, ['is_primary' => true]);

                \App\Models\SpecialistAssignment::create([
                    'specialist_id'   => $specialist->id,
                    'staff_id'        => $staffMember->id,
                    'provider_id'     => $provider->id,
                    'location_id'     => $staffMember->location_id,
                    'role'            => 'SPECIALIST',
                    'employment_type' => 'EMPLOYEE',
                    'commission_rate' => $staffMember->commission_rate ?? 0,
                    'is_primary'      => true,
                    'status'          => 'ACTIVE',
                    'starts_at'       => now(),
                ]);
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

        $services = collect();
        if ($assignment) {
            $services = \DB::table('services')
                ->join('specialist_service', 'services.id', '=', 'specialist_service.service_id')
                ->where('specialist_service.specialist_id', $assignment->specialist_id)
                ->where('services.active', true)
                ->select(
                    'services.id',
                    'services.name',
                    'services.description',
                    'services.price',
                    'services.duration',
                    'services.category',
                    'services.image_url',
                    'specialist_service.skill_level',
                    'specialist_service.price_override'
                )
                ->get();
        }

        // Get reviews for this staff member
        $reviews = \DB::table('reviews')
            ->where('reviewable_type', 'App\\Models\\Staff')
            ->where('reviewable_id', $staff->id)
            ->where('is_approved', true)
            ->select('id', 'rating', 'comment', 'customer_name', 'created_at')
            ->orderBy('created_at', 'desc')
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
        ]);
    }

    public function update(Request $request, Staff $staff): JsonResponse
    {
        if (!$this->staffBelongsToCurrentProvider($staff)) {
            return response()->json(['message' => 'Staff member not found'], 404);
        }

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
            // Delete old media if exists
            if ($staff->photo && \Illuminate\Support\Str::isUuid($staff->photo)) {
                $oldMedia = \App\Models\Media::find($staff->photo);
                if ($oldMedia) {
                    $this->mediaService->delete($oldMedia);
                }
            } else if ($staff->photo) {
                // Delete old path if exists (backward compatibility)
                Storage::disk('public')->delete($staff->photo);
            }
            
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

        // Delete media if exists
        if ($staff->photo && \Illuminate\Support\Str::isUuid($staff->photo)) {
            $media = \App\Models\Media::find($staff->photo);
            if ($media) {
                $this->mediaService->delete($media);
            }
        } else if ($staff->photo) {
            // Delete old path if exists (backward compatibility)
            Storage::disk('public')->delete($staff->photo);
        }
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
