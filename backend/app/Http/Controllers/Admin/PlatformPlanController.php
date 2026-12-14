<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuthorizationService;
use App\Services\PlatformPlanManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformPlanController — authorized administration of the global commercial
 * package catalogue (Organizations + Independent Specialists).
 *
 * Security boundaries honoured here:
 *  - `plans_view` and `plans_manage` are enforced independently, in middleware
 *    and again here, so read access never implies write access.
 *  - No hard-delete endpoint is exposed. Plans referenced by subscriptions,
 *    invoices or billing history can never be removed from this surface.
 *  - Price and entitlement changes are only accepted together with an
 *    operator-supplied reason, and the service additionally requires an
 *    explicit acknowledgement when live subscribers are affected.
 *  - No pricing is altered by this controller itself: values are only written
 *    when an authenticated operator submits them.
 */
class PlatformPlanController extends Controller
{
    public function __construct(
        private PlatformPlanManagementService $plans,
        private PlatformAuthorizationService $auth
    ) {}

    /**
     * Reference data required to build or edit a package safely:
     * provider types, canonical capability resources, reset periods and the
     * currencies already configured on the platform.
     */
    public function catalogues(Request $request): JsonResponse
    {
        if (!$this->auth->canViewPlans($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view the catalogue.'], 403);
        }

        return response()->json(['data' => $this->plans->getCatalogues()]);
    }

    public function index(Request $request): JsonResponse
    {
        if (!$this->auth->canViewPlans($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view plans.'], 403);
        }

        $filters = $request->only([
            'search', 'billing_domain', 'provider_type', 'is_active', 'per_page', 'page',
        ]);

        return response()->json($this->plans->listPlans($filters));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canViewPlans($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view plans.'], 403);
        }

        $plan = $this->plans->getPlan($id);
        if (!$plan) {
            return response()->json(['message' => 'Plan not found.'], 404);
        }

        return response()->json(['data' => $plan]);
    }

    public function store(Request $request): JsonResponse
    {
        if (!$this->auth->canManagePlans($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to create plans.'], 403);
        }

        $request->validate([
            'name'          => 'required|string|max:120',
            'provider_type' => 'required|string|max:64',
            'monthly_price' => 'required|numeric|min:0',
            'reason'        => 'required|string|max:1000',
        ]);

        $plan = $this->plans->createPlan($request->all(), $request->user());

        return response()->json([
            'message' => 'Package created.',
            'data'    => $plan,
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canManagePlans($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to edit plans.'], 403);
        }

        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        $result = $this->plans->updatePlan($id, $request->all(), $request->user());

        if (!($result['found'] ?? false)) {
            return response()->json(['message' => 'Plan not found.'], 404);
        }

        return response()->json([
            'message' => 'Package updated.',
            'data'    => $result,
        ]);
    }

    public function updateAvailability(Request $request, string $id): JsonResponse
    {
        if (!$this->auth->canManagePlans($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to change plan availability.'], 403);
        }

        $validated = $request->validate([
            'is_active' => 'required|boolean',
            'reason'    => 'required|string|max:1000',
        ]);

        $result = $this->plans->updateAvailability(
            $id,
            (bool) $validated['is_active'],
            $validated['reason'],
            $request->user()
        );

        if (!($result['found'] ?? false)) {
            return response()->json(['message' => 'Plan not found.'], 404);
        }

        return response()->json([
            'message' => 'Package availability updated.',
            'data'    => $result,
        ]);
    }
}
