<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\Specialist;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SearchController extends Controller
{
    /**
     * Universal search across all entities
     */
    public function universal(Request $request): JsonResponse
    {
        $query = $request->get('q', '');
        $limit = $request->get('limit', 10);
        $type = $request->get('type', 'all'); // all, providers, specialists, services

        if (strlen($query) < 2) {
            return response()->json([
                'providers' => [],
                'specialists' => [],
                'services' => [],
                'total' => 0,
            ]);
        }

        $results = [
            'providers' => [],
            'specialists' => [],
            'services' => [],
            'total' => 0,
        ];

        // Search providers
        if ($type === 'all' || $type === 'providers') {
            $providers = Provider::query()
                ->with('providerType')
                ->where('display_name', 'ILIKE', "%{$query}%")
                ->orWhere('description', 'ILIKE', "%{$query}%")
                ->orWhere('location', 'ILIKE', "%{$query}%")
                ->where('status', 'active')
                ->limit($limit)
                ->get();

            $results['providers'] = $providers->map(function ($provider) {
                $providerTypeKey = $provider->providerTypeKey();

                return [
                    'id' => $provider->id,
                    'type' => 'provider',
                    'provider_type' => $providerTypeKey,
                    'display_name' => $provider->display_name,
                    'slug' => $provider->slug,
                    'description' => $provider->description,
                    'type_label' => $providerTypeKey !== null ? ucfirst($providerTypeKey) : null,
                    'location' => $provider->location,
                    'rating' => $provider->rating ?? 0,
                    'review_count' => $provider->review_count ?? 0,
                    'logo_url' => $provider->logo_url,
                    'logo' => $provider->logo_url,
                    'cover_image_url' => $provider->cover_image_url,
                    'cover_image' => $provider->cover_image_url,
                ];
            })->toArray();
        }

        // Search specialists
        if ($type === 'all' || $type === 'specialists') {
            $specialists = Specialist::query()
                ->where('name', 'ILIKE', "%{$query}%")
                ->orWhere('headline', 'ILIKE', "%{$query}%")
                ->orWhere('bio', 'ILIKE', "%{$query}%")
                ->orWhereJsonContains('skills', $query)
                ->where('active', true)
                ->with(['provider'])
                ->limit($limit)
                ->get();

            $results['specialists'] = $specialists->map(function ($specialist) {
                return [
                    'id' => $specialist->id,
                    'type' => 'specialist',
                    'name' => $specialist->name,
                    'handle' => $specialist->handle,
                    'role' => $specialist->headline,
                    'bio' => $specialist->bio,
                    'skills' => $specialist->skills,
                    'years_experience' => $specialist->years_experience,
                    'rating' => $specialist->rating ?? 0,
                    'review_count' => $specialist->review_count ?? 0,
                    'photo_url' => $specialist->photo_url,
                    'photo' => $specialist->photo_url,
                    'profile_image' => $specialist->photo_url,
                    'provider' => $specialist->provider ? [
                        'id' => $specialist->provider->id,
                        'display_name' => $specialist->provider->display_name,
                        'slug' => $specialist->provider->slug,
                    ] : null,
                ];
            })->toArray();
        }

        // Search services
        if ($type === 'all' || $type === 'services') {
            $services = Service::query()
                ->where('name', 'ILIKE', "%{$query}%")
                ->orWhere('description', 'ILIKE', "%{$query}%")
                ->orWhere('category', 'ILIKE', "%{$query}%")
                ->where('active', true)
                ->with(['provider'])
                ->limit($limit)
                ->get();

            $results['services'] = $services->map(function ($service) {
                $provider = $service->provider;
                return [
                    'id'          => $service->id,
                    'type'        => 'service',
                    'name'        => $service->name,
                    'image_url'   => $service->image_url,
                    'description' => $service->description,
                    'category'    => $service->category,
                    'duration'    => $service->duration,
                    'price'       => $service->price,
                    'currency'    => $service->currency ?? 'UGX',
                    'provider_id' => $provider?->id,
                    'provider'    => $provider ? [
                        'id'           => $provider->id,
                        'display_name' => $provider->display_name,
                        'slug'         => $provider->slug,
                    ] : null,
                ];
            })->toArray();
        }

        $results['total'] = count($results['providers']) + count($results['specialists']) + count($results['services']);

        return response()->json($results);
    }

    /**
     * Search suggestions (autocomplete)
     */
    public function suggestions(Request $request): JsonResponse
    {
        $query = $request->get('q', '');
        $limit = $request->get('limit', 5);

        if (strlen($query) < 2) {
            return response()->json(['suggestions' => []]);
        }

        $suggestions = [];

        // Get top matching providers
        $providers = Provider::query()
            ->where('display_name', 'ILIKE', "{$query}%")
            ->where('status', 'active')
            ->limit(2)
            ->get();

        foreach ($providers as $provider) {
            $suggestions[] = [
                'text' => $provider->display_name,
                'type' => 'provider',
                'id' => $provider->id,
                'icon' => 'store',
            ];
        }

        // Get top matching specialists
        $specialists = Specialist::query()
            ->where('name', 'ILIKE', "{$query}%")
            ->where('active', true)
            ->limit(2)
            ->get();

        foreach ($specialists as $specialist) {
            $suggestions[] = [
                'text' => $specialist->name,
                'type' => 'specialist',
                'id' => $specialist->id,
                'icon' => 'user',
            ];
        }

        // Get top matching services
        $services = Service::query()
            ->where('name', 'ILIKE', "{$query}%")
            ->where('active', true)
            ->limit(2)
            ->get();

        foreach ($services as $service) {
            $suggestions[] = [
                'text' => $service->name,
                'type' => 'service',
                'id' => $service->id,
                'icon' => 'scissors',
            ];
        }

        return response()->json(['suggestions' => $suggestions]);
    }
}
