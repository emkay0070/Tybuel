<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class SpecialistSubscription extends Model
{
    use HasFactory, HasUuids;

    public const STATUS_ACTIVE    = 'active';
    public const STATUS_TRIALING  = 'trialing';
    public const STATUS_PAST_DUE  = 'past_due';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED   = 'expired';

    public const LIVE_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_TRIALING,
        self::STATUS_PAST_DUE,
    ];

    protected $fillable = [
        'specialist_id',
        'plan_id',
        'status',
        'billing_cycle',
        'trial_ends_at',
        'starts_at',
        'ends_at',
        'renews_at',
        'cancelled_at',
        'cancel_reason',
        'metadata',
        'is_over_limit',
        'is_grandfathered',
        'grandfathering_metadata',
    ];

    protected $casts = [
        'trial_ends_at'           => 'datetime',
        'starts_at'               => 'datetime',
        'ends_at'                 => 'datetime',
        'renews_at'               => 'datetime',
        'cancelled_at'            => 'datetime',
        'metadata'                => 'array',
        'is_over_limit'           => 'boolean',
        'is_grandfathered'        => 'boolean',
        'grandfathering_metadata' => 'array',
    ];

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeTrialing($query)
    {
        return $query->where('status', self::STATUS_TRIALING);
    }

    public function scopeLive($query)
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    public function scopeCanonical($query)
    {
        return $query->orderByRaw("
            CASE
                WHEN status = 'active' THEN 0
                WHEN status = 'trialing' THEN 1
                WHEN status = 'past_due' THEN 2
                ELSE 3
            END ASC
        ")->orderByDesc('created_at');
    }

    public function isActive(): bool
    {
        if ($this->status === self::STATUS_ACTIVE) {
            return $this->ends_at === null || $this->ends_at->isFuture();
        }

        if ($this->status === self::STATUS_TRIALING) {
            return $this->isTrialing();
        }

        return false;
    }

    public function isTrialing(): bool
    {
        return $this->status === self::STATUS_TRIALING
            && $this->trial_ends_at !== null
            && $this->trial_ends_at->isFuture();
    }

    public function isTrialExpired(): bool
    {
        return $this->status === self::STATUS_TRIALING
            && ($this->trial_ends_at === null || $this->trial_ends_at->isPast());
    }

    public function cancelled(): bool
    {
        return !is_null($this->cancelled_at) || $this->status === self::STATUS_CANCELLED;
    }
}
