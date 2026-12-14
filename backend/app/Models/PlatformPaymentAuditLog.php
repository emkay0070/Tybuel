<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformPaymentAuditLog extends Model
{
    use HasUuids;

    public const ACTION_METHOD_CREATED           = 'payment_method_created';
    public const ACTION_METHOD_UPDATED           = 'payment_method_updated';
    public const ACTION_METHOD_STATUS_CHANGED    = 'payment_method_status_changed';
    public const ACTION_PAYMENT_VERIFIED         = 'payment_verified';
    public const ACTION_PAYMENT_REJECTED         = 'payment_rejected';
    public const ACTION_PAYMENT_RESOLUTION_REQ   = 'payment_resolution_required';
    public const ACTION_PAYMENT_RESOLUTION_RECORDED = 'payment_resolution_recorded';
    public const ACTION_INVOICE_SETTLED          = 'invoice_settled';
    public const ACTION_SUBSCRIPTION_ACTIVATED   = 'subscription_activated';
    public const ACTION_GATEWAY_INITIALIZED      = 'gateway_payment_initialized';
    public const ACTION_GATEWAY_VERIFIED         = 'gateway_payment_verified';
    public const ACTION_GATEWAY_FAILED           = 'gateway_payment_failed';

    protected $fillable = [
        'actor_user_id',
        'action',
        'billing_domain',
        'subject_type',
        'subject_id',
        'invoice_id',
        'payment_id',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
