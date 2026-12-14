<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuthorizationService;
use App\Services\PlatformEcosystemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PlatformSubscriptionController — unified, read-only visibility into both
 * billing domains (Organizations and Independent Specialists).
 *
 * Security boundaries honoured here:
 *  - `subscriptions_view` is a read capability; this controller exposes no
 *    mutation at all. Subscription state is changed exclusively by the
 *    billing flows (invoices, payments, renewals, cancellations).
 *  - Domain is validated explicitly so an Organization subscription id can
 *    never be resolved against the specialist domain, or vice versa.
 */
class PlatformSubscriptionController extends Controller
{
    public function __construct(
        private PlatformEcosystemService $ecosystem,
        private PlatformAuthorizationService $auth
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (!$this->auth->canViewSubscriptions($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view subscriptions.'], 403);
        }

        $filters = $request->only([
            'domain', 'status', 'plan_id', 'subscriber_id', 'search',
            'only_live', 'per_page', 'page',
        ]);

        return response()->json($this->ecosystem->listSubscriptions($filters));
    }

    public function show(Request $request, string $domain, string $id): JsonResponse
    {
        if (!$this->auth->canViewSubscriptions($request->user())) {
            return response()->json(['message' => 'Forbidden: Insufficient platform permissions to view subscriptions.'], 403);
        }

        if (!in_array($domain, ['organization', 'specialist'], true)) {
            return response()->json([
                'message' => 'Unsupported subscription domain. Use "organization" or "specialist".',
            ], 422);
        }

        $subscription = $this->ecosystem->getSubscriptionDetail($domain, $id);
        if (!$subscription) {
            return response()->json(['message' => 'Subscription not found.'], 404);
        }

        return response()->json(['data' => $subscription]);
    }
}
