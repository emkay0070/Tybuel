<?php

namespace App\Models;

use App\Domain\Platform\PlatformRole;
use App\Support\TenantBootstrap;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PlatformAdminAssignment — a durable, database-managed delegated
 * administrative assignment bound to an existing User identity.
 *
 * This table deliberately has no representation of the founding Platform
 * Owner: the Owner remains a server-side `PLATFORM_OWNERS` bootstrap and can
 * never be created, edited, suspended or removed through this table. Roles are
 * restricted to the approved delegated roles.
 *
 * Administrative access (`status`) is intentionally separate from the
 * underlying User's legitimate business account status (`users.status`);
 * suspending administrative access never disables the person's own account.
 */
class PlatformAdminAssignment extends Model
{
    use HasUuids;

    public const STATUS_INVITED   = 'invited';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_REVOKED   = 'revoked';

    /** Roles that may be delegated through this table. */
    public const DELEGATABLE_ROLES = [
        PlatformRole::PLATFORM_SUPER_ADMIN,
        PlatformRole::DEVELOPER,
        PlatformRole::SUPPORT,
    ];

    protected $fillable = [
        'user_id',
        'role',
        'status',
        'granted_permissions',
        'revoked_permissions',
        'invited_by',
        'invite_token_hash',
        'invited_at',
        'accepted_at',
        'activated_at',
        'suspended_by',
        'suspended_at',
        'suspension_reason',
        'revoked_by',
        'revoked_at',
        'revocation_reason',
        'last_reason',
    ];

    protected $casts = [
        'granted_permissions' => 'array',
        'revoked_permissions'  => 'array',
        'invited_at'           => 'datetime',
        'accepted_at'          => 'datetime',
        'activated_at'         => 'datetime',
        'suspended_at'         => 'datetime',
        'revoked_at'           => 'datetime',
    ];

    /** Hidden — never expose the raw invitation token hash through any API. */
    protected $hidden = ['invite_token_hash'];

    public function getConnectionName(): ?string
    {
        return TenantBootstrap::connectionName();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** True while the assignment confers delegated authority. */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isTerminal(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }

    /**
     * @return array<int, string>
     */
    public function granted(): array
    {
        return is_array($this->granted_permissions) ? $this->granted_permissions : [];
    }

    /**
     * @return array<int, string>
     */
    public function revoked(): array
    {
        return is_array($this->revoked_permissions) ? $this->revoked_permissions : [];
    }
}
