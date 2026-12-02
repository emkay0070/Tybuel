<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * OrganizationTrial — the durable record that an Organization has consumed its
 * one lifetime free trial.
 *
 * The trial belongs to the Organization (never a Provider). This row is the
 * authoritative eligibility marker: it survives independently of the
 * Subscription row, so deleting or expiring the subscription can never make the
 * Organization eligible for another trial. `subscription_id` is nullable and
 * set to NULL when the subscription is deleted, deliberately retaining the
 * consumption record.
 */
class OrganizationTrial extends Model
{
    use HasUuids;

    protected $table = 'organization_trials';

    protected $fillable = [
        'organization_id',
        'plan_id',
        'subscription_id',
        'started_at',
        'trial_ends_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'trial_ends_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
