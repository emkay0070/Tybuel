<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');
        if (!$providerId) return response()->json(['message' => 'No provider associated with your account'], 403);

        $methods = PaymentMethod::where('provider_id', $providerId)
            ->where('is_active', true)
            ->orderBy('is_primary', 'desc')
            ->get();

        Log::info('Payment methods fetched', [
            'provider_id' => $providerId,
            'count' => $methods->count(),
            'methods' => $methods->pluck('provider'),
        ]);

        $manage = $this->canManage($request);
        $methods->each(fn ($method) => $method->setAttribute('can_manage', $manage));
        return response()->json($methods);
    }

    /**
     * Get public payment methods for a provider (no auth required)
     * Used in booking flow to show available payment options
     */
    public function getPublicMethods(string $slug): JsonResponse
    {
        $provider = \App\Models\Provider::where('slug', $slug)->first();
        if (!$provider) {
            return response()->json(['message' => 'Provider not found'], 404);
        }

        $methods = PaymentMethod::where('provider_id', $provider->id)
            ->where('is_active', true)
            ->orderBy('is_primary', 'desc')
            ->get(['id', 'provider', 'type', 'display_name']);

        return response()->json($methods);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->canManage($request), 403, 'Only a provider owner may manage payment methods.');
        $providerId = $request->attributes->get('provider_id');
        if (!$providerId) return response()->json(['message' => 'No provider associated with your account'], 403);

        $validated = $request->validate([
            'provider'               => 'required|in:cash,mtn,airtel,flutterwave,pesapal,visa,mastercard',
            'type'                   => 'required|in:cash,mobile_money,gateway,card',
            'display_name'           => 'required|string|max:100',
            'account_name'           => 'nullable|string|max:100',
            'account_identifier'     => 'nullable|string|max:100',
            'merchant_id'            => 'nullable|string|max:100',
            'api_key'                => 'nullable|string',
            'api_secret'             => 'nullable|string',
            'api_subscription_key'   => 'nullable|string',
            'webhook_secret'         => 'nullable|string',
            'environment'            => 'sometimes|in:sandbox,production',
            'currency'               => 'sometimes|string|max:10',
            'is_primary'             => 'sometimes|boolean',
            'is_active'              => 'sometimes|boolean',
            'metadata'               => 'nullable|array',
        ]);

        $validated['provider_id'] = $providerId;

        // For MTN, verify credentials before creating
        if (in_array($validated['provider'], ['mtn', 'mtn_momo'])) {
            if (empty($validated['merchant_id']) || empty($validated['api_key']) || empty($validated['api_subscription_key'])) {
                return response()->json(['message' => 'Merchant ID, API Key, and Subscription Key are required for MTN MoMo'], 422);
            }

            try {
                $momoService = new \App\Services\Payments\MTNMomoService();
                $momoService->setCredentials([
                    'merchant_id' => $validated['merchant_id'],
                    'api_key' => $validated['api_key'],
                    'api_subscription_key' => $validated['api_subscription_key'],
                    'environment' => $validated['environment'] ?? 'sandbox',
                ]);

                // Test by getting access token
                $token = $momoService->getAccessToken();

                if (!$token) {
                    return response()->json(['message' => 'Failed to verify MTN credentials'], 422);
                }
            } catch (\Exception $e) {
                Log::error('MTN credential verification failed during creation', [
                    'error' => $e->getMessage(),
                ]);
                return response()->json(['message' => 'Credential verification failed: ' . $e->getMessage()], 422);
            }
        }

        // Enforce one primary per provider
        if (!empty($validated['is_primary'])) {
            PaymentMethod::where('provider_id', $providerId)->update(['is_primary' => false]);
        }

        // Filter out empty strings for credential fields to avoid encryption errors
        $createData = [];
        foreach ($validated as $key => $value) {
            if (in_array($key, ['api_key', 'api_secret', 'api_subscription_key', 'merchant_id'])) {
                if ($value !== '' && $value !== null) {
                    $createData[$key] = $value;
                }
            } else {
                $createData[$key] = $value;
            }
        }

        $method = PaymentMethod::create($createData);
        return response()->json($method, 201);
    }

    public function show(PaymentMethod $paymentMethod): JsonResponse
    {
        $this->ensureProviderOwns($paymentMethod);

        return response()->json($paymentMethod->load('provider'));
    }

    private function ensureProviderOwns(PaymentMethod $paymentMethod): void
    {
        abort_unless($paymentMethod->provider_id === request()->attributes->get('provider_id'), 404);
    }

    private function canManage(Request $request): bool
    {
        $providerId = $request->attributes->get('provider_id');
        return $providerId && app(\App\Services\ProviderUserAuthorityService::class)
            ->userCanPerformAction($providerId, $request->user()?->id, 'manage_payment_methods');
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->ensureProviderOwns($paymentMethod);
        abort_unless($this->canManage($request), 403);

        $validated = $request->validate([
            'display_name'           => 'sometimes|string|max:100',
            'account_name'           => 'nullable|string|max:100',
            'account_identifier'     => 'nullable|string|max:100',
            'merchant_id'            => 'nullable|string|max:100',
            'api_key'                => 'nullable|string',
            'api_secret'             => 'nullable|string',
            'api_subscription_key'   => 'nullable|string',
            'webhook_secret'         => 'nullable|string',
            'environment'            => 'sometimes|in:sandbox,production',
            'currency'               => 'sometimes|string|max:10',
            'is_primary'             => 'sometimes|boolean',
            'is_active'              => 'sometimes|boolean',
            'metadata'               => 'nullable|array',
        ]);

        // Enforce one primary per provider
        if (!empty($validated['is_primary'])) {
            PaymentMethod::where('provider_id', $paymentMethod->provider_id)
                ->where('id', '!=', $paymentMethod->id)
                ->update(['is_primary' => false]);
        }

        // Only update credential fields if they are provided (not empty strings)
        $updateData = [];
        foreach ($validated as $key => $value) {
            // Skip empty strings for credential fields to avoid encryption errors
            if (in_array($key, ['api_key', 'api_secret', 'api_subscription_key', 'merchant_id'])) {
                if ($value !== '' && $value !== null) {
                    $updateData[$key] = $value;
                }
            } else {
                // For non-credential fields, include the value even if null
                $updateData[$key] = $value;
            }
        }

        // Use the model (not the query builder) so the encrypted casts are
        // applied. A query-builder update would persist raw provider secrets.
        $paymentMethod->fill($updateData)->save();

        // Reload the model to get fresh data
        $paymentMethod->refresh();

        return response()->json($paymentMethod);
    }

    public function destroy(PaymentMethod $paymentMethod): JsonResponse
    {
        $this->ensureProviderOwns($paymentMethod);
        abort_unless($this->canManage(request()), 403, 'Only a provider owner may manage payment methods.');

        $paymentMethod->update(['is_active' => false]); // Soft-disable, don't delete (preserve history)
        return response()->json(['message' => 'Payment method deactivated.']);
    }

    /**
     * Verify merchant credentials for a payment method.
     * This validates that the provided API credentials work with the provider.
     */
    public function verifyCredentials(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->ensureProviderOwns($paymentMethod);
        abort_unless($this->canManage($request), 403, 'Only a provider owner may manage payment methods.');

        $validated = $request->validate([
            'merchant_id'          => 'required|string|max:100',
            'api_key'              => 'required|string',
            'api_secret'           => 'nullable|string',
            'api_subscription_key' => 'required|string',
            'environment'          => 'required|in:sandbox,production',
        ]);

        // Verify credentials by testing with the provider (don't save to DB)
        try {
            if ($paymentMethod->provider === 'mtn' || $paymentMethod->provider === 'mtn_momo') {
                $momoService = new \App\Services\Payments\MTNMomoService();
                $momoService->setCredentials([
                    'merchant_id' => $validated['merchant_id'],
                    'api_key' => $validated['api_key'],
                    'api_subscription_key' => $validated['api_subscription_key'],
                    'environment' => $validated['environment'],
                ]);

                // Test by getting access token
                $token = $momoService->getAccessToken();

                if ($token) {
                    // Only mark as verified, don't save credentials yet
                    $paymentMethod->update([
                        'credentials_verified_at' => now(),
                    ]);

                    return response()->json([
                        'message' => 'Credentials verified successfully. Click Save to persist them.',
                    ]);
                }
            }

            // For other providers or if verification fails
            throw new \Exception('Failed to verify credentials');

        } catch (\Exception $e) {
            Log::error('Payment method credential verification failed', [
                'provider' => $paymentMethod->provider,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Credential verification failed: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Test a payment method connection without saving credentials.
     * Useful for validation before saving.
     */
    public function testConnection(Request $request): JsonResponse
    {
        abort_unless($this->canManage($request), 403, 'Only a provider owner may manage payment methods.');
        $validated = $request->validate([
            'provider'             => 'required|in:mtn_momo,airtel_money,flutterwave',
            'merchant_id'          => 'nullable|string|max:100',
            'api_key'              => 'required|string',
            'api_secret'           => 'nullable|string',
            'api_subscription_key' => 'required|string',
            'environment'          => 'required|in:sandbox,production',
        ]);

        $provider = $validated['provider'];
        $credentials = [
            'api_key' => $validated['api_key'],
            'api_subscription_key' => $validated['api_subscription_key'],
            'merchant_id' => $validated['merchant_id'],
            'environment' => $validated['environment'],
        ];

        try {
            // Only MTN MoMo is currently implemented
            if ($provider === 'mtn_momo') {
                $momoService = new \App\Services\Payments\MTNMomoService();
                $momoService->setCredentials($credentials);
                $token = $momoService->getAccessToken();

                if (!$token) {
                    throw new \Exception('Failed to obtain access token');
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Connection test successful',
                    'provider' => $provider,
                    'environment' => $validated['environment'],
                    'test_result' => ['token_obtained' => true],
                ]);
            }

            // For other providers, return not implemented
            return response()->json([
                'success' => false,
                'message' => 'Provider not yet implemented',
                'provider' => $provider,
            ], 422);

        } catch (\Exception $e) {
            Log::error('Payment method connection test failed', [
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Connection test failed: ' . $e->getMessage(),
                'provider' => $provider,
            ], 422);
        }
    }
}
