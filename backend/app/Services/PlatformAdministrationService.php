<?php

namespace App\Services;

use App\Domain\Platform\PlatformRole;
use App\Models\PlatformAdminAssignment;
use App\Models\PlatformAdminAuditLog;
use App\Models\User;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PlatformAdministrationService — database-managed administrative delegation.
 *
 * Security invariants enforced here (never only on the frontend):
 *  - The founding Platform Owner is a server-side bootstrap and is never
 *    created, edited, suspended, demoted or removed through this service.
 *  - No operation can target the acting administrator (no self-management,
 *    therefore no self-escalation and no self-suspension).
 *  - Only existing User identities are reused; no password is ever generated,
 *    stored or returned for another person.
 *  - Delegated authority requires a verified email before it becomes active.
 *  - Grants are bounded by `platform.grantable` for the assigned role, so
 *    `administrators_manage` (and therefore Owner authority) can never be
 *    delegated.
 *  - Every mutation requires a reason and writes an immutable audit record.
 */
class PlatformAdministrationService
{
    public const STATUS_FILTERS = ['invited', 'active', 'suspended', 'revoked', 'none'];

    public function __construct(private PlatformAuthorizationService $auth) {}

    // =========================================================================
    // Catalogue
    // =========================================================================

    /**
     * Canonical permission catalogue: capability groups, capability baselines
     * and the approved grantable boundary per delegated role.
     *
     * @return array<string, mixed>
     */
    public function permissionCatalogue(): array
    {
        $capabilities = config('platform.capabilities', []);
        $groups = config('platform.permission_groups', []);

        $catalogue = [];
        foreach ($groups as $group) {
            $entries = [];
            foreach ($group['capabilities'] as $capability) {
                if (!array_key_exists($capability, $capabilities)) {
                    continue;
                }

                $entries[] = [
                    'key'         => $capability,
                    'label'       => $this->labelFor($capability),
                    'description' => $this->descriptionFor($capability),
                    'baseline_roles' => $capabilities[$capability],
                    'grantable_roles' => array_values(array_filter(
                        PlatformRole::all(),
                        fn (string $role) => $this->auth->isGrantable($role, $capability)
                    )),
                ];
            }

            $catalogue[] = [
                'key'          => $group['key'],
                'label'        => $group['label'],
                'capabilities' => $entries,
            ];
        }

        return [
            'groups'           => $catalogue,
            'roles'            => PlatformRole::all(),
            'delegatable_roles' => PlatformAdminAssignment::DELEGATABLE_ROLES,
            'grantable'        => config('platform.grantable', []),
        ];
    }

    // =========================================================================
    // Directory
    // =========================================================================

    /**
     * Searchable administrator directory: protected Owner bootstrap identities
     * plus every database-managed assignment, each with effective permissions.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listAdministrators(array $filters): array
    {
        $ownerEmails = $this->ownerEmails();
        $perPage = $this->perPage($filters);
        $page = $this->page($filters);

        $latest = fn ($column) => fn ($sub) => $sub->from('platform_admin_assignments')
            ->whereColumn('platform_admin_assignments.user_id', 'u.id')
            ->orderByDesc('created_at')
            ->limit(1)
            ->select($column);

        $query = DB::connection(TenantBootstrap::connectionName())
            ->table('users as u')
            ->where(function ($q) use ($ownerEmails) {
                $q->whereIn(DB::raw('lower(u.email)'), $ownerEmails)
                    ->orWhereIn(
                        'u.id',
                        fn ($sub) => $sub->select('user_id')->from('platform_admin_assignments')
                    );
            })
            ->select([
                'u.id', 'u.name', 'u.email', 'u.status as account_status',
                'u.email_verified_at', 'u.created_at',
            ])
            ->selectSub($latest('id'), 'assignment_id')
            ->selectSub($latest('role'), 'assignment_role')
            ->selectSub($latest('status'), 'assignment_status')
            ->selectSub($latest('granted_permissions'), 'granted_permissions')
            ->selectSub($latest('revoked_permissions'), 'revoked_permissions')
            ->selectSub($latest('invited_at'), 'invited_at')
            ->selectSub($latest('accepted_at'), 'accepted_at')
            ->selectSub($latest('activated_at'), 'activated_at')
            ->selectSub($latest('suspended_at'), 'suspended_at')
            ->selectSub($latest('revoked_at'), 'revoked_at')
            ->selectSub($latest('last_reason'), 'last_reason')
            ->selectSub($latest('created_at'), 'assignment_created_at');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw('lower(u.name) like ?', [$term])
                    ->orWhereRaw('lower(u.email) like ?', [$term]);
            });
        }

        $role = (string) ($filters['role'] ?? '');
        if ($role !== '' && PlatformRole::isValid($role)) {
            $roleSub = '(select pa.role from platform_admin_assignments pa ' .
                'where pa.user_id = u.id order by pa.created_at desc limit 1)';

            if ($role === PlatformRole::PLATFORM_OWNER) {
                $query->whereIn(DB::raw('lower(u.email)'), $ownerEmails);
            } else {
                $query->whereNotIn(DB::raw('lower(u.email)'), $ownerEmails)
                    ->whereRaw($roleSub . ' = ?', [$role]);
            }
        }

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::STATUS_FILTERS, true)) {
            $statusSub = '(select pa.status from platform_admin_assignments pa ' .
                'where pa.user_id = u.id order by pa.created_at desc limit 1)';

            if ($status === 'none') {
                $query->whereNotIn(DB::raw('lower(u.email)'), $ownerEmails)
                    ->whereRaw($statusSub . ' is null');
            } elseif ($status === 'active') {
                $query->where(function ($w) use ($ownerEmails, $statusSub) {
                    $w->whereIn(DB::raw('lower(u.email)'), $ownerEmails)
                        ->orWhereRaw($statusSub . ' = ?', ['active']);
                });
            } else {
                $query->whereNotIn(DB::raw('lower(u.email)'), $ownerEmails)
                    ->whereRaw($statusSub . ' = ?', [$status]);
            }
        }

        $query->orderByDesc('u.created_at');

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get();

        $items = $rows->map(fn ($row) => $this->presentAdministrator($row, $ownerEmails))->values();

        return [
            'items' => $items->all(),
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Full detail for one administrator, including assignment history and
     * recent administrative activity.
     *
     * @return array<string, mixed>
     */
    public function getAdministratorDetail(string $userId): array
    {
        $ownerEmails = $this->ownerEmails();

        $row = DB::connection(TenantBootstrap::connectionName())
            ->table('users as u')
            ->where('u.id', $userId)
            ->select([
                'u.id', 'u.name', 'u.email', 'u.status as account_status',
                'u.email_verified_at', 'u.created_at',
            ])
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('id'),
                'assignment_id'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('role'),
                'assignment_role'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('status'),
                'assignment_status'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('granted_permissions'),
                'granted_permissions'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('revoked_permissions'),
                'revoked_permissions'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('invited_at'),
                'invited_at'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('accepted_at'),
                'accepted_at'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('activated_at'),
                'activated_at'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('suspended_at'),
                'suspended_at'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('revoked_at'),
                'revoked_at'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('last_reason'),
                'last_reason'
            )
            ->selectSub(
                fn ($sub) => $sub->from('platform_admin_assignments')
                    ->whereColumn('platform_admin_assignments.user_id', 'u.id')
                    ->orderByDesc('created_at')->limit(1)->select('created_at'),
                'assignment_created_at'
            )
            ->first();

        if (!$row) {
            abort(404, 'Administrator not found.');
        }

        $presented = $this->presentAdministrator($row, $ownerEmails);

        // Assignment history and administrative activity for this identity.
        $history = PlatformAdminAuditLog::query()
            ->where('subject_domain', PlatformAdminAuditLog::DOMAIN_ADMINISTRATOR)
            ->where('subject_id', $userId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (PlatformAdminAuditLog $log) => $this->presentAuditEntry($log))
            ->values()
            ->all();

        $presented['history'] = $history;
        $presented['activity'] = $history;

        return $presented;
    }

    // =========================================================================
    // Invitation / appointment
    // =========================================================================

    /**
     * Invite or appoint an existing User identity to a delegated role.
     *
     * Never creates a User, never sets a password and never returns credential
     * material: only a single-use invitation token is returned, exactly once,
     * for out-of-band delivery to the invitee.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function invite(array $data, User $actor): array
    {
        $this->assertCanManage($actor);

        $email = Str::lower(trim((string) $data['email']));
        $role = (string) $data['role'];

        if (!in_array($role, PlatformAdminAssignment::DELEGATABLE_ROLES, true)) {
            throw ValidationException::withMessages([
                'role' => ['Only Platform Super Admin, Developer and Support roles can be delegated.'],
            ]);
        }

        if ($this->isProtectedOwnerEmail($email)) {
            abort(403, 'The founding Platform Owner is protected and cannot be delegated, reassigned or managed.');
        }

        $target = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if (!$target) {
            throw ValidationException::withMessages([
                'email' => ['No TYBUEL account exists for this email. The person must register first; administrative access is never created through public registration.'],
            ]);
        }

        if ($target->id === $actor->id) {
            abort(403, 'You cannot manage your own administrative access.');
        }

        if ($this->auth->isPlatformOwnerIdentity($target)) {
            abort(403, 'The founding Platform Owner is protected and cannot be delegated, reassigned or managed.');
        }

        $existing = PlatformAdminAssignment::query()
            ->where('user_id', $target->id)
            ->whereIn('status', [
                PlatformAdminAssignment::STATUS_INVITED,
                PlatformAdminAssignment::STATUS_ACTIVE,
                PlatformAdminAssignment::STATUS_SUSPENDED,
            ])
            ->first();

        if ($existing) {
            abort(409, 'This identity already holds a pending or current administrative assignment.');
        }

        $granted = $this->validateGrants($role, (array) ($data['granted_permissions'] ?? []));
        $revoked = $this->validateRevokes((array) ($data['revoked_permissions'] ?? []));

        $token = Str::random(48);

        $assignment = PlatformAdminAssignment::create([
            'user_id'            => $target->id,
            'role'               => $role,
            'status'             => PlatformAdminAssignment::STATUS_INVITED,
            'granted_permissions' => $granted,
            'revoked_permissions' => $revoked,
            'invited_by'         => $actor->id,
            'invite_token_hash'  => hash('sha256', $token),
            'invited_at'         => now(),
            'last_reason'        => (string) ($data['reason'] ?? ''),
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_INVITED,
            $target,
            $actor,
            ['status' => PlatformAdminAssignment::STATUS_INVITED],
            [
                'role'               => $role,
                'status'             => PlatformAdminAssignment::STATUS_INVITED,
                'granted_permissions' => $granted,
                'revoked_permissions' => $revoked,
                'email_verified'     => (bool) $target->hasVerifiedEmail(),
            ],
            (string) ($data['reason'] ?? '')
        );

        return [
            'data' => array_merge(
                $this->presentAssignment($assignment, $target, $role),
                [
                    'effective_permissions' => $this->auth->capabilitiesForRole($role, $granted, $revoked),
                    'email_verified' => (bool) $target->hasVerifiedEmail(),
                    'activates_on_verification' => !$target->hasVerifiedEmail(),
                ]
            ),
            // Returned exactly once. Only a SHA-256 hash is persisted.
            'invitation_token' => $token,
            'message'          => 'Invitation created. Deliver the token to the invitee out of band; it is not stored in plain text and will not be shown again.',
        ];
    }

    /**
     * The invitee accepts their own invitation. Activation additionally
     * requires a verified email address.
     *
     * @return array<string, mixed>
     */
    public function accept(string $token, User $actor): array
    {
        if (!$actor->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'token' => ['Administrative access requires a verified email address.'],
            ]);
        }

        $assignment = PlatformAdminAssignment::query()
            ->where('invite_token_hash', hash('sha256', $token))
            ->where('user_id', $actor->id)
            ->first();

        if (!$assignment) {
            abort(404, 'Invitation not found.');
        }

        if ($assignment->status !== PlatformAdminAssignment::STATUS_INVITED) {
            abort(409, 'This invitation has already been used or is no longer pending.');
        }

        if ($this->auth->isPlatformOwnerIdentity($actor)) {
            abort(403, 'The founding Platform Owner does not use delegated assignments.');
        }

        $assignment->update([
            'status'      => PlatformAdminAssignment::STATUS_ACTIVE,
            'accepted_at' => now(),
            'activated_at'=> now(),
            // The token hash is deliberately retained: it is a SHA-256 of a
            // random single-use secret (never a credential), and keeping it
            // lets a replayed acceptance be rejected as 409 rather than 404.
            // The status check above already makes the token single-use.
            'last_reason' => 'Invitation accepted by the invitee.',
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_ACCEPTED,
            $actor,
            $actor,
            ['status' => PlatformAdminAssignment::STATUS_INVITED],
            ['status' => PlatformAdminAssignment::STATUS_ACTIVE],
            'Invitation accepted by the invitee.'
        );

        return [
            'data' => $this->presentAssignment($assignment->fresh(), $actor, $assignment->role),
            'message' => 'Administrative access activated.',
        ];
    }

    // =========================================================================
    // Role & permission management
    // =========================================================================

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateRole(string $userId, array $data, User $actor): array
    {
        $this->assertCanManage($actor);

        $assignment = $this->targetAssignment($userId, $actor);
        $role = (string) $data['role'];

        if (!in_array($role, PlatformAdminAssignment::DELEGATABLE_ROLES, true)) {
            throw ValidationException::withMessages([
                'role' => ['Only Platform Super Admin, Developer and Support roles can be delegated.'],
            ]);
        }

        $previous = ['role' => $assignment->role];

        // Drop grants that the new role boundary does not allow.
        $granted = $this->validateGrants($role, $assignment->granted());

        $assignment->update([
            'role'               => $role,
            'granted_permissions' => $granted,
            'last_reason'        => trim((string) $data['reason']),
            'activated_at'       => $assignment->status === PlatformAdminAssignment::STATUS_ACTIVE
                ? ($assignment->activated_at ?? now())
                : $assignment->activated_at,
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_ROLE_CHANGED,
            $this->targetUser($userId),
            $actor,
            $previous,
            ['role' => $role, 'granted_permissions' => $granted],
            trim((string) $data['reason'])
        );

        return [
            'data' => $this->presentAssignment($assignment->fresh(), $this->targetUser($userId), $role),
            'message' => 'Role updated.',
        ];
    }

    /**
     * Replace the explicit permission overrides on a delegated assignment.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function setPermissions(string $userId, array $data, User $actor): array
    {
        $this->assertCanManage($actor);

        $assignment = $this->targetAssignment($userId, $actor);
        $target = $this->targetUser($userId);

        $granted = $this->validateGrants($assignment->role, (array) ($data['granted_permissions'] ?? []));
        $revoked = $this->validateRevokes((array) ($data['revoked_permissions'] ?? []));

        // A capability can never be both granted and revoked.
        $revoked = array_values(array_diff($revoked, $granted));

        $previous = [
            'granted_permissions' => $assignment->granted(),
            'revoked_permissions'  => $assignment->revoked(),
        ];

        $assignment->update([
            'granted_permissions' => $granted,
            'revoked_permissions'  => $revoked,
            'last_reason'         => trim((string) $data['reason']),
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_PERMISSIONS_CHANGED,
            $target,
            $actor,
            $previous,
            ['granted_permissions' => $granted, 'revoked_permissions' => $revoked],
            trim((string) $data['reason'])
        );

        return [
            'data' => array_merge(
                $this->presentAssignment($assignment->fresh(), $target, $assignment->role),
                ['effective_permissions' => $this->auth->capabilitiesForRole($assignment->role, $granted, $revoked)]
            ),
            'message' => 'Permissions updated. Changes take effect on the administrator\'s next protected request.',
        ];
    }

    // =========================================================================
    // Administrative access lifecycle
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function suspend(string $userId, array $data, User $actor): array
    {
        $this->assertCanManage($actor);

        $assignment = $this->targetAssignment($userId, $actor);

        if ($assignment->status !== PlatformAdminAssignment::STATUS_ACTIVE) {
            abort(409, 'Only an active administrative assignment can be suspended.');
        }

        $target = $this->targetUser($userId);
        $reason = trim((string) $data['reason']);

        $assignment->update([
            'status'            => PlatformAdminAssignment::STATUS_SUSPENDED,
            'suspended_by'      => $actor->id,
            'suspended_at'      => now(),
            'suspension_reason' => $reason,
            'last_reason'       => $reason,
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_SUSPENDED,
            $target,
            $actor,
            ['status' => PlatformAdminAssignment::STATUS_ACTIVE],
            ['status' => PlatformAdminAssignment::STATUS_SUSPENDED],
            $reason
        );

        return [
            'data' => $this->presentAssignment($assignment->fresh(), $target, $assignment->role),
            'message' => 'Administrative access suspended. The underlying user account is unaffected.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reinstate(string $userId, array $data, User $actor): array
    {
        $this->assertCanManage($actor);

        $assignment = $this->targetAssignment($userId, $actor);

        if ($assignment->status !== PlatformAdminAssignment::STATUS_SUSPENDED) {
            abort(409, 'Only a suspended administrative assignment can be reinstated.');
        }

        $target = $this->targetUser($userId);

        if (!$target->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'reason' => ['Administrative access cannot be reinstated for an unverified identity.'],
            ]);
        }

        $reason = trim((string) $data['reason']);

        $assignment->update([
            'status'            => PlatformAdminAssignment::STATUS_ACTIVE,
            'suspended_by'      => null,
            'suspended_at'      => null,
            'suspension_reason' => null,
            'last_reason'       => $reason,
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_REINSTATED,
            $target,
            $actor,
            ['status' => PlatformAdminAssignment::STATUS_SUSPENDED],
            ['status' => PlatformAdminAssignment::STATUS_ACTIVE],
            $reason
        );

        return [
            'data' => $this->presentAssignment($assignment->fresh(), $target, $assignment->role),
            'message' => 'Administrative access reinstated.',
        ];
    }

    /**
     * Remove delegated access entirely. The record is preserved for history
     * and the identity may be appointed again later.
     *
     * @return array<string, mixed>
     */
    public function revoke(string $userId, array $data, User $actor): array
    {
        $this->assertCanManage($actor);

        $assignment = $this->targetAssignment($userId, $actor);

        if ($assignment->status === PlatformAdminAssignment::STATUS_REVOKED) {
            abort(409, 'Administrative access has already been removed.');
        }

        $target = $this->targetUser($userId);
        $reason = trim((string) $data['reason']);
        $previous = ['status' => $assignment->status, 'role' => $assignment->role];

        $assignment->update([
            'status'            => PlatformAdminAssignment::STATUS_REVOKED,
            'revoked_by'        => $actor->id,
            'revoked_at'        => now(),
            'revocation_reason' => $reason,
            'last_reason'       => $reason,
        ]);

        $this->audit(
            PlatformAdminAuditLog::ACTION_ADMIN_REVOKED,
            $target,
            $actor,
            $previous,
            ['status' => PlatformAdminAssignment::STATUS_REVOKED],
            $reason
        );

        return [
            'data' => $this->presentAssignment($assignment->fresh(), $target, $assignment->role),
            'message' => 'Administrative access removed.',
        ];
    }

    // =========================================================================
    // Governance overview
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $ownerEmails = $this->ownerEmails();

        $byStatus = $this->countGroup(PlatformAdminAssignment::query(), 'status');

        $byRole = $this->countGroup(
            PlatformAdminAssignment::query()
                ->whereIn('status', [PlatformAdminAssignment::STATUS_ACTIVE, PlatformAdminAssignment::STATUS_SUSPENDED]),
            'role'
        );

        $unverifiedPending = PlatformAdminAssignment::query()
            ->where('platform_admin_assignments.status', PlatformAdminAssignment::STATUS_INVITED)
            ->join('users', 'users.id', '=', 'platform_admin_assignments.user_id')
            ->whereNull('users.email_verified_at')
            ->count();

        $recentActivity = PlatformAdminAuditLog::query()
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (PlatformAdminAuditLog $log) => $this->presentAuditEntry($log))
            ->values()
            ->all();

        return [
            'protected_owners' => count($ownerEmails),
            'assignments' => [
                'total'    => array_sum($byStatus),
                'invited'  => (int) ($byStatus[PlatformAdminAssignment::STATUS_INVITED] ?? 0),
                'active'   => (int) ($byStatus[PlatformAdminAssignment::STATUS_ACTIVE] ?? 0),
                'suspended'=> (int) ($byStatus[PlatformAdminAssignment::STATUS_SUSPENDED] ?? 0),
                'revoked'  => (int) ($byStatus[PlatformAdminAssignment::STATUS_REVOKED] ?? 0),
                'awaiting_verification' => (int) $unverifiedPending,
            ],
            'by_role' => $byRole,
            'recent_activity' => $recentActivity,
        ];
    }

    // =========================================================================
    // Internals
    // =========================================================================

    private function assertCanManage(User $actor): void
    {
        if (!$this->auth->canManageAdministrators($actor)) {
            abort(403, 'Forbidden: Platform Owner authority is required to manage administrators.');
        }
    }

    private function targetUser(string $userId): User
    {
        $user = User::find($userId);

        if (!$user) {
            abort(404, 'Administrator not found.');
        }

        if ($this->isProtectedOwnerEmail(Str::lower(trim((string) $user->email)))
            || $this->auth->isPlatformOwnerIdentity($user)) {
            abort(403, 'The founding Platform Owner is protected and cannot be delegated, reassigned or managed.');
        }

        return $user;
    }

    private function targetAssignment(string $userId, User $actor): PlatformAdminAssignment
    {
        if ($userId === (string) $actor->id) {
            abort(403, 'You cannot manage your own administrative access.');
        }

        $user = $this->targetUser($userId);

        $assignment = PlatformAdminAssignment::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->first();

        if (!$assignment) {
            abort(404, 'No administrative assignment exists for this identity.');
        }

        if ($assignment->status === PlatformAdminAssignment::STATUS_REVOKED) {
            abort(409, 'Administrative access has already been removed.');
        }

        return $assignment;
    }

    /**
     * @param  array<int, mixed>  $capabilities
     * @return array<int, string>
     */
    private function validateGrants(string $role, array $capabilities): array
    {
        $known = array_keys(config('platform.capabilities', []));
        $validated = [];

        foreach ($capabilities as $capability) {
            $capability = (string) $capability;

            if (!in_array($capability, $known, true)) {
                throw ValidationException::withMessages([
                    'granted_permissions' => ["Unknown permission: {$capability}."],
                ]);
            }

            if (!$this->auth->isGrantable($role, $capability)) {
                throw ValidationException::withMessages([
                    'granted_permissions' => ["{$capability} cannot be granted to the {$role} role."],
                ]);
            }

            $validated[] = $capability;
        }

        return array_values(array_unique($validated));
    }

    /**
     * @param  array<int, mixed>  $capabilities
     * @return array<int, string>
     */
    private function validateRevokes(array $capabilities): array
    {
        $known = array_keys(config('platform.capabilities', []));
        $validated = [];

        foreach ($capabilities as $capability) {
            $capability = (string) $capability;

            if (!in_array($capability, $known, true)) {
                throw ValidationException::withMessages([
                    'revoked_permissions' => ["Unknown permission: {$capability}."],
                ]);
            }

            $validated[] = $capability;
        }

        return array_values(array_unique($validated));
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
     * Count grouped rows into a plain status => total map.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return array<string, int>
     */
    private function countGroup($query, string $column): array
    {
        $rows = $query
            ->select($column, DB::raw('count(*) as total'))
            ->groupBy($column)
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row->{$column}] = (int) $row->total;
        }

        return $map;
    }

    private function isProtectedOwnerEmail(string $email): bool
    {
        return $email !== '' && in_array($email, $this->ownerEmails(), true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $ownerEmails
     * @return array<string, mixed>
     */
    private function presentAdministrator(object $row, array $ownerEmails): array
    {
        $email = strtolower((string) $row->email);
        $isOwner = in_array($email, $ownerEmails, true);

        $granted = $this->decodeList($row->granted_permissions ?? null);
        $revoked = $this->decodeList($row->revoked_permissions ?? null);

        if ($isOwner) {
            $role = PlatformRole::PLATFORM_OWNER;
            $source = 'bootstrap';
            $accessStatus = 'protected';
            $effective = $this->auth->capabilitiesForRole($role);
            $granted = [];
            $revoked = [];
        } else {
            $role = (string) ($row->assignment_role ?? '');
            $source = 'database';
            $accessStatus = (string) ($row->assignment_status ?? 'none');
            $effective = $role !== ''
                ? $this->auth->capabilitiesForRole($role, $granted, $revoked)
                : [];
        }

        return [
            'id'                     => (string) $row->id,
            'assignment_id'          => $isOwner ? null : ($row->assignment_id ?? null),
            'name'                   => $row->name,
            'email'                  => $row->email,
            'email_verified'         => filled($row->email_verified_at),
            'account_status'         => $row->account_status,
            'source'                 => $source,
            'is_protected_owner'     => $isOwner,
            'role'                   => $role,
            'role_label'             => $this->roleLabel($role),
            'access_status'          => $accessStatus,
            'access_status_label'    => $this->accessStatusLabel($accessStatus),
            'granted_permissions'    => $granted,
            'revoked_permissions'    => $revoked,
            'effective_permissions'  => $effective,
            'invited_at'             => $isOwner ? null : ($row->invited_at ?? null),
            'accepted_at'            => $isOwner ? null : ($row->accepted_at ?? null),
            'activated_at'           => $isOwner ? null : ($row->activated_at ?? null),
            'suspended_at'           => $isOwner ? null : ($row->suspended_at ?? null),
            'revoked_at'             => $isOwner ? null : ($row->revoked_at ?? null),
            'last_reason'            => $isOwner ? null : ($row->last_reason ?? null),
            'assigned_at'            => $isOwner ? null : ($row->assignment_created_at ?? null),
            'created_at'             => $row->created_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentAssignment(PlatformAdminAssignment $assignment, User $user, string $role): array
    {
        $granted = $assignment->granted();
        $revoked = $assignment->revoked();

        return [
            'user_id'                => (string) $user->id,
            'assignment_id'          => (string) $assignment->id,
            'name'                   => $user->name,
            'email'                  => $user->email,
            'email_verified'         => (bool) $user->hasVerifiedEmail(),
            'account_status'         => $user->status,
            'source'                 => 'database',
            'is_protected_owner'     => false,
            'role'                   => $role,
            'role_label'             => $this->roleLabel($role),
            'access_status'          => $assignment->status,
            'access_status_label'    => $this->accessStatusLabel($assignment->status),
            'granted_permissions'    => $granted,
            'revoked_permissions'    => $revoked,
            'invited_at'             => $assignment->invited_at?->toIso8601String(),
            'accepted_at'            => $assignment->accepted_at?->toIso8601String(),
            'activated_at'           => $assignment->activated_at?->toIso8601String(),
            'suspended_at'           => $assignment->suspended_at?->toIso8601String(),
            'revoked_at'             => $assignment->revoked_at?->toIso8601String(),
            'last_reason'            => $assignment->last_reason,
            'assigned_at'            => $assignment->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentAuditEntry(PlatformAdminAuditLog $log): array
    {
        return [
            'id'             => (string) $log->id,
            'action'         => $log->action,
            'domain'         => $log->subject_domain,
            'subject_type'   => $log->subject_type,
            'subject_id'     => $log->subject_id,
            'subject_label'  => $log->subject_label,
            'actor_id'       => $log->actor_user_id ? (string) $log->actor_user_id : null,
            'actor_email'    => $log->actor_email,
            'previous_values'=> $log->previous_values,
            'new_values'     => $log->new_values,
            'reason'         => $log->reason,
            'created_at'     => $log->created_at?->toIso8601String(),
        ];
    }

    /**
     * Write an immutable administrative audit record.
     *
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(
        string $action,
        User $subject,
        User $actor,
        array $previous,
        array $new,
        string $reason
    ): void {
        PlatformAdminAuditLog::create([
            'actor_user_id'  => $actor->id,
            'actor_email'    => $actor->email,
            'action'         => $action,
            'subject_domain' => PlatformAdminAuditLog::DOMAIN_ADMINISTRATOR,
            'subject_type'   => 'user',
            'subject_id'     => $subject->id,
            'subject_label'  => $subject->email,
            'previous_values'=> $previous,
            'new_values'     => $new,
            'reason'         => $reason !== '' ? $reason : null,
        ]);
    }

    /**
     * @param  mixed  $value
     * @return array<int, string>
     */
    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
        }

        return [];
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            PlatformRole::PLATFORM_OWNER       => 'Platform Owner',
            PlatformRole::PLATFORM_SUPER_ADMIN => 'Platform Super Admin',
            PlatformRole::DEVELOPER            => 'Developer',
            PlatformRole::SUPPORT              => 'Support',
            default                            => '—',
        };
    }

    private function accessStatusLabel(string $status): string
    {
        return match ($status) {
            'protected'                    => 'Protected (bootstrap)',
            PlatformAdminAssignment::STATUS_INVITED   => 'Invitation pending',
            PlatformAdminAssignment::STATUS_ACTIVE    => 'Active',
            PlatformAdminAssignment::STATUS_SUSPENDED => 'Access suspended',
            PlatformAdminAssignment::STATUS_REVOKED   => 'Access removed',
            'none'                         => 'No assignment',
            default                        => ucfirst($status),
        };
    }

    private function labelFor(string $capability): string
    {
        $labels = [
            'overview_view'                 => 'Platform overview',
            'ecosystem_view'                => 'View ecosystem directories',
            'ecosystem_manage'              => 'Manage ecosystem lifecycle',
            'plans_view'                    => 'View plans and packages',
            'plans_manage'                  => 'Edit plans and packages',
            'subscriptions_view'            => 'View subscriptions',
            'invoices_view'                 => 'View financial records',
            'invoices_verify_reject'        => 'Verify or reject payments',
            'payment_methods_manage'        => 'Manage collection accounts',
            'payment_methods_view_details'  => 'View collection account details',
            'reconciliation_view'           => 'View reconciliation queue',
            'seeder_view'                   => 'View seeder registry',
            'seeder_execution'              => 'Execute legacy seeders',
            'system_operations_view'        => 'View system operations',
            'system_operations_execute'     => 'Execute system operations',
            'schedule_migration_admin'      => 'Manage schedule migration',
            'audit_logs_view'               => 'View audit logs',
            'administrators_view'           => 'View administrators',
            'administrators_manage'         => 'Manage administrators',
            'platform_settings_view'        => 'View platform settings',
            'platform_settings_manage'      => 'Edit platform settings',
        ];

        return $labels[$capability] ?? $capability;
    }

    private function descriptionFor(string $capability): string
    {
        $descriptions = [
            'administrators_manage' => 'Delegate, reassign, suspend, reinstate and remove administrative access. Owner-only; never delegable.',
            'platform_settings_manage' => 'Change allowlisted application settings. Environment configuration and secrets are never editable.',
            'system_operations_execute' => 'Execute an explicitly registered system operation after confirmation. Restricted to non-production environments.',
            'invoices_verify_reject' => 'Approve or reject received subscription funds.',
        ];

        return $descriptions[$capability] ?? '';
    }

    private function perPage(array $filters): int
    {
        return max(1, min(100, (int) ($filters['per_page'] ?? 20)));
    }

    private function page(array $filters): int
    {
        return max(1, (int) ($filters['page'] ?? 1));
    }
}
