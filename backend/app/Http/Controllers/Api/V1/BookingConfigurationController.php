<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\BookingConfigurationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class BookingConfigurationController extends Controller
{
    private BookingConfigurationService $configService;

    public function __construct(BookingConfigurationService $configService)
    {
        $this->configService = $configService;
    }

    /**
     * CE-4 — tenant ownership: the caller's provider_users membership for the
     * provider that owns the targeted resource, or null when there is none.
     */
    private function membershipOrNull(Request $request, string $providerId): ?\App\Models\ProviderUser
    {
        $user = $request->user();

        if (!$user) {
            return null;
        }

        return \App\Models\ProviderUser::query()
            ->where('user_id', $user->id)
            ->where('provider_id', $providerId)
            ->first();
    }

    /**
     * CE-4 — ownership guard for booking-config reads: the caller must be
     * attached to the provider that owns the resource. Returns a 403
     * response when they are not.
     */
    private function denyUnlessMember(Request $request, string $providerId): ?JsonResponse
    {
        if ($this->membershipOrNull($request, $providerId)) {
            return null;
        }

        return response()->json([
            'message' => 'You do not have access to this provider',
        ], 403);
    }

    /**
     * CE-4 — ownership + existing role permissions for booking-config
     * writes/resets: booking configuration is provider settings, so on top
     * of tenant ownership the caller must hold the existing `manage_settings`
     * role permission (owner/manager). Returns a 403 response otherwise.
     */
    private function denyUnlessCanManageSettings(Request $request, string $providerId): ?JsonResponse
    {
        $membership = $this->membershipOrNull($request, $providerId);

        if (!$membership) {
            return response()->json([
                'message' => 'You do not have access to this provider',
            ], 403);
        }

        $canManage = app(\App\Services\ProviderUserAuthorityService::class)
            ->canPerformAction($membership, 'manage_settings');

        if (!$canManage) {
            return response()->json([
                'message' => 'You do not have permission to perform this action',
            ], 403);
        }

        return null;
    }

    /**
     * Get effective booking configuration for a service at a salon
     */
    public function getConfiguration(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service_id' => 'required|uuid|exists:services,id',
            'location_id' => 'required|uuid|exists:locations,id',
        ]);

        // CE-4: both resources must belong to providers the caller is
        // attached to — no cross-tenant effective-config reads.
        $providerIds = array_unique(array_filter([
            \App\Models\Service::whereKey($validated['service_id'])->value('provider_id'),
            \App\Models\Location::whereKey($validated['location_id'])->value('provider_id'),
        ]));

        foreach ($providerIds as $providerId) {
            if ($denied = $this->denyUnlessMember($request, $providerId)) {
                return $denied;
            }
        }

        try {
            $config = $this->configService->getConfiguration(
                $validated['service_id'],
                $validated['location_id']
            );

            return response()->json([
                'configuration' => $config,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to get configuration',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get provider booking configuration
     */
    public function getProviderConfig(Request $request, string $providerId): JsonResponse
    {
        // CE-4: tenant ownership — only attached members may read.
        if ($denied = $this->denyUnlessMember($request, $providerId)) {
            return $denied;
        }

        $config = \App\Models\ProviderBookingConfig::where('provider_id', $providerId)->first();

        if (!$config) {
            return response()->json([
                'configuration' => null,
                'message' => 'No custom configuration set, using defaults',
            ]);
        }

        return response()->json([
            'configuration' => [
                'availability_policy' => $config->availability_policy,
                'assignment_policy' => $config->assignment_policy,
                'payment_policy' => $config->payment_policy,
                'cancellation_policy' => $config->cancellation_policy,
                'approval_policy' => $config->approval_policy,
                'booking_policy' => $config->booking_policy,
            ],
        ]);
    }

    /**
     * Update provider booking configuration
     */
    public function updateProviderConfig(Request $request, string $providerId): JsonResponse
    {
        // CE-4: tenant ownership + existing role permissions (manage_settings).
        if ($denied = $this->denyUnlessCanManageSettings($request, $providerId)) {
            return $denied;
        }

        $validated = $request->validate([
            'availability_policy' => 'nullable|array',
            'assignment_policy' => 'nullable|array',
            'payment_policy' => 'nullable|array',
            'payment_policy.strategy' => 'sometimes|in:no_payment,deposit,full_payment,pay_at_salon',
            'payment_policy.deposit.type' => 'sometimes|in:percentage,fixed',
            'payment_policy.deposit.amount' => 'sometimes|numeric|min:0',
            'payment_policy.deposit.required_for' => 'sometimes|in:all,above',
            'payment_policy.deposit.min_service_amount' => 'sometimes|numeric|min:0',
            'cancellation_policy' => 'nullable|array',
            'approval_policy' => 'nullable|array',
            'booking_policy' => 'nullable|array',
        ]);

        $policy = $validated['payment_policy'] ?? null;
        if (is_array($policy) && ($policy['strategy'] ?? null) === 'deposit') {
            $deposit = $policy['deposit'] ?? [];
            $type = $deposit['type'] ?? 'percentage';
            $amount = (float) ($deposit['amount'] ?? 0);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'payment_policy.deposit.amount' => 'Deposit amount must be greater than 0.',
                ]);
            }

            if ($type === 'percentage' && $amount > 100) {
                throw ValidationException::withMessages([
                    'payment_policy.deposit.amount' => 'Deposit percentage cannot exceed 100.',
                ]);
            }

            if (($deposit['required_for'] ?? 'all') === 'above' && (float) ($deposit['min_service_amount'] ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'payment_policy.deposit.min_service_amount' => 'Minimum service amount is required when deposits apply to services above a threshold.',
                ]);
            }
        }

        try {
            $config = $this->configService->updateProviderConfig($providerId, $validated);

            return response()->json([
                'message' => 'Provider configuration updated',
                'configuration' => [
                    'availability_policy' => $config->availability_policy,
                    'assignment_policy' => $config->assignment_policy,
                    'payment_policy' => $config->payment_policy,
                    'cancellation_policy' => $config->cancellation_policy,
                    'approval_policy' => $config->approval_policy,
                    'booking_policy' => $config->booking_policy,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to update provider configuration',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reset provider configuration to defaults
     */
    public function resetProviderConfig(Request $request, string $providerId): JsonResponse
    {
        // CE-4: tenant ownership + existing role permissions (manage_settings).
        if ($denied = $this->denyUnlessCanManageSettings($request, $providerId)) {
            return $denied;
        }

        try {
            \App\Models\ProviderBookingConfig::where('provider_id', $providerId)->delete();

            return response()->json([
                'message' => 'Provider configuration reset to defaults',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to reset provider configuration',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get location booking configuration (Redirected to provider)
     */
    public function getLocationConfig(Request $request, string $locationId): JsonResponse
    {
        // Legacy: locationId is a Location ID — derive Provider context
        $location = \App\Models\Location::find($locationId);
        if (!$location) {
            return response()->json(['message' => 'Location not found'], 404);
        }

        // Redirect to provider config read
        return $this->getProviderConfig($request, $location->provider_id);
    }

    /**
     * Update location booking configuration overrides (Redirected to provider)
     */
    public function updateLocationConfig(Request $request, string $locationId): JsonResponse
    {
        // Legacy: locationId is a Location ID — derive Provider context
        $location = \App\Models\Location::find($locationId);
        if (!$location) {
            return response()->json(['message' => 'Location not found'], 404);
        }

        // CE-4: tenant ownership + existing role permissions (manage_settings)
        // on the provider that owns the targeted location.
        if ($denied = $this->denyUnlessCanManageSettings($request, $location->provider_id)) {
            return $denied;
        }

        // Map override keys back to standard keys for provider update
        $validated = $request->validate([
            'availability_policy_override' => 'nullable|array',
            'assignment_policy_override' => 'nullable|array',
            'payment_policy_override' => 'nullable|array',
            'cancellation_policy_override' => 'nullable|array',
            'approval_policy_override' => 'nullable|array',
            'booking_policy_override' => 'nullable|array',
        ]);

        $mappedData = [];
        foreach ($validated as $key => $value) {
            $newKey = str_replace('_override', '', $key);
            $mappedData[$newKey] = $value;
        }

        try {
            $config = $this->configService->updateProviderConfig($location->provider_id, $mappedData);

            return response()->json([
                'message' => 'Configuration updated (redirected to Provider)',
                'configuration' => [
                    'availability_policy_override' => $config->availability_policy,
                    'assignment_policy_override' => $config->assignment_policy,
                    'payment_policy_override' => $config->payment_policy,
                    'cancellation_policy_override' => $config->cancellation_policy,
                    'approval_policy_override' => $config->approval_policy,
                    'booking_policy_override' => $config->booking_policy,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to update configuration',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reset location configuration to provider defaults
     */
    public function resetLocationConfig(Request $request, string $locationId): JsonResponse
    {
        // CE-4: ownership/role checks apply even though the write itself is
        // deprecated — an unauthorized caller never reaches the handler.
        $location = \App\Models\Location::find($locationId);
        if (!$location) {
            return response()->json(['message' => 'Location not found'], 404);
        }

        if ($denied = $this->denyUnlessCanManageSettings($request, $location->provider_id)) {
            return $denied;
        }

        // Deprecated - no-op for now to not break UI
        return response()->json([
            'message' => 'Location configuration reset is deprecated',
        ]);
    }

    /**
     * Get service booking configuration
     */
    public function getServiceConfig(Request $request, string $serviceId): JsonResponse
    {
        // CE-4: tenant ownership — only attached members of the owning
        // provider may read (a nonexistent service keeps its legacy
        // empty-config response below).
        $serviceProviderId = \App\Models\Service::whereKey($serviceId)->value('provider_id');
        if ($serviceProviderId && ($denied = $this->denyUnlessMember($request, $serviceProviderId))) {
            return $denied;
        }

        $config = \App\Models\ServiceBookingConfig::where('service_id', $serviceId)->first();

        if (!$config) {
            return response()->json([
                'configuration' => null,
                'message' => 'No custom overrides set, using salon/provider defaults',
            ]);
        }

        return response()->json([
            'configuration' => [
                'availability_policy_override' => $config->availability_policy_override,
                'assignment_policy_override' => $config->assignment_policy_override,
                'payment_policy_override' => $config->payment_policy_override,
                'cancellation_policy_override' => $config->cancellation_policy_override,
                'approval_policy_override' => $config->approval_policy_override,
                'booking_policy_override' => $config->booking_policy_override,
                'service_requirements' => $config->service_requirements,
            ],
        ]);
    }

    /**
     * Update service booking configuration
     */
    public function updateServiceConfig(Request $request, string $serviceId): JsonResponse
    {
        // CE-4: tenant ownership + existing role permissions (manage_settings)
        // on the provider that owns the targeted service.
        $serviceProviderId = \App\Models\Service::whereKey($serviceId)->value('provider_id');
        if (!$serviceProviderId) {
            return response()->json(['message' => 'Service not found'], 404);
        }

        if ($denied = $this->denyUnlessCanManageSettings($request, $serviceProviderId)) {
            return $denied;
        }

        $validated = $request->validate([
            'availability_policy_override' => 'nullable|array',
            'assignment_policy_override' => 'nullable|array',
            'payment_policy_override' => 'nullable|array',
            'cancellation_policy_override' => 'nullable|array',
            'approval_policy_override' => 'nullable|array',
            'booking_policy_override' => 'nullable|array',
            'service_requirements' => 'nullable|array',
        ]);

        try {
            $requirements = $validated['service_requirements'] ?? [];
            unset($validated['service_requirements']);

            $config = $this->configService->updateServiceConfig($serviceId, $validated, $requirements);

            return response()->json([
                'message' => 'Service configuration updated',
                'configuration' => [
                    'availability_policy_override' => $config->availability_policy_override,
                    'assignment_policy_override' => $config->assignment_policy_override,
                    'payment_policy_override' => $config->payment_policy_override,
                    'cancellation_policy_override' => $config->cancellation_policy_override,
                    'approval_policy_override' => $config->approval_policy_override,
                    'booking_policy_override' => $config->booking_policy_override,
                    'service_requirements' => $config->service_requirements,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to update service configuration',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reset service configuration to salon/provider defaults
     */
    public function resetServiceConfig(Request $request, string $serviceId): JsonResponse
    {
        // CE-4: tenant ownership + existing role permissions (manage_settings)
        // on the provider that owns the targeted service.
        $serviceProviderId = \App\Models\Service::whereKey($serviceId)->value('provider_id');
        if (!$serviceProviderId) {
            return response()->json(['message' => 'Service not found'], 404);
        }

        if ($denied = $this->denyUnlessCanManageSettings($request, $serviceProviderId)) {
            return $denied;
        }

        try {
            $this->configService->resetServiceConfig($serviceId);

            return response()->json([
                'message' => 'Service configuration reset to defaults',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to reset service configuration',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
