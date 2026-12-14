<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PlatformAuthorizationService;
use App\Support\IdentityLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dedicated TYBUEL Platform Administration authentication gate.
 *
 * Reuses the existing User identity and Sanctum token infrastructure, but is
 * intentionally stricter than the ordinary business login (AuthController):
 * a correct password alone never grants platform access. The identity must
 * additionally have a verified email AND resolve to an authorized platform
 * governance role via PlatformAuthorizationService. Customer (PortalAccount)
 * and Specialist (SpecialistAccount) identities are never resolved here, and
 * no token is ever issued to an unauthorized identity.
 */
class PlatformAuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    public function __construct(private PlatformAuthorizationService $platformAuth) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = IdentityLock::normalize($validated['email']);
        $throttleKey = $this->throttleKey($email, $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => ["Too many platform sign-in attempts. Please try again in {$seconds} seconds."],
            ]);
        }

        // Only User identities can hold platform governance roles. Customer and
        // specialist identities are deliberately not consulted at this gate.
        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);
            Log::info('Platform login failed: invalid credentials', ['email' => $email]);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        // A correct password alone grants nothing. A verified email is required.
        if (! $user->hasVerifiedEmail()) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'email' => ['Platform access requires a verified email address.'],
            ]);
        }

        // An authorized platform governance role is required. Ordinary business
        // users resolve null here and are rejected — no token is issued.
        $role = $this->platformAuth->resolvePlatformRole($user);

        if ($role === null) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);
            Log::info('Platform login rejected: identity is not a platform administrator', ['user_id' => $user->id]);

            return response()->json([
                'message' => 'This account is not authorized for TYBUEL Platform Administration.',
            ], 403);
        }

        RateLimiter::clear($throttleKey);

        $token = $user->createToken('platform-auth-token')->plainTextToken;

        return response()->json([
            'account_type' => 'user',
            'user' => $user->only(['id', 'name', 'email', 'status']),
            'token' => $token,
            'status' => $user->status,
            'next_route' => '/platform',
            'platform_capabilities' => $this->capabilities($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function capabilities(User $user): array
    {
        return [
            'role' => $this->platformAuth->resolvePlatformRole($user),
            'can_view_invoices' => $this->platformAuth->canViewPlatformInvoices($user),
            'can_verify_reject' => $this->platformAuth->canVerifyOrRejectInvoices($user),
            'can_manage_payment_methods' => $this->platformAuth->canManagePaymentMethods($user),
            'can_view_method_details' => $this->platformAuth->canViewPaymentMethodDetails($user),
            'can_view_seeders' => $this->platformAuth->canViewSeeders($user),
            'can_execute_seeders' => $this->platformAuth->canExecuteSeeders($user),
            'can_manage_schedule_migration' => $this->platformAuth->canManageScheduleMigration($user),
            'can_view_ecosystem' => $this->platformAuth->canViewEcosystem($user),
            'can_manage_ecosystem' => $this->platformAuth->canManageEcosystem($user),
            'can_view_plans' => $this->platformAuth->canViewPlans($user),
            'can_manage_plans' => $this->platformAuth->canManagePlans($user),
            'can_view_subscriptions' => $this->platformAuth->canViewSubscriptions($user),
            'can_view_overview' => $this->platformAuth->canViewPlatformOverview($user),
            'can_view_reconciliation' => $this->platformAuth->canViewReconciliation($user),
            'can_view_audit_logs' => $this->platformAuth->canViewAuditLogs($user),
            'can_view_administrators' => $this->platformAuth->canViewAdministrators($user),
            'can_manage_administrators' => $this->platformAuth->canManageAdministrators($user),
            'can_view_system_operations' => $this->platformAuth->canViewSystemOperations($user),
            'can_execute_system_operations' => $this->platformAuth->canExecuteSystemOperations($user),
            'can_view_settings' => $this->platformAuth->canViewPlatformSettings($user),
            'can_manage_settings' => $this->platformAuth->canManagePlatformSettings($user),
        ];
    }

    private function throttleKey(string $email, ?string $ip): string
    {
        return 'platform-login:'.Str::lower($email).'|'.($ip ?? 'unknown');
    }
}
