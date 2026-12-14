<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PlatformEcosystemAuditLog — immutable administrative mutation history for the
 * PO-3 Ecosystem & Commercial Management modules.
 *
 * Every sensitive mutation records the authenticated actor, the subject, the
 * previous values, the new values and the operator-supplied reason. It never
 * stores passwords, hashes, authentication tokens or payment secrets.
 */
class PlatformEcosystemAuditLog extends Model
{
    use HasUuids;

    public const DOMAIN_ORGANIZATION = 'organization';
    public const DOMAIN_SPECIALIST   = 'specialist';
    public const DOMAIN_PLAN         = 'plan';

    public const ACTION_ORGANIZATION_STATUS_CHANGED = 'organization_status_changed';
    public const ACTION_SPECIALIST_VERIFICATION_UPDATED = 'specialist_verification_updated';
    public const ACTION_SPECIALIST_ACCOUNT_STATUS_CHANGED = 'specialist_account_status_changed';
    public const ACTION_PLAN_CREATED = 'plan_created';
    public const ACTION_PLAN_UPDATED = 'plan_updated';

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

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
