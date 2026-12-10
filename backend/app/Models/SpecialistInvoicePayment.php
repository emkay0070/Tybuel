<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SpecialistInvoicePayment extends Model
{
    use HasUuids;

    public const STATUS_AWAITING_PAYMENT     = 'awaiting_payment';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_VERIFIED             = 'verified';
    public const STATUS_REJECTED             = 'rejected';
    public const STATUS_CANCELLED            = 'cancelled';
    public const STATUS_EXPIRED              = 'expired';
    /** Gateway charge attempt reported failed/cancelled/expired by Flutterwave. */
    public const STATUS_FAILED               = 'failed';

    protected $fillable = [
        'specialist_invoice_id',
        'specialist_id',
        'platform_payment_method_id',
        'payment_gateway',
        'status',
        'expected_amount',
        'currency',
        'payment_method_name_snapshot',
        'method_category_snapshot',
        'recipient_name_snapshot',
        'destination_snapshot',
        'payer_name',
        'payer_contact',
        'external_reference',
        'transaction_id',
        'payment_method',
        'proof_reference',
        'customer_notes',
        'submitted_at',
        'verified_amount',
        'verified_at',
        'processed_at',
        'verified_by',
        'verification_notes',
        'rejection_reason',
        'resolution_status',
        'resolution_reason',
        'metadata',
        'gateway_response',
    ];

    protected $casts = [
        'expected_amount' => 'decimal:2',
        'verified_amount' => 'decimal:2',
        'submitted_at'    => 'datetime',
        'verified_at'     => 'datetime',
        'processed_at'    => 'datetime',
        'metadata'        => 'array',
        'gateway_response'=> 'array',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SpecialistInvoice::class, 'specialist_invoice_id');
    }

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PlatformPaymentMethod::class, 'platform_payment_method_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
