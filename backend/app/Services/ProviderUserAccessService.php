<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Provider;
use App\Models\ProviderUser;
use App\Models\ProviderUserLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ProviderUserAccessService manages Provider operational access (`provider_users`)
 * and location-level assignments (`provider_user_locations`) for an Organization's
 * Providers.
 *
 * Preserves strict separation between:
 *  - OrganizationMembership (commercial governance)
 *  - ProviderUser (Provider operational access)
 *  - ProviderUserLocation (Location-scoped access)
 *  - Staff & SpecialistAssignment (untouched here)
 */
class ProviderUserAccessService
{
    public const ASSIGNABLE_ROLES = ['owner', 'manager', 'staff', 'receptionist'];
    public const AUTHORITY_SCOPES = ['provider_wide', 'location_scoped'];

    /**
     * Grant an existing active Organization member User operational access to a Provider.
     */
    public function grantAccess(
        Organization $organization,
        Provider $provider,
        int $userId,
        string $role,
        string $authorityScope,
        array $locationIds = []
    ): ProviderUser {
        $this->assertValidRole($role);
        $this->assertValidScope($authorityScope);

        return DB::transaction(function () use ($organization, $provider, $userId, $role, $authorityScope, $locationIds) {
            // Option A: Target User must hold an active OrganizationMembership in this Organization.
            $isActiveOrgMember = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $userId)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->exists();

            if (!$isActiveOrgMember) {
                throw new InvalidArgumentException('User must be an active member of this organization before receiving provider access.');
            }

            $alreadyAssigned = ProviderUser::query()
                ->where('provider_id', $provider->id)
                ->where('user_id', $userId)
                ->exists();

            if ($alreadyAssigned) {
                throw new InvalidArgumentException('User already has operational access to this provider.');
            }

            $uniqueLocationIds = $this->normalizeLocationIds($locationIds);

            if ($authorityScope === 'provider_wide' && count($uniqueLocationIds) > 0) {
                throw new InvalidArgumentException('Provider-wide access cannot carry location-specific assignments.');
            }

            $this->assertLocationsBelongToProvider($provider, $uniqueLocationIds);

            $providerUser = new ProviderUser([
                'user_id'         => $userId,
                'provider_id'     => $provider->id,
                'role'            => $role,
                'authority_scope' => $authorityScope,
            ]);
            $providerUser->id = (string) Str::uuid();
            $providerUser->save();

            if ($authorityScope === 'location_scoped' && count($uniqueLocationIds) > 0) {
                foreach ($uniqueLocationIds as $locationId) {
                    ProviderUserLocation::create([
                        'provider_user_id' => $providerUser->id,
                        'location_id'      => $locationId,
                    ]);
                }
            }

            return $providerUser->load([
                'user:id,name,email,status',
                'locationAuthorities.location:id,provider_id,name',
            ]);
        });
    }

    /**
     * Update an existing ProviderUser's operational role and/or authority_scope.
     */
    public function updateAccess(
        Provider $provider,
        ProviderUser $providerUser,
        ?string $role = null,
        ?string $authorityScope = null,
        ?array $locationIds = null
    ): ProviderUser {
        if ((string) $providerUser->provider_id !== (string) $provider->id) {
            throw new InvalidArgumentException('Provider user does not belong to this provider.');
        }

        if ($role !== null) {
            $this->assertValidRole($role);
        }

        if ($authorityScope !== null) {
            $this->assertValidScope($authorityScope);
        }

        return DB::transaction(function () use ($provider, $providerUser, $role, $authorityScope, $locationIds) {
            $ownerCount = null;
            if ($providerUser->role === 'owner') {
                $ownerCount = ProviderUser::query()
                    ->where('provider_id', $provider->id)
                    ->where('role', 'owner')
                    ->lockForUpdate()
                    ->get(['id'])
                    ->count();

                // Protect the last Provider owner from demotion.
                if ($role !== null && $role !== 'owner' && $ownerCount <= 1) {
                    throw new InvalidArgumentException('Cannot demote the last owner of this provider.');
                }
            }

            $nextScope = $authorityScope ?? $providerUser->authority_scope;
            $uniqueLocationIds = $locationIds !== null ? $this->normalizeLocationIds($locationIds) : null;

            if ($nextScope === 'provider_wide' && $uniqueLocationIds !== null && count($uniqueLocationIds) > 0) {
                throw new InvalidArgumentException('Provider-wide access cannot carry location-specific assignments.');
            }

            // Protect the last Provider owner from becoming location_scoped with zero locations.
            if ($providerUser->role === 'owner'
                && ($role === null || $role === 'owner')
                && $ownerCount !== null
                && $ownerCount <= 1
                && $nextScope === 'location_scoped'
            ) {
                $resultingLocationCount = $uniqueLocationIds !== null
                    ? count($uniqueLocationIds)
                    : ProviderUserLocation::query()
                        ->where('provider_user_id', $providerUser->id)
                        ->count();

                if ($resultingLocationCount < 1) {
                    throw new InvalidArgumentException(
                        'The last owner of this provider must be assigned to at least one location when location-scoped.'
                    );
                }
            }

            $updates = [];
            if ($role !== null) {
                $updates['role'] = $role;
            }
            if ($authorityScope !== null) {
                $updates['authority_scope'] = $authorityScope;
            }
            if (!empty($updates)) {
                $providerUser->update($updates);
            }

            if ($nextScope === 'provider_wide') {
                // Clear stale location assignments when switching to provider_wide.
                ProviderUserLocation::query()
                    ->where('provider_user_id', $providerUser->id)
                    ->delete();
            } elseif ($uniqueLocationIds !== null) {
                $this->replaceLocations($provider, $providerUser, $uniqueLocationIds);
            }

            return $providerUser->fresh([
                'user:id,name,email,status',
                'locationAuthorities.location:id,provider_id,name',
            ]);
        });
    }

    /**
     * Synchronize location assignments for a location_scoped ProviderUser.
     */
    public function syncLocations(
        Provider $provider,
        ProviderUser $providerUser,
        array $locationIds
    ): ProviderUser {
        if ((string) $providerUser->provider_id !== (string) $provider->id) {
            throw new InvalidArgumentException('Provider user does not belong to this provider.');
        }

        if ($providerUser->isProviderWide()) {
            throw new InvalidArgumentException('Cannot assign locations to a provider-wide user. Switch authority_scope to location_scoped first.');
        }

        $uniqueLocationIds = $this->normalizeLocationIds($locationIds);

        return DB::transaction(function () use ($provider, $providerUser, $uniqueLocationIds) {
            if ($providerUser->role === 'owner' && count($uniqueLocationIds) < 1) {
                $ownerCount = ProviderUser::query()
                    ->where('provider_id', $provider->id)
                    ->where('role', 'owner')
                    ->lockForUpdate()
                    ->get(['id'])
                    ->count();

                if ($ownerCount <= 1) {
                    throw new InvalidArgumentException(
                        'The last owner of this provider must be assigned to at least one location when location-scoped.'
                    );
                }
            }

            $this->replaceLocations($provider, $providerUser, $uniqueLocationIds);

            return $providerUser->fresh([
                'user:id,name,email,status',
                'locationAuthorities.location:id,provider_id,name',
            ]);
        });
    }

    /**
     * Revoke a ProviderUser's operational access (cascades provider_user_locations).
     */
    public function revokeAccess(Provider $provider, ProviderUser $providerUser): void
    {
        if ((string) $providerUser->provider_id !== (string) $provider->id) {
            throw new InvalidArgumentException('Provider user does not belong to this provider.');
        }

        DB::transaction(function () use ($provider, $providerUser) {
            if ($providerUser->role === 'owner') {
                $ownerCount = ProviderUser::query()
                    ->where('provider_id', $provider->id)
                    ->where('role', 'owner')
                    ->lockForUpdate()
                    ->get(['id'])
                    ->count();

                if ($ownerCount <= 1) {
                    throw new InvalidArgumentException('Cannot revoke the last owner of this provider.');
                }
            }

            $providerUser->delete();
        });
    }

    private function assertValidRole(string $role): void
    {
        if (!in_array($role, self::ASSIGNABLE_ROLES, true)) {
            throw new InvalidArgumentException('Unsupported provider role.');
        }
    }

    private function assertValidScope(string $authorityScope): void
    {
        if (!in_array($authorityScope, self::AUTHORITY_SCOPES, true)) {
            throw new InvalidArgumentException('Unsupported authority scope.');
        }
    }

    /**
     * @return string[]
     */
    private function normalizeLocationIds(array $locationIds): array
    {
        return array_values(array_unique(array_map('strval', $locationIds)));
    }

    /**
     * Verify every location_id belongs to the target Provider.
     *
     * @param string[] $locationIds
     */
    private function assertLocationsBelongToProvider(Provider $provider, array $locationIds): void
    {
        if (empty($locationIds)) {
            return;
        }

        foreach ($locationIds as $locationId) {
            if (!Str::isUuid($locationId)) {
                throw new InvalidArgumentException('Invalid location identifier.');
            }
        }

        $matchedCount = Location::query()
            ->where('provider_id', $provider->id)
            ->whereIn('id', $locationIds)
            ->count();

        if ($matchedCount !== count($locationIds)) {
            throw new InvalidArgumentException('One or more locations do not belong to this provider.');
        }
    }

    /**
     * @param string[] $locationIds
     */
    private function replaceLocations(Provider $provider, ProviderUser $providerUser, array $locationIds): void
    {
        $this->assertLocationsBelongToProvider($provider, $locationIds);

        ProviderUserLocation::query()
            ->where('provider_user_id', $providerUser->id)
            ->whereNotIn('location_id', $locationIds)
            ->delete();

        foreach ($locationIds as $locationId) {
            ProviderUserLocation::firstOrCreate([
                'provider_user_id' => $providerUser->id,
                'location_id'      => $locationId,
            ]);
        }
    }
}
