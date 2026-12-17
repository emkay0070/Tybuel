<?php

namespace App\Http\Middleware;

use App\Models\Location;
use App\Models\Provider;
use App\Models\Service;
use App\Services\CapabilityResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * CE-2 — Organization-level capability enforcement for business endpoints.
 *
 * Mirrors SpecialistCapabilityMiddleware: checks the requesting user's current
 * provider against CapabilityResolver (fresh subscription status, cached
 * entitlement lookup) and returns a consistent 403 denial with the capability
 * code, the plan that unlocks it and upgrade guidance.
 *
 * CE-4 (4C) — context resolution can never bypass enforcement:
 *  - Resource-scoped routes (locations/services) evaluate the capability
 *    against the provider that OWNS the targeted resource, so a user attached
 *    to several workspaces can never stand in another workspace's
 *    entitlements. When the user is not attached to the owning provider (or
 *    the resource does not exist), the request is handed to the controller,
 *    whose tenant-isolation / 404 paths own that error and always deny.
 *  - Routes without a resource target fall back to the user's current
 *    provider; a missing provider context fails CLOSED with the standard
 *    denial shape instead of passing through unchecked.
 *
 * Routes that stay ungated on purpose (grandfathered reads / Starter-class
 * operations): booking-config GETs, provider booking-config writes, standard
 * website theme/section edits.
 */
class OrganizationCapabilityMiddleware
{
    protected CapabilityResolver $capabilityResolver;

    /**
     * Minimum plan that grants each capability code.
     */
    protected const REQUIRED_PLANS = [
        'ANALYTICS_ADVANCED'    => 'Professional',
        'BOOKING_SERVICE_RULES' => 'Professional',
        'BOOKING_LOCATION_RULES'=> 'Professional',
        'INTELLIGENCE_AI'       => 'Premium',
        'BRANDING_CUSTOM'       => 'Premium',
    ];

    public function __construct(CapabilityResolver $capabilityResolver)
    {
        $this->capabilityResolver = $capabilityResolver;
    }

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\RedirectResponse)  $next
     * @param  string  $capabilityCode The capability code to check (e.g. 'ANALYTICS_ADVANCED')
     * @return \Illuminate\Http\Response|\Illuminate\RedirectResponse
     */
    public function handle(Request $request, Closure $next, string $capabilityCode)
    {
        [$provider, $controllerOwns] = $this->resolveProviderForRequest($request);

        // Missing or invalid provider context on a non-resource route: fail
        // closed. The controller never gets the chance to run unchecked.
        if ($controllerOwns) {
            return $next($request);
        }

        if (!$provider) {
            return $this->deny(
                $capabilityCode,
                'A valid business workspace context is required for this feature.'
            );
        }

        if (!$this->capabilityResolver->allows($provider->id, $capabilityCode)) {
            $requiredPlan = self::REQUIRED_PLANS[$capabilityCode] ?? 'Professional';

            return $this->deny(
                $capabilityCode,
                "This feature requires a {$requiredPlan} subscription."
            );
        }

        return $next($request);
    }

    /**
     * Resolve the provider whose entitlements apply to this request.
     *
     * @return array{0: ?Provider, 1: bool} [target provider, controller owns the error path]
     */
    private function resolveProviderForRequest(Request $request): array
    {
        $user = $request->user();

        if (!$user) {
            return [null, false];
        }

        $uri = $request->route()?->uri() ?? '';

        // Resource-scoped gated routes: v1/locations/{id}/… and v1/services/{id}/…
        if (preg_match('#(?:^|/)(locations|services)/\{([^}]+)\}#', $uri, $matches)) {
            $modelClass = $matches[1] === 'locations' ? Location::class : Service::class;
            $resourceId = $request->route($matches[2]);
            $resource = $resourceId ? $modelClass::find($resourceId) : null;

            // Nonexistent resource, or a user who is not attached to the
            // owning provider: the controller's 404 / tenant-isolation
            // denials own this path and can never succeed unchecked.
            if (!$resource || !$resource->provider_id) {
                return [null, true];
            }

            $attached = $user->providers()
                ->whereKey($resource->provider_id)
                ->exists();

            if (!$attached) {
                return [null, true];
            }

            $provider = Provider::find($resource->provider_id);

            return [$provider, false];
        }

        // Non-resource routes (analytics, intelligence): the user's current
        // provider context — the same resolution the controllers use.
        return [$user->currentProvider(), false];
    }

    private function deny(string $capabilityCode, string $message): JsonResponse
    {
        $requiredPlan = self::REQUIRED_PLANS[$capabilityCode] ?? 'Professional';

        return response()->json([
            'message'       => $message,
            'capability'    => $capabilityCode,
            'required_plan' => $requiredPlan,
            'upgrade_info'  => 'Upgrade your plan from the Organization Console to unlock this feature.',
        ], 403);
    }
}
