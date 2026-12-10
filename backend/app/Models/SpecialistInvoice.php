<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SpecialistInvoice extends Model
{
    use HasUuids;

    public const PURPOSE_INITIAL_PAID     = 'initial_paid';
    public const PURPOSE_TRIAL_CONVERSION = 'trial_conversion';
    public const PURPOSE_UPGRADE          = 'upgrade';
    public const PURPOSE_RENEWAL          = 'renewal';
    public const PURPOSE_CYCLE_CHANGE     = 'cycle_change';
    public const PURPOSE_REACTIVATION     = 'reactivation';

    public const STATUS_AWAITING_PAYMENT     = 'awaiting_payment';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_PAID                 = 'paid';
    public const STATUS_REJECTED             = 'rejected';
    public const STATUS_CANCELLED            = 'cancelled';
    public const STATUS_EXPIRED              = 'expired';

    protected $fillable = [
        'specialist_id',
        'specialist_subscription_id',
        'plan_id',
        'invoice_number',
        'billing_purpose',
        'billing_cycle',
        'status',
        'currency',
        'subtotal',
        'tax',
        'discount',
        'total',
        'period_starts_at',
        'period_ends_at',
        'expires_at',
        'paid_at',
        'metadata',
    ];

    protected $casts = [
        'subtotal'         => 'decimal:2',
        'tax'              => 'decimal:2',
        'discount'         => 'decimal:2',
        'total'            => 'decimal:2',
        'period_starts_at' => 'datetime',
        'period_ends_at'   => 'datetime',
        'expires_at'       => 'datetime',
        'paid_at'          => 'datetime',
        'metadata'         => 'array',
    ];

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    public function specialistSubscription(): BelongsTo
    {
        return $this->belongsTo(SpecialistSubscription::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SpecialistInvoicePayment::class);
    }

    public function isSettled(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isPayable(): bool
    {
        if (!in_array($this->status, [self::STATUS_AWAITING_PAYMENT, self::STATUS_PENDING_VERIFICATION, self::STATUS_REJECTED], true)) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
