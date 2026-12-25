<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\Service;
use App\Models\Specialist;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class DiscoverController extends Controller
{
    /**
     * Shared specialist payload for featured/trending discovery.
     *
     * Specialists are linked to businesses through `specialist_assignments`
     * (their own `provider_id` is usually null), so the provider is resolved
     * from the first active assignment — the customer portal's specialist
     * drawer needs `provider.id` to deep-link into the booking flow, and the
     * assignment rows also carry the location context.
     */
    private function specialistPayload(Specialist $specialist): array
    {
        $provider = $specialist->provider
            ?? $specialist->assignments->first()?->provider;

        return [
            'id'             => $specialist->id,
            'name'           => $specialist->name,
            'handle'         => $specialist->handle,
            'role'           => $specialist->role,
            'photo_url' => $specialist->photo_url,
            'photo' => $specialist->photo_url,
            'specialties'    => $specialist->specialties,
            'rating'         => $specialist->rating ?? 0,
            'review_count'   => $specialist->review_count ?? 0,
            'follower_count' => $specialist->follower_count ?? 0,
            'trending_score' => $specialist->trending_score,
            'view_count'     => $specialist->view_count,
            'provider'       => $provider ? [
                'id'           => $provider->id,
                'name'         => $provider->display_name,
                'display_name' => $provider->display_name,
                'slug'         => $provider->slug,
            ] : null,
            'assignments'    => $specialist->assignments->map(fn ($assignment) => [
                'provider_id' => $assignment->provider_id,
                'location_id' => $assignment->location_id,
            ])->values(),
        ];
    }

    public function featured(Request $request): JsonResponse
    {
        $limit = $request->query('limit', 6);
        $type  = $request->query('type'); // 'provider', 'service', 'specialist', or null for all

        $data = [];

        if (!$type || $type === 'provider') {
            $data['providers'] = Provider::where('is_featured', true)
                ->with('primaryLocation')
                ->limit($limit)
                ->get()
                ->map(function ($provider) {
                    return [
                        'id'           => $provider->id,
                        'display_name' => $provider->display_name,
                        'slug'         => $provider->slug,
                        'logo_url' => $provider->logo_url,
                        'cover_image_url' => $provider->cover_image_url,
                        'logo' => $provider->logo_url,
                        'address'      => $provider->primaryLocation?->address,
                        'city'         => $provider->primaryLocation?->city,
                        'rating'       => $provider->rating ?? 0,
                        'review_count' => $provider->review_count ?? 0,
                    ];
                });
        }

        if (!$type || $type === 'service') {
            $data['services'] = Service::where('is_featured', true)
                ->where('active', true)
                ->with('provider')
                ->limit($limit)
                ->get()
                ->map(function ($service) {
                    return [
                        'id'          => $service->id,
                        'name'        => $service->name,
                        'description' => $service->description,
                        'category'    => $service->category,
                        'price'       => $service->price,
                        'duration'    => $service->duration,
                        'image_url'   => $service->image_url,
                        'rating'      => $service->rating ?? 0,
                        'popularity'  => $service->bookings_count ?? 0,
                        'provider'    => $service->provider ? [
                            'id'           => $service->provider->id,
                            'display_name' => $service->provider->display_name,
                            'slug'         => $service->provider->slug,
                        ] : null,
                    ];
                });
        }

        if (!$type || $type === 'specialist') {
            $data['specialists'] = Specialist::where('is_featured', true)
                ->where('active', true)
                ->with(['provider', 'assignments.provider'])
                ->limit($limit)
                ->get()
                ->map(fn ($specialist) => $this->specialistPayload($specialist));
        }

        return response()->json($data);
    }

    public function trending(Request $request): JsonResponse
    {
        $limit = $request->query('limit', 6);
        $type  = $request->query('type'); // 'provider', 'service', 'specialist', or null for all

        $data = [];

        if (!$type || $type === 'provider') {
            $data['providers'] = Provider::orderBy('trending_score', 'desc')
                ->with('primaryLocation')
                ->limit($limit)
                ->get()
                ->map(function ($provider) {
                    return [
                        'id'             => $provider->id,
                        'display_name'   => $provider->display_name,
                        'slug'           => $provider->slug,
                        'logo_url' => $provider->logo_url,
                        'cover_image_url' => $provider->cover_image_url,
                        'logo' => $provider->logo_url,
                        'address'        => $provider->primaryLocation?->address,
                        'city'           => $provider->primaryLocation?->city,
                        'rating'         => $provider->rating ?? 0,
                        'review_count'   => $provider->review_count ?? 0,
                        'trending_score' => $provider->trending_score,
                        'view_count'     => $provider->view_count,
                    ];
                });
        }

        if (!$type || $type === 'service') {
            $data['services'] = Service::where('active', true)
                ->orderBy('trending_score', 'desc')
                ->with('provider')
                ->limit($limit)
                ->get()
                ->map(function ($service) {
                    return [
                        'id'             => $service->id,
                        'name'           => $service->name,
                        'description'    => $service->description,
                        'category'       => $service->category,
                        'price'          => $service->price,
                        'duration'       => $service->duration,
                        'image_url'      => $service->image_url,
                        'rating'         => $service->rating ?? 0,
                        'popularity'     => $service->bookings_count ?? 0,
                        'trending_score' => $service->trending_score,
                        'view_count'     => $service->view_count,
                        'provider'       => $service->provider ? [
                            'id'           => $service->provider->id,
                            'display_name' => $service->provider->display_name,
                            'slug'         => $service->provider->slug,
                        ] : null,
                    ];
                });
        }

        if (!$type || $type === 'specialist') {
            $data['specialists'] = Specialist::where('active', true)
                ->orderBy('trending_score', 'desc')
                ->with(['provider', 'assignments.provider'])
                ->limit($limit)
                ->get()
                ->map(fn ($specialist) => $this->specialistPayload($specialist));
        }

        return response()->json($data);
    }

    public function setFeatured(Request $request): JsonResponse
    {
        $request->validate([
            'type'     => 'required|in:provider,service,specialist',
            'id'       => 'required|uuid',
            'featured' => 'required|boolean',
        ]);

        $type     = $request->input('type');
        $id       = $request->input('id');
        $featured = $request->input('featured');

        $model = match ($type) {
            'provider'   => Provider::find($id),
            'service'    => Service::find($id),
            'specialist' => Specialist::find($id),
        };

        if (!$model) {
            return response()->json(['message' => 'Resource not found'], 404);
        }

        $model->is_featured = $featured;
        $model->save();

        return response()->json(['message' => 'Featured status updated', 'is_featured' => $model->is_featured]);
    }

    public function refreshTrendingScores(Request $request): JsonResponse
    {
        $trendingService = app(\App\Services\TrendingScoreService::class);
        $type = $request->query('type'); // 'provider', 'service', 'specialist', or null for all

        if (!$type || $type === 'provider') {
            $trendingService->refreshAllProviderScores();
        }

        if (!$type || $type === 'service') {
            $trendingService->refreshAllServiceScores();
        }

        if (!$type || $type === 'specialist') {
            $trendingService->refreshAllSpecialistScores();
        }

        return response()->json(['message' => 'Trending scores refreshed']);
    }
}
