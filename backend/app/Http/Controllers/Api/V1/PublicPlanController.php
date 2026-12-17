<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Provider\ProviderTypeRegistry;
use App\Http\Controllers\Controller;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Public plan catalogue consumed by the lightweight pricing page.
 *
 * Returns exactly what a visitor may see on the marketing site: the active,
 * non-retired packages with their authoritative prices, limits and feature
 * lists — served from the same PlanService the authenticated membership
 * surfaces use, so the pricing page can never drift from what checkout
 * charges. Retired Free packages, inactive rows and internal billing state
 * are never exposed.
 */
class PublicPlanController extends Controller
{
    public function __construct(private readonly PlanService $planService) {}

    /**
     * GET /api/v1/public/plans?provider_type=salon
     */
    public function index(Request $request, ProviderTypeRegistry $registry): JsonResponse
    {
        $providerType = $request->query('provider_type', 'salon');

        if (!$registry->isSupported($providerType)) {
            throw ValidationException::withMessages([
                'provider_type' => [
                    sprintf('Provider type "%s" is not supported.', $providerType),
                ],
            ]);
        }

        return response()->json([
            'plans' => $this->planService->getActivePlansByProvider($providerType),
        ]);
    }
}
