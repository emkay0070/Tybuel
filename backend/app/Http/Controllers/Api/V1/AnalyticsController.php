<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AnalyticsProjectionService;
use App\Services\Intelligence\IntelligenceEngine as NewIntelligenceEngine;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class AnalyticsController extends Controller
{
    protected AnalyticsProjectionService $analyticsProjectionService;
    protected NewIntelligenceEngine $newIntelligenceEngine;

    public function __construct(
        AnalyticsProjectionService $analyticsProjectionService,
        NewIntelligenceEngine $newIntelligenceEngine
    ) {
        $this->analyticsProjectionService = $analyticsProjectionService;
        $this->newIntelligenceEngine = $newIntelligenceEngine;
    }

    private function scope(Request $request): array
    {
        $provider = $request->attributes->get('provider');
        $location = $request->attributes->get('location');
        abort_unless($provider && $provider->id === $request->attributes->get('provider_id')
            && $provider->organization_id === $request->attributes->get('organization_id')
            && $request->query('provider_id', $provider->id) === $provider->id
            && $request->query('location_id', $location?->id) === $location?->id
            && ($location ? $location->provider_id === $provider->id && $location->id === $request->attributes->get('location_id')
                : $request->attributes->get('location_scope') === 'all'), 403);
        return [$provider,$location];
    }

    public function intelligence(Request $request): JsonResponse
    {
        [$provider,$location] = $this->scope($request);
        $dto = $this->newIntelligenceEngine->generateFresh($provider, $location);

        return response()->json($dto);
    }

    public function index(Request $request): JsonResponse
    {
        [$provider,$location] = $this->scope($request);
        $analytics = $this->analyticsProjectionService->compose($provider, $location);

        return response()->json($analytics);
    }
}

