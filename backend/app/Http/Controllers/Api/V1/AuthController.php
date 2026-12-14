<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Services\ProviderTypeContext;
use App\Services\ProviderUserAuthorityService;
use App\Support\IdentityLock;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    protected ProviderUserAuthorityService $authorityService;

    public function __construct(ProviderUserAuthorityService $authorityService)
    {
        $this->authorityService = $authorityService;
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8',
            // 'business' is the provider-type-neutral business-owner journey.
            // 'salon' is retained as a backward-compatible alias; the concrete
            // provider type is chosen during onboarding and is never implied here.
            'journey' => 'nullable|in:customer,specialist,business,salon',
        ]);

        $journey = $validated['journey'] ?? 'business';

        // Legacy endpoint kept as a thin router. Specialist identities are no
        // longer created here directly: they go through the approved
        // registration procedure (which owns the identity lock and cross-table
        // uniqueness). Customer / business accounts serialize on the shared
        // normalized-email identity lock before their existence check.
        if ($journey === 'specialist') {
            return $this->registerSpecialistJourney($validated);
        }

        return DB::transaction(function () use ($validated, $journey) {
            $email = IdentityLock::normalize($validated['email']);

            // Shared transaction-scoped identity lock, taken in a dedicated
            // statement BEFORE the cross-table existence check.
            IdentityLock::acquire($email);

            if (IdentityLock::exists($email)) {
                throw ValidationException::withMessages([
                    'email' => ['This email is already registered on Tybuel.'],
                ]);
            }

            if ($journey === 'customer') {
                $customer = \App\Models\Customer::create([
                    'name' => $validated['name'],
                    'email' => $email,
                    'phone' => null,
                ]);

                $account = \App\Models\PortalAccount::create([
                    'id' => \Illuminate\Support\Str::uuid(),
                    'customer_id' => $customer->id,
                    'email' => $email,
                    'password' => Hash::make($validated['password']),
                ]);

                $token = $account->createToken('portal-account')->plainTextToken;

                return response()->json([
                    'user' => $account,
                    'token' => $token,
                    'status' => 'registered',
                    'journey' => $journey,
                    'next_route' => '/portal',
                ], 201);
            }

            $user = \App\Models\User::create([
                'name' => $validated['name'],
                'email' => $email,
                'password' => Hash::make($validated['password']),
                'status' => 'registered',
            ]);

            $token = $user->createToken('auth-token')->plainTextToken;

            return response()->json([
                'user' => $user,
                'token' => $token,
                'status' => $user->status,
                'journey' => $journey,
                'next_route' => $this->resolveNextRoute($user, $journey),
            ], 201);
        });
    }

    /**
     * Specialist journey registration delegates entirely to the approved
     * SECURITY DEFINER registration procedure (new identity only, created
     * atomically with its account).
     */
    private function registerSpecialistJourney(array $validated): JsonResponse
    {
        $result = app(\App\Services\SpecialistRegistrationService::class)->register(
            $validated['name'],
            $validated['email'],
            $validated['password']
        );

        $account = \App\Models\SpecialistAccount::find($result['account_id']);
        $token = $account->createToken('specialist-portal')->plainTextToken;

        return response()->json([
            'user' => $account,
            'token' => $token,
            'status' => 'registered',
            'journey' => 'specialist',
            'next_route' => '/specialist-portal/onboarding',
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Normalized (case-insensitive) identity lookup — matches the
        // cross-table uniqueness convention.
        $loginEmail = IdentityLock::normalize($validated['email']);

        // Try SpecialistAccount authentication first
        $specialistAccount = \App\Models\SpecialistAccount::whereRaw('lower(email) = ?', [$loginEmail])->first();
        if ($specialistAccount && Hash::check($validated['password'], $specialistAccount->password)) {
            if (!$specialistAccount->is_active) {
                throw ValidationException::withMessages([
                    'email' => ['Account is inactive.'],
                ]);
            }

            $specialistAccount->updateLastLogin();
            $token = $specialistAccount->createToken('specialist-portal')->plainTextToken;

            // Determine next route based on onboarding status
            $nextRoute = '/specialist-portal';
            if (!$specialistAccount->onboarding_completed_at) {
                $nextRoute = '/specialist-portal/onboarding';
            }

            return response()->json([
                'account_type' => 'specialist',
                'account' => $specialistAccount,
                'specialist' => $specialistAccount->specialist,
                'token' => $token,
                'next_route' => $nextRoute,
            ]);
        }

        // Try PortalAccount authentication (customer portal) - check before User
        $portalAccount = \App\Models\PortalAccount::whereRaw('lower(email) = ?', [$loginEmail])->first();
        if ($portalAccount && Hash::check($validated['password'], $portalAccount->password)) {
            $token = $portalAccount->createToken('portal-account')->plainTextToken;
            return response()->json([
                'account_type' => 'portal',
                'account' => $portalAccount,
                'customer' => $portalAccount->customer,
                'token' => $token,
                'next_route' => '/portal/home',
            ]);
        }

        // Try User authentication (salon owners/admins)
        $user = \App\Models\User::whereRaw('lower(email) = ?', [$loginEmail])->first();
        if ($user && Hash::check($validated['password'], $user->password)) {
            $token = $user->createToken('auth-token')->plainTextToken;

            // next_route and the eager-loaded providers are tenant-scoped reads:
            // under RLS they are only visible inside the user's organization
            // context, which must be discovered before it can be set.
            $organizationId = TenantBootstrap::resolveOrganizationId(
                $user,
                $request->header('X-Organization-Id')
            );

            return $this->withTenantContext($organizationId, fn () => response()->json([
                'account_type' => 'user',
                'user' => $user->load(['providers.businessCategory']),
                'token' => $token,
                'status' => $user->status,
                'current_step' => $user->onboardingSession?->current_step,
                'next_route' => $this->resolveNextRoute($user),
            ]), $user);
        }

        // No account found
        \Illuminate\Support\Facades\Log::info("Login failed: No account found for email " . $validated['email']);
        throw ValidationException::withMessages([
            'email' => ['The provided credentials are incorrect.'],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logged out successfully']);
    }

    public function user(Request $request): JsonResponse
    {
        $user = $request->user();

        // Providers, memberships and the resolved contexts below are all
        // tenant-scoped reads. Discover the organization first, then run the
        // whole payload inside its RLS context.
        $organizationId = TenantBootstrap::resolveOrganizationId(
            $user,
            $request->header('X-Organization-Id')
        );

        return $this->withTenantContext($organizationId, function () use ($request, $user): JsonResponse {
            // Load providers relationship with logo media, cover image media, locations, businessCategory, and organization
            $user->load([
                'providers.logoMedia',
                'providers.coverImageMedia',
                'providers.primaryLocation',
                'providers.locations',
                'providers.businessCategory',
                'providers.organization',
                'organizations',
            ]);
            // Get profile photo manually since profilePhoto() returns a query builder, not a relationship
            $user->profile_photo = $user->profilePhoto()->first();

            // Load provider user authority information
            $providerAuthorities = [];
            foreach ($user->providers as $provider) {
                $providerUser = \App\Models\ProviderUser::where('user_id', $user->id)
                    ->where('provider_id', $provider->id)
                    ->first();

                if ($providerUser) {
                    $providerAuthorities[] = $this->authorityService->resolveAuthority($providerUser);
                }
            }

            // Phase 2B: expose the resolved provider type context to the
            // application layer. Reuses ProviderTypeContext, which resolves the
            // provider exclusively from server-side selection (middleware request
            // attribute, then authenticated user's currentProvider()) — provider
            // type is never derived from client-supplied input. Additive key;
            // existing response fields are unchanged.
            $providerTypeContext = app(ProviderTypeContext::class)
                ->resolveFromRequest($request)
                ->toArray();

            $organizationContext = app(\App\Services\OrganizationContext::class)
                ->resolveFromRequest($request)
                ->toArray();

            $platformAuth = app(\App\Services\PlatformAuthorizationService::class);
            $platformRole = $platformAuth->resolvePlatformRole($user);

            return response()->json([
                'user' => $user,
                'status' => $user->status,
                'current_step' => $user->onboardingSession?->current_step,
                'next_route' => $this->resolveNextRoute($user),
                'provider_authorities' => $providerAuthorities,
                'provider_type_context' => $providerTypeContext,
                'organization_context' => $organizationContext,
                'platform_capabilities' => $platformRole ? [
                    'role'                          => $platformRole,
                    'can_view_invoices'             => $platformAuth->canViewPlatformInvoices($user),
                    'can_verify_reject'             => $platformAuth->canVerifyOrRejectInvoices($user),
                    'can_manage_payment_methods'    => $platformAuth->canManagePaymentMethods($user),
                    'can_view_method_details'       => $platformAuth->canViewPaymentMethodDetails($user),
                    'can_view_seeders'              => $platformAuth->canViewSeeders($user),
                    'can_execute_seeders'           => $platformAuth->canExecuteSeeders($user),
                    'can_manage_schedule_migration' => $platformAuth->canManageScheduleMigration($user),
                    'can_view_ecosystem'            => $platformAuth->canViewEcosystem($user),
                    'can_manage_ecosystem'          => $platformAuth->canManageEcosystem($user),
                    'can_view_plans'                => $platformAuth->canViewPlans($user),
                    'can_manage_plans'              => $platformAuth->canManagePlans($user),
                    'can_view_subscriptions'        => $platformAuth->canViewSubscriptions($user),
                    'can_view_overview'             => $platformAuth->canViewPlatformOverview($user),
                    'can_view_reconciliation'       => $platformAuth->canViewReconciliation($user),
                    'can_view_audit_logs'           => $platformAuth->canViewAuditLogs($user),
                    'can_view_administrators'       => $platformAuth->canViewAdministrators($user),
                    'can_manage_administrators'     => $platformAuth->canManageAdministrators($user),
                    'can_view_system_operations'    => $platformAuth->canViewSystemOperations($user),
                    'can_execute_system_operations' => $platformAuth->canExecuteSystemOperations($user),
                    'can_view_settings'             => $platformAuth->canViewPlatformSettings($user),
                    'can_manage_settings'           => $platformAuth->canManagePlatformSettings($user),
                ] : null,
            ]);
        }, $user);
    }

    /**
     * Run the callback inside the principal's RLS tenant context when one could
     * be resolved. Without a resolvable organization (e.g. onboarding users, or
     * multi-organization users with no X-Organization-Id) the callback runs
     * unchanged, matching the previous behaviour.
     *
     * Models hydrated on the default connection are pinned to it, so the
     * principal is rebound to the RLS runtime connection inside the context —
     * otherwise its tenant-scoped relations would keep querying the
     * context-less default connection and return nothing under RLS.
     */
    protected function withTenantContext(?string $organizationId, callable $callback, ?\App\Models\User $principal = null): mixed
    {
        if ($organizationId === null || app()->environment('testing')) {
            return $callback();
        }

        return RlsContext::run($organizationId, function () use ($callback, $principal) {
            if ($principal !== null) {
                $principal->setConnection(RlsContext::TYBUEL_CONNECTION);
            }

            return $callback();
        });
    }

    protected function resolveNextRoute(\App\Models\User $user, string $journey = 'business'): string
    {
        // Verified platform administrators (resolved via PlatformAuthorizationService)
        // land in the dedicated Platform Administration Workspace (/platform).
        // A provider-less Platform Owner must never be pushed into business
        // onboarding. Unverified or ordinary users resolve null and keep the
        // existing business/onboarding routing below.
        $platformAuth = app(\App\Services\PlatformAuthorizationService::class);
        if ($platformAuth->resolvePlatformRole($user) !== null) {
            return '/platform';
        }

        if ($user->isActive()) {
            // Get the user's first provider and use slug-based routing
            $provider = $user->currentProvider();
            if ($provider && $provider->slug) {
                return "/{$provider->slug}/dashboard";
            }
            // Active user without provider - send to onboarding to create one
            return '/onboarding';
        }

        if ($user->isOnboarding()) {
            $step = $user->onboardingSession?->current_step ?? 'welcome';
            
            // Route based on journey type. 'business' (and its legacy 'salon'
            // alias) is provider-type-neutral: the concrete provider type is
            // selected inside onboarding, never assumed here.
            return match($journey) {
                'customer' => '/portal',
                'specialist' => '/specialist-portal/onboarding',
                'salon', 'business' => '/onboarding',
                default => '/onboarding',
            };
        }

        return '/';
    }
}
