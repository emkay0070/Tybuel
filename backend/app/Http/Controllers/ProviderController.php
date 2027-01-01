<?php

namespace App\Http\Controllers;

use App\Models\Provider;
use App\Services\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ProviderController extends Controller
{
    protected MediaService $mediaService;
    protected \App\Services\NotificationService $notificationService;

    public function __construct(MediaService $mediaService, \App\Services\NotificationService $notificationService)
    {
        $this->mediaService = $mediaService;
        $this->notificationService = $notificationService;
    }

    /**
     * Display a listing of providers with search and filtering
     */
    public function index(Request $request): JsonResponse
    {
        $query = Provider::query();

        // Search by display name or slug
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('display_name', 'like', "%{$search}%")
                  ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        // Filter by type through the canonical Provider Type relationship.
        if ($request->has('type')) {
            $query->byType($request->input('type'));
        }

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter by active status
        if ($request->has('active')) {
            $query->where('active', $request->boolean('active'));
        }

        // Load relationships based on type
        $query->with(['specialists', 'providerType', 'businessCategory:id,slug,name']);

        $providers = $query->paginate(20);

        // Expose the canonical key without removing the legacy-compatible
        // `type` attribute (which is itself derived from this relationship).
        $providers->getCollection()->each(function (Provider $provider) {
            $provider->setAttribute('provider_type', $provider->providerTypeKey());
            // Avoid serializing the loaded relation object under the same
            // snake_case key; `provider_type` must remain the string key.
            $provider->makeHidden('providerType');
        });

        return response()->json($providers);
    }

    /**
     * Display the specified provider with full profile details
     */
    public function show(Request $request, string $id): JsonResponse
    {
        // Check if $id is a valid UUID format
        $isUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id);

        // NOTE: specialists are deliberately NOT eager-loaded through the
        // `specialists` relation — that relation is a hasMany keyed on the
        // legacy `specialists.provider_id` column, which stays NULL under the
        // Specialist Global Identity architecture (membership is expressed
        // only through SpecialistAssignment). Resolving them that way made
        // every provider created through onboarding show an empty roster.
        $query = Provider::with([
            'providerType',
            'businessCategory',
            'services' => function ($query) {
                $query->where('active', true);
            },
            'reviews' => function ($query) {
                $query->latest()->limit(10);
            }
        ]);

        if ($isUuid) {
            $query->where('id', $id);
        } else {
            $query->where('slug', $id);
        }

        $provider = $query->first();

        if (!$provider) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        // Notify provider owner if no services are configured
        // Only trigger this on the main provider show endpoint, not on sub-resource endpoints
        try {
            if ($provider->relationLoaded('services') && (empty($provider->services) || count($provider->services) === 0)) {
                // Get provider owner contact info
                $ownerEmail = $provider->email;
                $ownerPhone = $provider->phone;
                
                // Only notify if we have contact information and provider is active
                if (($ownerEmail || $ownerPhone) && $provider->active) {
                    // Use a cache key to avoid spamming notifications (notify once per day)
                    $cacheKey = "provider_no_services_notification_{$provider->id}";
                    if (!\Illuminate\Support\Facades\Cache::has($cacheKey)) {
                        $this->notificationService->notifyProviderMissingServices(
                            $provider->id,
                            $provider->display_name,
                            $ownerEmail,
                            $ownerPhone
                        );
                        // Cache for 24 hours
                        \Illuminate\Support\Facades\Cache::put($cacheKey, true, now()->addHours(24));
                    }
                }
            }
        } catch (\Exception $e) {
            // Don't let notification errors break the provider response
            \Log::warning('Failed to send missing services notification', [
                'provider_id' => $provider->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Resolve the roster through the ONE canonical membership predicate:
        // an active Specialist holding an eligible SpecialistAssignment for
        // THIS provider. Global specialist identities carry no provider_id,
        // so anything keyed on that legacy column returns nothing for
        // onboarding-created teams. The assignment is also surfaced as
        // `pivot` (mirroring SpecialistController::updateAssignment) so
        // consumers can read the provider-scoped role/status.
        $specialists = \App\Models\Specialist::where('active', true)
            ->whereHas('assignments', function ($assignmentQuery) use ($provider) {
                $assignmentQuery->where('provider_id', $provider->id)
                    ->eligible();
            })
            ->with(['assignments' => function ($assignmentQuery) use ($provider) {
                $assignmentQuery->where('provider_id', $provider->id)
                    ->eligible();
            }])
            ->get()
            ->map(function ($specialist) {
                $assignment = $specialist->assignments->first();
                if ($assignment) {
                    $specialist->setAttribute('pivot', [
                        'id'            => $assignment->id,
                        'assignment_id' => $assignment->id,
                        'role'          => $assignment->role,
                        'status'        => $assignment->status,
                        'active'        => strtoupper((string) $assignment->status) === 'ACTIVE',
                        'location_id'   => $assignment->location_id,
                    ]);
                }

                return $specialist;
            });

        // Get operating hours
        $operatingHours = [];
        for ($day = 0; $day <= 6; $day++) {
            $schedule = \App\Models\ProviderSchedule::where('provider_id', $provider->id)
                ->where('day_of_week', $day)
                ->where('effective_date', '<=', now()->toDateString())
                ->where(function ($query) {
                    $query->whereNull('expires_date')
                        ->orWhere('expires_date', '>=', now()->toDateString());
                })
                ->orderByDesc('effective_date')
                ->first();

            $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            $operatingHours[] = [
                'day' => $dayNames[$day],
                'day_of_week' => $day,
                'open' => $schedule && !$schedule->is_closed ? $schedule->open_time : null,
                'close' => $schedule && !$schedule->is_closed ? $schedule->close_time : null,
                'is_closed' => $schedule ? $schedule->is_closed : true,
            ];
        }

        // Get first available slot
        $availabilityEngine = new \App\Services\AvailabilityEngine();
        $firstAvailable = $availabilityEngine->getFirstAvailableSlot($provider->id, $provider->location_id);

        return response()->json([
            'id' => $provider->id,
            'type' => $provider->providerTypeKey(),
            'provider_type' => $provider->providerTypeKey(),
            'status' => $provider->status,
            'category_slug' => $provider->businessCategory?->slug,
            'business_category' => $provider->businessCategory?->only(['slug', 'name', 'default_specialist_label', 'default_appointment_label']),
            'name' => $provider->display_name,
            'display_name' => $provider->display_name,
            'slug' => $provider->slug,
            'description' => $provider->description,
            'logo_url' => $provider->logo_url,
            'cover_image_url' => $provider->cover_image_url,
            'logo' => $provider->logo_url,
            'cover_image' => $provider->cover_image_url,
            'phone' => $provider->phone,
            'email' => $provider->email,
            'website' => $provider->website,
            'location' => $provider->location,
            'primary_location_id' => $provider->location_id,
            'locations' => \App\Models\Location::where('provider_id', $provider->id)
                ->where('is_active', true)
                ->where('accepting_online_bookings', true)
                ->orderByDesc('is_primary')
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'address', 'city', 'timezone', 'is_primary']),
            'social_links' => $provider->social_links,
            'timezone' => $provider->timezone,
            'rating' => $provider->rating,
            'review_count' => $provider->review_count,
            'active' => $provider->active,
            'operating_hours' => $operatingHours,
            'first_available_slot' => $firstAvailable,
            'specialists' => $specialists,
            'services' => $provider->services,
            'reviews' => $provider->reviews,
        ]);
    }

    /**
     * Get operationally assignable specialists for a provider
     * Returns only specialists with active SpecialistAssignment for this provider
     */
    public function assignableSpecialists(Request $request, string $provider): JsonResponse
    {
        // Check if $provider is a valid UUID format
        $isUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $provider);

        $query = Provider::query();

        if ($isUuid) {
            $query->where('id', $provider);
        } else {
            $query->where('slug', $provider);
        }

        $providerRecord = $query->first();

        if (!$providerRecord) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        // Get optional location_id from request
        $locationId = $request->query('location_id');
        // Optional service allocation filter: only professionals allocated to
        // the selected service (canonical specialist_service relationship).
        $serviceId = $request->query('service_id');

        // Query specialists with active assignments for this provider
        // Use ONLY the assignments relationship (canonical domain model)
        // Specialists work for providers via SpecialistAssignment, not direct ownership
        if ($serviceId && $locationId) {
            $specialists = app(\App\Services\EligibleSpecialistService::class)
                ->forService($providerRecord->id, $locationId, $serviceId);
        } else {
            $specialists = \App\Models\Specialist::where('active', true)
                ->whereHas('assignments', function ($assignmentQuery) use ($providerRecord, $locationId) {
                    $assignmentQuery->where('provider_id', $providerRecord->id)->eligible();
                    if ($locationId) {
                        $assignmentQuery->where(fn ($q) => $q->whereNull('location_id')->orWhere('location_id', $locationId));
                    }
                })
                ->when($serviceId, fn ($q) => $q->whereIn('id', fn ($sub) => $sub->select('specialist_id')->from('specialist_service')->where('service_id', $serviceId)))
                ->orderBy('name')->get();
        }

        return response()->json($specialists);
    }

    /** Public online-bookable services for one validated provider location. */
    public function publicBranchServices(string $provider, string $location): JsonResponse
    {
        $providerQuery = Provider::query()->where('active', true);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $provider)) {
            $providerQuery->whereKey($provider);
        } else {
            $providerQuery->where('slug', $provider);
        }
        $providerRecord = $providerQuery->firstOrFail();
        $locationRecord = \App\Models\Location::query()->whereKey($location)
            ->where('provider_id', $providerRecord->id)->where('is_active', true)
            ->where('accepting_online_bookings', true)->firstOrFail();

        $services = app(\App\Domain\Catalog\Queries\BranchCatalogQuery::class)
            ->queryAvailableServices($providerRecord->id, $locationRecord->id)
            ->where('services.active', true)
            ->where(fn ($query) => $query->whereNull('location_service.online_booking_enabled')->orWhere('location_service.online_booking_enabled', true))
            ->orderBy('services.name')->get()
            ->map(function ($service) use ($locationRecord) {
                $row = $service->toArray();
                $row['price'] = $service->pivot_price_override ?? $service->price;
                $row['duration'] = $service->pivot_duration_override ?? $service->duration;
                $row['currency'] = 'UGX';
                $row['location_id'] = $locationRecord->id;
                return $row;
            });

        return response()->json($services);
    }

    private function canManageProvider(Provider $provider): bool
    {
        $current = auth()->user()?->currentProvider();

        return $current !== null
            && ($current->id === $provider->id || $current->slug === $provider->slug);
    }

    /**
     * Store a newly created provider
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => [
                'required_without:provider_type_id',
                'string',
                Rule::exists('provider_types', 'key')->where('is_active', true),
            ],
            'provider_type_id' => [
                'required_without:type',
                'uuid',
                Rule::exists('provider_types', 'id')->where('is_active', true),
            ],
            'display_name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255|unique:providers,slug',
            'description' => 'nullable|string',
            'logo' => 'nullable|image|max:2048',
            'cover_image' => 'nullable|image|max:2048',
            'phone' => 'nullable|string',
            'email' => 'nullable|email',
            'website' => 'nullable|url',
            'location' => 'nullable|array',
            'social_links' => 'nullable|array',
            'settings' => 'nullable|array',
            'active' => 'boolean',
        ]);

        $data = $validated;

        // A provider must exist and have authorized membership before branding upload.
        abort_if($request->hasFile('logo') || $request->hasFile('cover_image'),422,'Add branding after provider creation.');
        $provider = Provider::create($data);
        $provider->load('providerType');
        $provider->setAttribute('provider_type', $provider->providerTypeKey());
        $provider->makeHidden('providerType');

        return response()->json($provider, 201);
    }

    /**
     * Update the specified provider
     */
    public function update(Request $request, string $id): JsonResponse
    {
        \Log::info('ProviderController::update called', [
            'provider_id' => $id,
            'content_type' => $request->header('Content-Type'),
            'has_cover_image_file' => $request->hasFile('cover_image'),
            'all_files' => array_keys($request->allFiles()),
            'all_data' => array_keys($request->all()),
            'all_input' => $request->all(),
            'request_method' => $request->method(),
        ]);

        $provider = Provider::where('id', $id)->orWhere('slug', $id)->firstOrFail();

        if (!$this->canManageProvider($provider)) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        try {
            $validated = $request->validate([
                'type' => [
                    'sometimes',
                    'string',
                    Rule::exists('provider_types', 'key'),
                ],
                'provider_type_id' => [
                    'sometimes',
                    'uuid',
                    Rule::exists('provider_types', 'id'),
                ],
                'status' => 'sometimes|in:pending,active,suspended,inactive',
                'display_name' => 'sometimes|string|max:255',
                'slug' => 'sometimes|string|max:255|unique:providers,slug,' . $id,
                'description' => 'sometimes|string',
                'logo' => 'sometimes|image|max:10240',
                'cover_image' => 'sometimes|image|max:10240',
                'phone' => 'sometimes|string',
                'email' => 'sometimes|email',
                'website' => 'sometimes|url',
                'location' => 'sometimes|array',
                'social_links' => 'sometimes|array',
                'settings' => 'sometimes|array',
                'rating' => 'sometimes|numeric|min:0|max:5',
                'review_count' => 'sometimes|integer|min:0',
                'active' => 'sometimes|boolean',
            ]);
            \Log::info('Validation passed', ['validated' => array_keys($validated)]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed', ['errors' => $e->errors()]);
            throw $e;
        }

        $data = $validated;

        // Handle logo upload
        if ($request->hasFile('logo')) {
            $media = $this->mediaService->upload($request->file('logo'), [
                'provider_id' => $provider->id,
                'directory' => 'providers/logos',
                'alt_text' => $data['display_name'] ?? $provider->display_name . ' logo',
            ]);
            $data['logo'] = $media->id;
        }

        // Handle cover image upload
        if ($request->hasFile('cover_image')) {
            \Log::info('Processing cover image upload');
            $media = $this->mediaService->upload($request->file('cover_image'), [
                'provider_id' => $provider->id,
                'directory' => 'providers/covers',
                'alt_text' => $data['display_name'] ?? $provider->display_name . ' cover image',
            ]);
            $data['cover_image'] = $media->id;
            \Log::info('Cover image uploaded', ['media_id' => $media->id]);
        }

        $provider->update($data);

        \Log::info('Provider updated', [
            'provider_id' => $provider->id,
            'cover_image' => $provider->cover_image,
        ]);

        // Load media relationships for response
        $provider->load('coverImageMedia', 'logoMedia', 'providerType');
        $provider->setAttribute('provider_type', $provider->providerTypeKey());
        $provider->makeHidden('providerType');

        return response()->json($provider);
    }

    /**
     * Remove the specified provider
     */
    public function destroy(string $id): JsonResponse
    {
        $provider = Provider::where('id', $id)->orWhere('slug', $id)->firstOrFail();

        if (!$this->canManageProvider($provider)) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        $provider->delete();

        return response()->json(['message' => 'Provider deleted successfully']);
    }

    /**
     * Check if a slug is available for a new provider
     */
    public function checkSlug(Request $request): JsonResponse
    {
        $request->validate([
            'slug' => 'required|string|min:3|max:255',
        ]);

        $slug = $request->input('slug');
        $slug = strtolower(preg_replace('/[^a-z0-9]+/', '-', $slug));

        $exists = Provider::where('slug', $slug)->exists();

        if ($exists) {
            // Generate suggestions
            $suggestions = [];
            for ($i = 1; $i <= 3; $i++) {
                $suggestion = $slug . '-' . $i;
                if (!Provider::where('slug', $suggestion)->exists()) {
                    $suggestions[] = $suggestion;
                }
            }

            return response()->json([
                'available' => false,
                'suggestions' => $suggestions,
            ]);
        }

        return response()->json([
            'available' => true,
        ]);
    }
}
