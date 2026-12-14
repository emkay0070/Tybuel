<?php

namespace App\Services;

use App\Domain\Platform\PlatformRole;
use App\Models\PlatformAdminAssignment;
use App\Models\PortalAccount;
use App\Models\SpecialistAccount;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * PlatformAuthorizationService manages authorization for platform-level governance.
 *
 * Guarantees that:
 * 1. Only legitimate User identities can hold platform governance roles.
 * 2. SpecialistAccount and PortalAccount identities are strictly rejected.
 * 3. Organization and Provider roles never imply platform privileges.
 * 4. Dangerous seeder operations are constrained by environment and role.
 * 5. (PO-4) Delegated administrative authority is durable and database-managed,
 *    always requires a verified identity, and is revocable — a legacy
 *    environment allowlist can never restore authority the Owner revoked.
 * 6. (PO-4) The founding Platform Owner bootstrap is immutable: it is resolved
 *    before any database-managed assignment and cannot be narrowed by it.
 */
class PlatformAuthorizationService
{
    /**
     * Resolve the platform governance role for an authenticatable actor.
     */
    public function resolvePlatformRole(?Authenticatable $actor): ?string
    {
        if (!$actor instanceof User) {
            // SpecialistAccount, PortalAccount, or guest
            return null;
        }

        // 1. Explicit platform_role property on model (in-memory or DB attribute)
        if (!empty($actor->platform_role) && PlatformRole::isValid($actor->platform_role)) {
            return $actor->platform_role;
        }

        // Security requirement (SEC-FIND-01): platform role resolution — whether
        // from the Owner bootstrap, a delegated assignment or an environment
        // allowlist — MUST require a verified email address.
        if (!$actor->hasVerifiedEmail()) {
            return null;
        }

        $email = strtolower(trim($actor->email ?? ''));

        // 2. Protected Platform Owner bootstrap (`PLATFORM_OWNERS`). Resolved
        //    before any database-managed assignment so a delegated record can
        //    never narrow, suspend or revoke the founding Owner.
        if ($email !== '' && in_array($email, $this->ownerEmails(), true)) {
            return PlatformRole::PLATFORM_OWNER;
        }

        // 3. Durable database-managed delegated assignment (PO-4). The database
        //    record is authoritative for delegated administrators: when one
        //    exists it replaces the legacy environment allowlist entirely, so a
        //    suspended or revoked assignment cannot be restored by an
        //    environment entry.
        $assignment = $this->assignmentFor($actor);
        if ($assignment !== null) {
            // A suspended or revoked assignment suppresses legacy environment
            // allowlist resolution — authority that was withdrawn stays
            // withdrawn. An invitation that has not been accepted yet has not
            // withdrawn anything, so resolution falls through to the legacy
            // allowlist until the invitee accepts.
            if ($assignment->isActive()) {
                return PlatformRole::isValid($assignment->role) ? $assignment->role : null;
            }

            if ($assignment->status !== PlatformAdminAssignment::STATUS_INVITED) {
                return null;
            }
        }

        // 4. Legacy configured email lists in config/platform.php
        if ($email !== '') {
            $configuredRoles = config('platform.roles', []);
            foreach ($configuredRoles as $role => $emails) {
                if ($role === PlatformRole::PLATFORM_OWNER) {
                    // Already handled by the bootstrap above.
                    continue;
                }

                if (is_array($emails)) {
                    $normalized = array_map(fn ($e) => strtolower(trim($e)), $emails);
                    if (in_array($email, $normalized, true)) {
                        return $role;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The database-managed assignment bound to a user, if any.
     *
     * Deliberately uncached: this service is a container singleton, so any
     * memo here would outlive an individual HTTP request and delay the effect
     * of a revocation or suspension. One indexed lookup per resolution is the
     * price of "revocation applies to the next protected request".
     * Any assignment row — active or not — is returned, because its mere
     * existence suppresses legacy environment allowlist resolution.
     */
    public function assignmentFor(User $user): ?PlatformAdminAssignment
    {
        return PlatformAdminAssignment::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @return array<int, string>
     */
    private function ownerEmails(): array
    {
        $emails = config('platform.roles.' . PlatformRole::PLATFORM_OWNER, []);

        return is_array($emails)
            ? array_values(array_map(fn ($e) => strtolower(trim((string) $e)), array_filter($emails)))
            : [];
    }

    /**
     * True when the identity is the protected bootstrap Platform Owner.
     */
    public function isProtectedOwner(?Authenticatable $actor): bool
    {
        if (!$actor instanceof User || !$actor->hasVerifiedEmail()) {
            return false;
        }

        $email = strtolower(trim((string) $actor->email));

        return $email !== '' && in_array($email, $this->ownerEmails(), true);
    }

    /**
     * True when the identity holds (or would hold) a platform_owner role from
     * any source. Used to forbid workspace operations against Owner accounts.
     */
    public function isPlatformOwnerIdentity(?Authenticatable $actor): bool
    {
        return $this->resolvePlatformRole($actor) === PlatformRole::PLATFORM_OWNER;
    }

    /**
     * Check if the actor has one of the specified platform roles.
     *
     * @param Authenticatable|null $actor
     * @param string|array<string> $roles
     */
    public function hasPlatformRole(?Authenticatable $actor, string|array $roles): bool
    {
        $resolvedRole = $this->resolvePlatformRole($actor);
        if (!$resolvedRole) {
            return false;
        }

        $roles = is_array($roles) ? $roles : [$roles];
        return in_array($resolvedRole, $roles, true);
    }

    /**
     * Check if the actor possesses a specific administrative capability.
     *
     * PO-4: when the actor holds a database-managed delegated assignment, the
     * explicit permission overrides on that assignment are authoritative —
     * a revoked capability is denied even if the role baseline (or a legacy
     * environment allowlist) would allow it, and a granted capability is
     * allowed only within `platform.grantable` for the assigned role.
     */
    public function canPerform(?Authenticatable $actor, string $capability): bool
    {
        $resolvedRole = $this->resolvePlatformRole($actor);
        if (!$resolvedRole) {
            return false;
        }

        $allowedRoles = config("platform.capabilities.{$capability}", []);
        $baseline = in_array($resolvedRole, $allowedRoles, true);

        if (!$actor instanceof User || $resolvedRole === PlatformRole::PLATFORM_OWNER) {
            // The Owner bootstrap is never narrowed by a delegated record.
            return $baseline;
        }

        $assignment = $this->assignmentFor($actor);
        if ($assignment === null || !$assignment->isActive()) {
            return $baseline;
        }

        if (in_array($capability, $assignment->revoked(), true)) {
            return false;
        }

        if (in_array($capability, $assignment->granted(), true)) {
            // Grants are validated against `platform.grantable` at write time;
            // re-check here so a tampered row cannot widen authority.
            return $this->isGrantable($assignment->role, $capability);
        }

        return $baseline;
    }

    /**
     * Approved role boundary: may `capability` be granted to `role`?
     */
    public function isGrantable(string $role, string $capability): bool
    {
        if ($role === PlatformRole::PLATFORM_OWNER) {
            return false;
        }

        $grantable = config("platform.grantable.{$role}", []);

        return is_array($grantable) && in_array($capability, $grantable, true);
    }

    /**
     * Every capability an actor effectively holds, given their role baseline
     * plus their delegated overrides. Used for the administrators workspace
     * and for frontend navigation, which mirrors effective permissions.
     *
     * @return array<int, string>
     */
    public function effectiveCapabilities(?Authenticatable $actor): array
    {
        $role = $this->resolvePlatformRole($actor);
        if (!$role) {
            return [];
        }

        if ($role === PlatformRole::PLATFORM_OWNER) {
            return $this->capabilitiesForRole($role);
        }

        $assignment = $actor instanceof User ? $this->assignmentFor($actor) : null;

        if ($assignment !== null && ! $assignment->isActive()) {
            // Not yet accepted, suspended or revoked: nothing is delegated.
            return $assignment->status === PlatformAdminAssignment::STATUS_INVITED
                ? $this->capabilitiesForRole($role)
                : [];
        }

        return $this->capabilitiesForRole(
            $role,
            $assignment?->granted() ?? [],
            $assignment?->revoked() ?? []
        );
    }

    /**
     * The capability set for a role, with delegated overrides applied.
     *
     * @param  array<int, string>  $granted
     * @param  array<int, string>  $revoked
     * @return array<int, string>
     */
    public function capabilitiesForRole(string $role, array $granted = [], array $revoked = []): array
    {
        $effective = [];

        foreach (array_keys(config('platform.capabilities', [])) as $capability) {
            if (in_array($capability, $revoked, true)) {
                continue;
            }

            $allowed = in_array($role, config("platform.capabilities.{$capability}", []), true);

            if (!$allowed && in_array($capability, $granted, true)) {
                $allowed = $this->isGrantable($role, $capability);
            }

            if ($allowed) {
                $effective[] = $capability;
            }
        }

        sort($effective);

        return $effective;
    }

    /**
     * Determine if actor can view seeders.
     */
    public function canViewSeeders(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'seeder_view');
    }

    /**
     * Determine if actor can execute or mutate seeders.
     * Subject to production safeguards.
     */
    public function canExecuteSeeders(?Authenticatable $actor): bool
    {
        if ($this->isSeederExecutionDisabledInCurrentEnvironment()) {
            return false;
        }

        return $this->canPerform($actor, 'seeder_execution');
    }

    /**
     * Determine whether seeder execution is disabled in current environment.
     */
    public function isSeederExecutionDisabledInCurrentEnvironment(): bool
    {
        $shouldDisableInProduction = config('platform.disable_seeders_in_production', true);

        return $shouldDisableInProduction && app()->environment('production');
    }

    /**
     * Determine if actor can view platform subscription invoices.
     */
    public function canViewPlatformInvoices(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'invoices_view');
    }

    /**
     * Determine if actor can verify or reject platform subscription invoices.
     */
    public function canVerifyOrRejectInvoices(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'invoices_verify_reject');
    }

    /**
     * Determine if actor can manage platform payment methods.
     */
    public function canManagePaymentMethods(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'payment_methods_manage');
    }

    /**
     * Determine if actor can view decrypted platform payment method details.
     */
    public function canViewPaymentMethodDetails(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'payment_methods_view_details');
    }

    /**
     * Determine if actor can manage schedule migration.
     */
    public function canManageScheduleMigration(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'schedule_migration_admin');
    }

    // -------------------------------------------------------------------------
    // PO-3: Ecosystem & Commercial Management
    //
    // Read and mutation capabilities are deliberately distinct: an actor that
    // may view the ecosystem / commercial catalogue is not automatically able
    // to mutate it. Platform Owner authority never implies unrestricted data
    // mutation — every mutation capability is evaluated separately.
    // -------------------------------------------------------------------------

    /**
     * Determine if actor can view the ecosystem directories
     * (Organizations, Independent Specialists, Customers).
     */
    public function canViewEcosystem(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'ecosystem_view');
    }

    /**
     * Determine if actor can perform safe, non-destructive ecosystem lifecycle
     * administration (Organization status, Specialist verification review,
     * Specialist account lifecycle).
     */
    public function canManageEcosystem(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'ecosystem_manage');
    }

    /**
     * Determine if actor can view the commercial package catalogue (read).
     */
    public function canViewPlans(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'plans_view');
    }

    /**
     * Determine if actor can create/edit commercial packages and their
     * entitlements (mutation).
     */
    public function canManagePlans(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'plans_manage');
    }

    /**
     * Determine if actor can view subscriptions across both billing domains (read).
     */
    public function canViewSubscriptions(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'subscriptions_view');
    }

    // -------------------------------------------------------------------------
    // PO-4: Administrative Delegation & Governance
    // -------------------------------------------------------------------------

    /** Platform Overview governance summary (read). */
    public function canViewPlatformOverview(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'overview_view');
    }

    /** Reconciliation queue visibility (read). */
    public function canViewReconciliation(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'reconciliation_view');
    }

    /** Centralised administrative audit visibility (read-only). */
    public function canViewAuditLogs(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'audit_logs_view');
    }

    /** Administrator directory (read). */
    public function canViewAdministrators(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'administrators_view');
    }

    /** Administrator appointment / role / permission / access management. */
    public function canManageAdministrators(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'administrators_manage');
    }

    /** Registered system operation registry (read). */
    public function canViewSystemOperations(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'system_operations_view');
    }

    /** Registered system operation execution (environment-restricted). */
    public function canExecuteSystemOperations(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'system_operations_execute');
    }

    /** Platform settings (read). */
    public function canViewPlatformSettings(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'platform_settings_view');
    }

    /** Platform settings mutation (allowlisted application settings only). */
    public function canManagePlatformSettings(?Authenticatable $actor): bool
    {
        return $this->canPerform($actor, 'platform_settings_manage');
    }
}
