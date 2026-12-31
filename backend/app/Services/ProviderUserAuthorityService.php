<?php

namespace App\Services;

use App\Models\ProviderUser;
use App\Models\Location;
use App\Models\Provider;
use Illuminate\Support\Facades\Auth;

class ProviderUserAuthorityService
{
    /**
     * Resolve authority for a provider user.
     */
    public function resolveAuthority(ProviderUser $providerUser): array
    {
        return [
            'provider_id' => $providerUser->provider_id,
            'user_id' => $providerUser->user_id,
            'role' => $providerUser->role,
            'authority_scope' => $providerUser->authority_scope,
            'permitted_locations' => $providerUser->getPermittedLocations()->map(fn ($loc) => [
                'id' => $loc->id,
                'name' => $loc->name,
                'address' => $loc->address,
            ]),
            'capabilities' => [
                'view_staff' => $this->canPerformAction($providerUser, 'view_staff'),
                'manage_staff' => $this->canPerformAction($providerUser, 'manage_staff'),
                'view_bookings' => $this->canPerformAction($providerUser, 'view_bookings'),
                'manage_bookings' => $this->canPerformAction($providerUser, 'manage_bookings'),
                'operate_floor' => $this->canPerformAction($providerUser, 'operate_floor'),
                'manage_services' => $this->canPerformAction($providerUser, 'manage_services'),
                'manage_settings' => $this->canPerformAction($providerUser, 'manage_settings'),
                'manage_invitations' => $this->canPerformAction($providerUser, 'manage_invitations'),
                'view_operational_team' => $this->canPerformAction($providerUser, 'view_operational_team'),
                'assign_professional' => $this->canPerformAction($providerUser, 'assign_professional'),
                'record_booking_payment' => $this->canPerformAction($providerUser, 'record_booking_payment'),
                'view_payment_receipts' => $this->canPerformAction($providerUser, 'view_payment_receipts'),
                'refund_booking_payment' => $this->canPerformAction($providerUser, 'refund_booking_payment'),
                'manage_payment_methods' => $this->canPerformAction($providerUser, 'manage_payment_methods'),
                'view_financial_reports' => $this->canPerformAction($providerUser, 'view_financial_reports'),
                'manage_financial_records' => $this->canPerformAction($providerUser, 'manage_financial_records'),
            ],
        ];
    }

    /**
     * Check if a user can access a specific location.
     */
    public function canAccessLocation(ProviderUser $providerUser, string $locationId): bool
    {
        // Validate location belongs to the provider
        $location = Location::where('id', $locationId)
            ->where('provider_id', $providerUser->provider_id)
            ->first();

        if (!$location) {
            return false;
        }

        return $providerUser->canAccessLocation($locationId);
    }

    /**
     * Check if a user can perform an action based on role and authority.
     */
    public function canPerformAction(ProviderUser $providerUser, string $action): bool
    {
        $role = $providerUser->role;

        return match ($action) {
            'view_staff', 'manage_staff' => in_array($role, ['owner', 'manager']),
            'view_bookings' => in_array($role, ['owner', 'manager', 'staff', 'receptionist']),
            'manage_bookings' => in_array($role, ['owner', 'manager', 'receptionist']),
            'operate_floor' => in_array($role, ['owner', 'manager', 'receptionist', 'staff']),
            'manage_services' => in_array($role, ['owner', 'manager']),
            'manage_settings' => in_array($role, ['owner', 'manager']),
            'manage_invitations' => in_array($role, ['owner', 'manager']),
            'view_operational_team' => in_array($role, ['owner', 'manager', 'receptionist']),
            'assign_professional' => in_array($role, ['owner', 'manager', 'receptionist']),
            'record_booking_payment', 'view_payment_receipts' => in_array($role, ['owner', 'manager', 'receptionist']),
            'refund_booking_payment', 'view_financial_reports', 'manage_financial_records' => in_array($role, ['owner', 'manager']),
            'manage_payment_methods' => $role === 'owner' && $providerUser->isProviderWide(),
            default => false,
        };
    }

    /** Resolve and check a provider user's action and optional location in one place. */
    public function userCanPerformAction(string $providerId, ?string $userId, string $action, ?string $locationId = null): bool
    {
        if (!$userId) {
            return false;
        }

        $providerUser = ProviderUser::where('provider_id', $providerId)
            ->where('user_id', $userId)
            ->first();

        if (!$providerUser || !$this->canPerformAction($providerUser, $action)) {
            return false;
        }

        if ($locationId) {
            return $this->canAccessLocation($providerUser, $locationId);
        }

        // Location-scoped memberships must never be treated as provider-wide
        // when a controller receives an "all locations" context.
        return !$providerUser->isLocationScoped();
    }

    /**
     * Validate current context (provider + location) for the authenticated user.
     */
    public function validateCurrentContext(string $providerId, ?string $locationId = null): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        $providerUser = ProviderUser::where('user_id', $user->id)
            ->where('provider_id', $providerId)
            ->first();

        if (!$providerUser) {
            return false;
        }

        // If no location specified, provider-level context is valid
        if (!$locationId) {
            return true;
        }

        // Validate location access
        return $this->canAccessLocation($providerUser, $locationId);
    }

    /**
     * Validate location scope for the authenticated user.
     * 
     * Enforces:
     * - provider-wide + no location/all → allowed
     * - provider-wide + valid provider location → allowed
     * - location-scoped + no location/all → forbidden
     * - location-scoped + permitted location → allowed
     * - location-scoped + unpermitted location → forbidden
     */
    public function validateLocationScope(string $providerId, ?string $locationId = null): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        $providerUser = ProviderUser::where('user_id', $user->id)
            ->where('provider_id', $providerId)
            ->first();

        if (!$providerUser) {
            return false;
        }

        // Provider-wide users can access any scope
        if ($providerUser->isProviderWide()) {
            return true;
        }

        // Location-scoped users must specify a permitted location
        if ($providerUser->isLocationScoped()) {
            // No location specified - forbidden for location-scoped users
            if (!$locationId) {
                return false;
            }
            // Validate the specific location is permitted
            return $this->canAccessLocation($providerUser, $locationId);
        }

        return false;
    }

    /**
     * Get permitted locations for a provider user.
     */
    public function getPermittedLocations(ProviderUser $providerUser)
    {
        return $providerUser->getPermittedLocations();
    }

    /**
     * The sole location authorized for the authenticated user at this provider,
     * or null when the user is provider-wide / location-scoped with zero or
     * multiple permitted locations. Never widens access.
     */
    public function solePermittedLocation(string $providerId): ?Location
    {
        $user = Auth::user();
        if (!$user) {
            return null;
        }
        $providerUser = ProviderUser::where('user_id', $user->id)
            ->where('provider_id', $providerId)
            ->first();
        if (!$providerUser || !$providerUser->isLocationScoped()) {
            return null;
        }
        $locations = $providerUser->getPermittedLocations()->filter();
        return $locations->count() === 1 ? $locations->first() : null;
    }

    /**
     * Resolve the authority granted by ACCEPTING a provider invitation.
     *
     * Contract, in order:
     *  1. An explicit invitation location (location_id / location_ids) wins —
     *     location_scoped to exactly those locations.
     *  2. provider_wide only when the invitation contract asks for it (or is
     *     silent about location, i.e. provider-wide by omission) AND the
     *     inviter actually holds provider-wide authority.
     *  3. A single-location provider resolves to its sole location.
     *  4. Otherwise fail closed: grant only the inviter's own permitted
     *     locations — never more than the inviter holds.
     *
     * @return array{scope: 'provider_wide'|'location_scoped', location_ids: string[]}
     *
     * @throws \RuntimeException when no legitimate location can be resolved.
     */
    public function resolveInvitationAuthority(\App\Models\Invitation $invitation, string $providerId): array
    {
        $inviterPu = $invitation->created_by
            ? ProviderUser::where('user_id', $invitation->created_by)
                ->where('provider_id', $providerId)->first()
            : null;
        $inviterWide = (bool) ($inviterPu
            && ($inviterPu->isProviderWide() || in_array($inviterPu->role, ['owner', 'admin'], true)));

        $contract = $invitation->authority_scope; // 'provider_wide' | 'location_scoped' | null

        // 1. Explicit invitation location(s), validated against this provider.
        $named = array_values(array_unique(array_filter(array_merge(
            $invitation->location_id ? [(string) $invitation->location_id] : [],
            is_array($invitation->location_ids) ? array_map('strval', $invitation->location_ids) : []
        ))));
        if ($named) {
            $named = Location::where('provider_id', $providerId)->whereIn('id', $named)
                ->pluck('id')->map('strval')->all();
        }
        if ($named) {
            return ['scope' => 'location_scoped', 'location_ids' => $named];
        }

        $providerLocations = Location::where('provider_id', $providerId)
            ->pluck('id')->map('strval')->values();

        // 2. Explicit provider-wide contract backed by inviter authority.
        if ($contract === 'provider_wide' && $inviterWide) {
            return ['scope' => 'provider_wide', 'location_ids' => []];
        }

        // 3. Single-location business: resolve its authorized location.
        if ($providerLocations->count() === 1) {
            return ['scope' => 'location_scoped', 'location_ids' => [$providerLocations->first()]];
        }

        // 4. Provider-wide by omission, but only with inviter authority.
        if ($inviterWide && $contract !== 'location_scoped') {
            return ['scope' => 'provider_wide', 'location_ids' => []];
        }

        // 5. Fail closed: only what the inviter themselves may access.
        $inviterLocations = $inviterPu
            ? $inviterPu->getPermittedLocations()->filter()->pluck('id')->map('strval')->values()->all()
            : [];
        if (!$inviterLocations) {
            throw new \RuntimeException(
                'Invitation authority could not be resolved: the invitation grants no location and the inviter holds no provider-wide authority.'
            );
        }
        return ['scope' => 'location_scoped', 'location_ids' => $inviterLocations];
    }
}
