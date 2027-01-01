<?php

namespace App\Http\Controllers;

use App\Models\Specialist;
use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SpecialistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Specialist::where('active', true);

        // Global search by name or handle
        if ($request->has('search')) {
            $searchTerm = $request->query('search');
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'ilike', "%{$searchTerm}%")
                  ->orWhere('handle', 'ilike', "%{$searchTerm}%")
                  ->orWhere('bio', 'ilike', "%{$searchTerm}%")
                  ->orWhereJsonContains('specialties', $searchTerm)
                  ->orWhereJsonContains('skills', $searchTerm);
            });
        }

        // Filter by specialty
        if ($request->has('specialty')) {
            $query->whereJsonContains('specialties', $request->query('specialty'));
        }

        // Filter by skill
        if ($request->has('skill')) {
            $query->whereJsonContains('skills', $request->query('skill'));
        }

        // Filter by minimum rating
        if ($request->has('min_rating')) {
            $query->where('rating', '>=', $request->query('min_rating'));
        }

        // Filter by minimum experience
        if ($request->has('min_experience')) {
            $query->where('years_experience', '>=', $request->query('min_experience'));
        }

        // Filter by language
        if ($request->has('language')) {
            $query->whereJsonContains('languages', $request->query('language'));
        }

        // Filter by provider/location (canonical via SpecialistAssignment)
        if ($request->has('provider_id')) {
            $query->whereHas('assignments', function ($q) use ($request) {
                $q->where('provider_id', $request->query('provider_id'))
                  ->eligible();
            });
        }

        if ($request->has('location_id')) {
            $query->whereHas('assignments', function ($q) use ($request) {
                $q->where('location_id', $request->query('location_id'))
                  ->eligible();
            });
        }

        // Filter by role at provider/location
        if ($request->has('role') && ($request->has('provider_id') || $request->has('location_id'))) {
            $query->whereHas('assignments', function ($q) use ($request) {
                $q->where('role', $request->query('role'))
                  ->eligible();
                if ($request->has('provider_id')) {
                    $q->where('provider_id', $request->query('provider_id'));
                }
                if ($request->has('location_id')) {
                    $q->where('location_id', $request->query('location_id'));
                }
            });
        }

        // Filter by provider
        if ($request->has('provider_id')) {
            $query->where('provider_id', $request->query('provider_id'));
        }

        // Sorting options
        $sortBy = $request->query('sort_by', 'rating');
        $sortOrder = $request->query('sort_order', 'desc');

        $validSortFields = ['rating', 'review_count', 'years_experience', 'follower_count', 'name', 'created_at'];
        if (in_array($sortBy, $validSortFields)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('rating', 'desc');
        }

        $perPage = $request->query('per_page', 20);
        $perPage = min($perPage, 100); // Max 100 per page

        $specialists = $query->with(['assignments' => function ($q) {
            $q->eligible()->with('provider', 'location');
        }, 'provider'])->paginate($perPage);

        return response()->json($specialists);
    }

    public function show(Request $request, string $idOrHandle): JsonResponse
    {
        $specialist = Specialist::where('active', true)
            ->where(function ($q) use ($idOrHandle) {
                $q->where('id', $idOrHandle)->orWhere('handle', $idOrHandle);
            })
            ->with(['provider.providerType', 'assignments' => function ($q) {
                $q->eligible()->with('provider.providerType', 'location');
            }])
            ->first();

        if (!$specialist) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        // Public service cards must reflect active assignments and the branch
        // catalog. Global specialist_service rows alone can expose unrelated
        // provider services and ignore branch availability/pricing.
        $services = collect();
        $specialistServiceIds = \DB::table('specialist_service')->where('specialist_id', $specialist->id)->pluck('service_id');
        foreach ($specialist->assignments as $assignment) {
            $locations = $assignment->location_id
                ? collect([$assignment->location])
                : \App\Models\Location::query()->where('provider_id', $assignment->provider_id)
                    ->where('is_active', true)->where('accepting_online_bookings', true)->get();
            foreach ($locations->filter() as $location) {
                $branchServices = app(\App\Domain\Catalog\Queries\BranchCatalogQuery::class)
                    ->queryAvailableServices($assignment->provider_id, $location->id)
                    ->whereIn('services.id', $specialistServiceIds)
                    ->where('services.active', true)
                    ->where(fn ($query) => $query->whereNull('location_service.online_booking_enabled')->orWhere('location_service.online_booking_enabled', true))
                    ->get();
                foreach ($branchServices as $service) {
                    $service->image_url = Media::legacyImageUrl($service->image_path);
                    $service->price = $service->pivot_price_override ?? $service->price;
                    $service->duration = $service->pivot_duration_override ?? $service->duration;
                    $service->currency = 'UGX';
                    $service->provider_id = $assignment->provider_id;
                    $service->provider_slug = $assignment->provider?->slug;
                    $service->provider_name = $assignment->provider?->display_name;
                    $service->location_id = $location->id;
                    $service->location_name = $location->name;
                    $services->push($service);
                }
            }
        }
        $services = $services->unique(fn ($service) => $service->id . ':' . $service->location_id)->values();

        // Availability is resolved by the shared booking engine at the
        // selected assignment and location. Do not query the absent legacy
        // specialist_schedules table or imply independent hours here.
        $operatingHours = [];

        // Get reviews for this specialist
        $reviews = \DB::table('reviews')
            ->join('customers', 'reviews.customer_id', '=', 'customers.id')
            ->where('reviews.specialist_id', $specialist->id)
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
            ->where('specialist_id', $specialist->id)
            ->where('status', '!=', 'cancelled')
            ->count();

        // Get specialist activity feed
        $activities = $specialist->activities()
            ->limit(10)
            ->get()
            ->map(function ($activity) {
                return [
                    'id' => $activity->id,
                    'type' => $activity->type,
                    'message' => $activity->message,
                    'data' => $activity->data,
                    'created_at' => $activity->created_at,
                ];
            });

        // Get similar specialists based on specialties and services
        $providerIds = $specialist->assignments->pluck('provider_id')->filter()->unique()->values();
        $similarSpecialists = Specialist::where('active', true)
            ->where('id', '!=', $specialist->id)
            ->where(function ($matches) use ($specialist, $providerIds) {
                $matches->where(function ($q) use ($specialist) {
                    $specialties = is_array($specialist->specialties) ? $specialist->specialties : [];
                    foreach ($specialties as $specialty) {
                        $q->orWhereJsonContains('specialties', $specialty);
                    }
                })->orWhereHas('assignments', function ($assignmentQuery) use ($providerIds) {
                    $assignmentQuery->eligible()->whereIn('provider_id', $providerIds);
                });
            })
            ->with(['provider', 'assignments' => function ($q) {
                $q->where('specialist_assignments.status', 'active')->with('provider');
            }])
            ->limit(4)
            ->get()
            ->map(function ($s) {
                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'handle' => $s->handle,
                    'role' => $s->role,
                    'photo' => $s->photo_url,
                    'rating' => $s->rating ?? 0,
                    'review_count' => $s->review_count ?? 0,
                    'specialties' => $s->specialties,
                    'provider' => $s->provider ? [
                        'id' => $s->provider->id,
                        'name' => $s->provider->display_name,
                    ] : null,
                ];
            });

        $primaryAssignment = $specialist->assignments->first();
        $primaryProvider = $primaryAssignment?->provider;
        return response()->json([
            'id' => $specialist->id,
            'name' => $specialist->name,
            'handle' => $specialist->handle,
            'role' => $specialist->role,
            'bio' => $specialist->bio,
            'specialties' => $specialist->specialties,
            'languages' => $specialist->languages,
            'qualifications' => $specialist->qualifications,
            'portfolio' => $specialist->publicPortfolio(),
            'photo' => $specialist->photo_url,
            'photo_url' => $specialist->photo_url,
            'profile_image' => $specialist->photo_url,
            'skills' => $specialist->skills,
            'years_experience' => $specialist->years_experience,
            'certifications' => $specialist->certifications,
            'rating' => $specialist->rating ?? 0,
            'review_count' => $reviews->count(),
            'total_bookings' => $bookingCount,
            'follower_count' => $specialist->follower_count ?? 0,
            'favorite_count' => $specialist->favorite_count ?? 0,
            'achievements' => $specialist->achievements,
            'career_timeline' => $specialist->career_timeline,
            'active' => $specialist->is_active,
            'provider' => $primaryProvider ? [
                'id' => $primaryProvider->id,
                'name' => $primaryProvider->name,
                'display_name' => $primaryProvider->display_name,
                'slug' => $primaryProvider->slug,
                'logo' => $primaryProvider->logo_url,
                'provider_type' => $primaryProvider->providerTypeKey(),
                'location_id' => $primaryAssignment->location_id,
                'location_name' => $primaryAssignment->location?->name,
                'address' => $primaryAssignment->location?->address,
                'phone' => $primaryAssignment->location?->phone ?? $primaryProvider->phone,
                'timezone' => $primaryAssignment->location?->timezone ?? $primaryProvider->timezone,
            ] : null,
            'salons' => $specialist->assignments->map(function ($assignment) {
                return [
                    'id' => $assignment->provider->id,
                    'name' => $assignment->provider->display_name,
                    'slug' => $assignment->provider->slug,
                    'logo' => $assignment->provider->logo_url,
                    'location_id' => $assignment->location_id,
                    'location_name' => $assignment->location?->name,
                    'address' => $assignment->location?->address,
                    'phone' => $assignment->location?->phone ?? $assignment->provider->phone,
                ];
            }),
            'services' => $services,
            'operating_hours' => $operatingHours,
            'reviews' => $reviews,
            'similar_specialists' => $similarSpecialists,
            'activities' => $activities,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string',
            'phone' => 'nullable|string',
            'email' => 'nullable|email',
            'handle' => 'nullable|string|unique:specialists,handle',
            'bio' => 'nullable|string',
            'specialties' => 'nullable|array',
            'languages' => 'nullable|array',
            'qualifications' => 'nullable|array',
            'portfolio' => 'prohibited',
            'photo' => 'prohibited',
            'active' => 'sometimes|boolean',
        ]);

        $specialist = Specialist::create($validated);

        return response()->json($specialist, 201);
    }

    public function update(Request $request, Specialist $specialist): JsonResponse
    {
        if (!$this->managesSpecialist($specialist)) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string',
            'phone' => 'nullable|string',
            'email' => 'nullable|email',
            'handle' => 'nullable|string|unique:specialists,handle,' . $specialist->id,
            'bio' => 'nullable|string',
            'specialties' => 'nullable|array',
            'languages' => 'nullable|array',
            'qualifications' => 'nullable|array',
            'portfolio' => 'prohibited',
            'photo' => 'prohibited',
            'active' => 'sometimes|boolean',
        ]);

        $specialist->update($validated);

        return response()->json($specialist);
    }

    public function destroy(Specialist $specialist): JsonResponse
    {
        if (!$this->managesSpecialist($specialist)) {
            return response()->json(['message' => 'Specialist not found'], 404);
        }

        $specialist->delete();

        return response()->json(null, 204);
    }

    /**
     * Update the provider-scoped assignment (role, active status, rates).
     * This edits the relationship, not the global specialist identity.
     */
    public function updateAssignment(Request $request, string $provider, string $specialist): JsonResponse
    {
        $providerModel = $this->resolveManagedProvider($provider);
        if (!$providerModel) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        $assignment = \App\Models\SpecialistAssignment::where('provider_id', $providerModel->id)
            ->where('specialist_id', $specialist)
            ->latest('created_at')
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'Specialist assignment not found'], 404);
        }

        $validated = $request->validate([
            'role' => 'sometimes|string',
            'employment_type' => 'sometimes|string|in:employee,freelancer,contractor,EMPLOYEE,FREELANCER,CONTRACTOR',
            'is_primary' => 'sometimes|boolean',
            'commission_rate' => 'sometimes|nullable|numeric',
            'hourly_rate' => 'sometimes|nullable|numeric',
            'status' => 'sometimes|string|in:active,inactive,terminated,ACTIVE,INACTIVE,TERMINATED',
            'active' => 'sometimes|boolean',
        ]);

        $data = $validated;

        if (array_key_exists('active', $data)) {
            $data['status'] = $data['active'] ? 'ACTIVE' : 'INACTIVE';
            unset($data['active']);
        }

        if (isset($data['role'])) {
            $roleMap = [
                'owner' => 'OWNER',
                'manager' => 'MANAGER',
                'staff' => 'SPECIALIST',
                'receptionist' => 'SPECIALIST',
                'senior_specialist' => 'SENIOR_SPECIALIST',
                'specialist' => 'SPECIALIST',
                'trainee' => 'TRAINEE',
            ];
            $normalized = strtolower($data['role']);
            $data['role'] = $roleMap[$normalized] ?? strtoupper($data['role']);

            if (!in_array($data['role'], ['OWNER', 'MANAGER', 'SENIOR_SPECIALIST', 'SPECIALIST', 'TRAINEE'], true)) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => ['role' => ['Invalid assignment role.']],
                ], 422);
            }
        }

        if (isset($data['status'])) {
            $data['status'] = strtoupper($data['status']);
        }

        if (isset($data['employment_type'])) {
            $data['employment_type'] = strtoupper($data['employment_type']);
        }

        $assignment->update($data);

        $specialistModel = $assignment->specialist;
        $specialistModel->pivot = (object) [
            'role' => $assignment->role,
            'employment_type' => $assignment->employment_type,
            'is_primary' => $assignment->is_primary,
            'status' => $assignment->status,
            'assignment_id' => $assignment->id,
        ];

        return response()->json($specialistModel);
    }

    /**
     * Remove a specialist from the provider by deleting the assignment.
     * The global specialist identity is preserved.
     */
    public function destroyAssignment(string $provider, string $specialist): JsonResponse
    {
        $providerModel = $this->resolveManagedProvider($provider);
        if (!$providerModel) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        $assignment = \App\Models\SpecialistAssignment::where('provider_id', $providerModel->id)
            ->where('specialist_id', $specialist)
            ->first();

        if (!$assignment) {
            return response()->json(['message' => 'Specialist assignment not found'], 404);
        }

        $assignment->delete();

        return response()->json(null, 204);
    }

    private function resolveManagedProvider(string $provider): ?\App\Models\Provider
    {
        $providerModel = \App\Models\Provider::where('id', $provider)
            ->orWhere('slug', $provider)
            ->first();

        $current = auth()->user()?->currentProvider();

        if (!$providerModel || !$current || $providerModel->id !== $current->id) {
            return null;
        }

        return $providerModel;
    }

    private function managesSpecialist(Specialist $specialist): bool
    {
        $current = auth()->user()?->currentProvider();

        if (!$current) {
            return false;
        }

        return $specialist->assignments()
            ->where('provider_id', $current->id)
            ->eligible()
            ->exists();
    }
}
