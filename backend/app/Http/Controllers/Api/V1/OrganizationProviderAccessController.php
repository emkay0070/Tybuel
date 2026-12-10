<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Services\OrganizationContext;
use App\Services\ProviderUserAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * OrganizationProviderAccessController manages Provider operational access
 * (`provider_users`) and Location assignments (`provider_user_locations`)
 * for Providers owned by the server-resolved Organization.
 *
 * Protected by auth.any, organization.context, and organization.db_context.
 * Requires Organization Owner or Admin authority.
 */
class OrganizationProviderAccessController extends Controller
{
    public function __construct(
        protected OrganizationContext $organizationContext,
        protected ProviderUserAccessService $accessService
    ) {
    }

    /**
     * Grant an active Organization member User operational access to a Provider.
     */
    public function store(Request $request, string $provider): JsonResponse
    {
        $resolved = $this->resolveOrgAndProvider($request, $provider);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        [$org, $providerModel] = $resolved;

        $validated = $request->validate([
            'user_id'         => 'required|integer',
            'role'            => ['required', Rule::in(ProviderUserAccessService::ASSIGNABLE_ROLES)],
            'authority_scope' => ['required', Rule::in(ProviderUserAccessService::AUTHORITY_SCOPES)],
            'location_ids'    => 'sometimes|array',
            'location_ids.*'  => 'uuid',
        ]);

        try {
            $providerUser = $this->accessService->grantAccess(
                $org,
                $providerModel,
                (int) $validated['user_id'],
                $validated['role'],
                $validated['authority_scope'],
                $validated['location_ids'] ?? []
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'       => 'Provider access granted successfully.',
            'provider_user' => $this->formatProviderUser($providerUser),
        ], 201);
    }

    /**
     * Update an existing ProviderUser's role and/or authority_scope.
     */
    public function update(Request $request, string $provider, string $providerUser): JsonResponse
    {
        $resolved = $this->resolveOrgAndProvider($request, $provider);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        [, $providerModel] = $resolved;

        $target = $this->resolveProviderUser($providerModel, $providerUser);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        $validated = $request->validate([
            'role'            => ['sometimes', Rule::in(ProviderUserAccessService::ASSIGNABLE_ROLES)],
            'authority_scope' => ['sometimes', Rule::in(ProviderUserAccessService::AUTHORITY_SCOPES)],
            'location_ids'    => 'sometimes|array',
            'location_ids.*'  => 'uuid',
        ]);

        if (!array_key_exists('role', $validated)
            && !array_key_exists('authority_scope', $validated)
            && !array_key_exists('location_ids', $validated)
        ) {
            return response()->json(['message' => 'No access changes were provided.'], 422);
        }

        try {
            $updated = $this->accessService->updateAccess(
                $providerModel,
                $target,
                $validated['role'] ?? null,
                $validated['authority_scope'] ?? null,
                $validated['location_ids'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'       => 'Provider access updated successfully.',
            'provider_user' => $this->formatProviderUser($updated),
        ]);
    }

    /**
     * Synchronize Location assignments for a location_scoped ProviderUser.
     */
    public function syncLocations(Request $request, string $provider, string $providerUser): JsonResponse
    {
        $resolved = $this->resolveOrgAndProvider($request, $provider);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        [, $providerModel] = $resolved;

        $target = $this->resolveProviderUser($providerModel, $providerUser);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        $validated = $request->validate([
            'location_ids'   => 'present|array',
            'location_ids.*' => 'uuid',
        ]);

        try {
            $updated = $this->accessService->syncLocations(
                $providerModel,
                $target,
                $validated['location_ids']
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'       => 'Location assignments updated successfully.',
            'provider_user' => $this->formatProviderUser($updated),
        ]);
    }

    /**
     * Revoke a ProviderUser's operational access.
     */
    public function destroy(Request $request, string $provider, string $providerUser): JsonResponse
    {
        $resolved = $this->resolveOrgAndProvider($request, $provider);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        [, $providerModel] = $resolved;

        $target = $this->resolveProviderUser($providerModel, $providerUser);
        if ($target instanceof JsonResponse) {
            return $target;
        }

        try {
            $this->accessService->revokeAccess($providerModel, $target);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Provider access revoked successfully.']);
    }

    /**
     * @return array{0: \App\Models\Organization, 1: Provider}|JsonResponse
     */
    private function resolveOrgAndProvider(Request $request, string $providerId): array|JsonResponse
    {
        $this->organizationContext->resolveFromRequest($request);
        $org = $this->organizationContext->getOrganization();

        if (!$org) {
            return response()->json(['message' => 'No organization found.'], 404);
        }

        if (!$this->organizationContext->isAdmin()) {
            return response()->json(['message' => 'Insufficient organization authority.'], 403);
        }

        if (!Str::isUuid($providerId)) {
            return response()->json(['message' => 'Invalid provider identifier.'], 422);
        }

        $provider = $org->providers()->whereKey($providerId)->first();
        if (!$provider) {
            return response()->json(['message' => 'Provider not found in organization.'], 404);
        }

        return [$org, $provider];
    }

    private function resolveProviderUser(Provider $provider, string $providerUserId): ProviderUser|JsonResponse
    {
        if (!Str::isUuid($providerUserId)) {
            return response()->json(['message' => 'Invalid provider user identifier.'], 422);
        }

        $providerUser = ProviderUser::query()
            ->where('provider_id', $provider->id)
            ->whereKey($providerUserId)
            ->first();

        if (!$providerUser) {
            return response()->json(['message' => 'Provider user not found for this provider.'], 404);
        }

        return $providerUser;
    }

    private function formatProviderUser(ProviderUser $providerUser): array
    {
        $locations = $providerUser->isProviderWide()
            ? []
            : $providerUser->locationAuthorities
                ->map(fn ($auth) => $auth->location)
                ->filter(fn ($loc) => $loc !== null && (string) $loc->provider_id === (string) $providerUser->provider_id)
                ->map(fn ($loc) => [
                    'id'   => $loc->id,
                    'name' => $loc->name,
                ])
                ->values()
                ->all();

        return [
            'id'              => $providerUser->id,
            'user_id'         => $providerUser->user_id,
            'provider_id'     => $providerUser->provider_id,
            'role'            => $providerUser->role,
            'authority_scope' => $providerUser->authority_scope,
            'user'            => $providerUser->user ? [
                'id'     => $providerUser->user->id,
                'name'   => $providerUser->user->name,
                'email'  => $providerUser->user->email,
                'status' => $providerUser->user->status,
            ] : null,
            'locations'       => $locations,
        ];
    }
}
