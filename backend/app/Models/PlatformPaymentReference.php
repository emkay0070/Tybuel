<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformPaymentReference extends Model
{
    use HasUuids;

    public const DOMAIN_ORGANIZATION = 'organization';
    public const DOMAIN_SPECIALIST   = 'specialist';

    public const STATE_PENDING_VERIFICATION = 'pending_verification';
    public const STATE_SETTLED              = 'settled';
    public const STATE_RELEASED             = 'released';

    protected $fillable = [
        'platform_payment_method_id',
        'method_category',
        'destination_snapshot',
        'normalized_reference',
        'billing_domain',
        'invoice_id',
        'payment_id',
        'claim_state',
        'settled_at',
    ];

    protected $casts = [
        'settled_at' => 'datetime',
    ];

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PlatformPaymentMethod::class, 'platform_payment_method_id');
    }
}
