<?php

namespace App\Models;

use App\Support\TenantBootstrap;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PlatformAdminAuditLog — append-only administrative audit history for the
 * PO-4 delegation, settings and system-operation domains.
 *
 * Source records (financial audit, ecosystem audit) are preserved in their own
 * tables and are only read, never rewritten, by the central audit surface.
 * This table never stores passwords, hashes, tokens, gateway secrets or any
 * other credential material.
 */
class PlatformAdminAuditLog extends Model
{
    use HasUuids;

    public const DOMAIN_ADMINISTRATOR   = 'administrator';
    public const DOMAIN_SETTINGS        = 'settings';
    public const DOMAIN_SYSTEM_OPERATION = 'system_operation';

    public const ACTION_ADMIN_INVITED          = 'administrator_invited';
    public const ACTION_ADMIN_ACCEPTED         = 'administrator_accepted';
    public const ACTION_ADMIN_ROLE_CHANGED     = 'administrator_role_changed';
    public const ACTION_ADMIN_PERMISSIONS_CHANGED = 'administrator_permissions_changed';
    public const ACTION_ADMIN_SUSPENDED        = 'administrator_suspended';
    public const ACTION_ADMIN_REINSTATED       = 'administrator_reinstated';
    public const ACTION_ADMIN_REVOKED          = 'administrator_access_revoked';
    public const ACTION_SETTINGS_UPDATED       = 'platform_setting_updated';
    public const ACTION_SYSTEM_OP_AUTHORIZED   = 'system_operation_authorized';
    public const ACTION_SYSTEM_OP_COMPLETED    = 'system_operation_completed';

    protected $fillable = [
        'actor_user_id',
        'actor_email',
        'action',
        'subject_domain',
        'subject_type',
        'subject_id',
        'subject_label',
        'previous_values',
        'new_values',
        'reason',
    ];

    protected $casts = [
        'previous_values' => 'array',
        'new_values'      => 'array',
    ];

    public function getConnectionName(): ?string
    {
        return TenantBootstrap::connectionName();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
