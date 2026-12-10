<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class InvoicePayment extends Model
{
    use HasUuids;

    public const STATUS_AWAITING_PAYMENT     = 'pending';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_VERIFIED             = 'completed';
    public const STATUS_REJECTED             = 'rejected';
    public const STATUS_FAILED               = 'failed';
    public const STATUS_CANCELLED            = 'cancelled';

    protected $fillable = [
        'invoice_id',
        'platform_payment_method_id',
        'status',
        'currency',
        'amount',
        'payment_method',
        'payment_method_name_snapshot',
        'method_category_snapshot',
        'recipient_name_snapshot',
        'destination_snapshot',
        'payer_name',
        'payer_contact',
        'payment_gateway',
        'transaction_id',
        'external_reference',
        'proof_reference',
        'customer_notes',
        'submitted_at',
        'verified_amount',
        'verified_at',
        'verified_by',
        'verification_notes',
        'rejection_reason',
        'resolution_status',
        'resolution_reason',
        'processed_at',
        'gateway_response',
        'metadata',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'verified_amount'  => 'decimal:2',
        'submitted_at'     => 'datetime',
        'verified_at'      => 'datetime',
        'processed_at'     => 'datetime',
        'gateway_response' => 'array',
        'metadata'         => 'array',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PlatformPaymentMethod::class, 'platform_payment_method_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', self::STATUS_VERIFIED);
    }

    public function scopePending($query)
    {
        return $query->whereIn('status', [self::STATUS_AWAITING_PAYMENT, self::STATUS_PENDING_VERIFICATION]);
    }

    public function scopeFailed($query)
    {
        return $query->whereIn('status', [self::STATUS_FAILED, self::STATUS_REJECTED]);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    public function isPending(): bool
    {
        return in_array($this->status, [self::STATUS_AWAITING_PAYMENT, self::STATUS_PENDING_VERIFICATION], true);
    }

    public function isFailed(): bool
    {
        return in_array($this->status, [self::STATUS_FAILED, self::STATUS_REJECTED], true);
    }
}
