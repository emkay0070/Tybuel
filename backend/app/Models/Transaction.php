<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'provider_id',
        'booking_id',
        'customer_id',
        'payment_method_id',
        'payment_account_id',
        'type',
        'status',
        'gross_amount',
        'gateway_fee',
        'platform_fee',
        'tax_amount',
        'net_amount',
        'currency',
        'notes',
        'metadata',
        'provider_reference',
        'internal_reference',
        'paid_at',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'metadata' => 'array',
        'gross_amount' => 'decimal:2',
        'gateway_fee' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
    ];

    /** Booking attribution takes precedence over the scope captured for a counter sale. */
    public function scopeAtLocation($query, ?string $locationId)
    {
        if (!$locationId) return $query;
        return $query->where(fn ($q) => $q
            ->whereHas('booking', fn ($b) => $b->whereColumn('bookings.provider_id', 'transactions.provider_id')
                ->where('location_id', $locationId))
            ->orWhere(fn ($sale) => $sale->whereNull('booking_id')->where('metadata->location_id', $locationId)));
    }

    public function provider()
    {
        return $this->belongsTo(Provider::class);
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class);
    }
}
