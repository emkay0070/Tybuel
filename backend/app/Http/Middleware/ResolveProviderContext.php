<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ResolveProviderContext
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        // Skip context resolution for specific endpoints
        if ($request->is('api/v1/check-slug') || $request->is('api/v1/providers/check-slug') || $request->is('api/v1/locations/*/staff')) {
            return $next($request);
        }

        // Check if user is authenticated
        if (Auth::check()) {
            $user = Auth::user();

            // Provider context applies only to `User` principals. Specialist and
            // customer portal accounts (SpecialistAccount / PortalAccount) are not
            // Users and resolve their own context via their guards/relationships.
            if (!$user instanceof User) {
                return $next($request);
            }

            // The plan catalog is a discovery endpoint: it resolves from the
            // `provider_type` the caller asks for (falling back to the caller's
            // own Provider in the controller). It must therefore stay reachable
            // before a Provider exists — e.g. at the end of onboarding, or for
            // an account that has not been provisioned a Provider yet.
            if ($request->is('api/v1/membership/plans')) {
                return $next($request);
            }

            // Handle onboarding status - redirect to onboarding if not completed
            if ($user->isOnboarding()) {
                // Allow onboarding endpoints to pass through
                if ($request->is('api/v1/onboarding/*')) {
                    return $next($request);
                }

                // ONBOARDING_REQUIRED: the only condition that may bounce the
                // caller back into the wizard. Typed so clients can act on it
                // instead of guessing from a bare 403.
                return response()->json([
                    'message' => 'Onboarding required',
                    'code' => 'ONBOARDING_REQUIRED',
                    'status' => $user->status,
                    'redirect' => '/onboarding',
                ], 403);
            }
            
            // For active users, ensure they have a provider
            if ($user->isActive()) {
                $requestedProviderId = $request->header('X-Provider-Id')
                    ?? $request->query('provider_id')
                    ?? $request->header('X-Salon-Id');

                if ($requestedProviderId) {
                    $currentProvider = $user->providers()
                        ->where('providers.id', $requestedProviderId)
                        ->first();

                    if (!$currentProvider) {
                        // Distinguish "that provider does not exist at all"
                        // (invalid context) from "it exists but is not yours"
                        // (unauthorized access). Neither may redirect the
                        // caller into someone else's workspace.
                        $exists = \App\Models\Provider::query()->whereKey($requestedProviderId)->exists();

                        return response()->json([
                            'message' => $exists
                                ? 'You do not have access to this provider'
                                : 'Provider context is invalid',
                            'code' => $exists ? 'PROVIDER_ACCESS_DENIED' : 'PROVIDER_CONTEXT_INVALID',
                        ], 403);
                    }
                } else {
                    $currentProvider = $user->currentProvider();
                }

                if (!$currentProvider) {
                    // PROVIDER_CONTEXT_MISSING: the account is active but has
                    // no workspace yet — recovery is to finish provisioning,
                    // which is exactly what the onboarding flow does.
                    return response()->json([
                        'message' => 'User is not associated with a provider',
                        'code' => 'PROVIDER_CONTEXT_MISSING',
                        'redirect' => '/onboarding',
                    ], 403);
                }
                
                // Inject provider context into request for controllers to use
                $request->attributes->set('provider', $currentProvider);
                $request->attributes->set('provider_id', $currentProvider->id);

                // Location context is now resolved by ResolveLocationContext middleware
                // Do not auto-inject location_id based on provider.location_id
                // Location must be explicitly requested via X-Location-Id header or location_id param
            }
            
            // For portal users, they access through customer relationship
            // Provider/Location context is resolved through the customer relationship
        }

        return $next($request);
    }
}
