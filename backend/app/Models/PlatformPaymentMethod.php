<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class PlatformPaymentMethod extends Model
{
    use HasUuids;

    public const CATEGORY_MTN_MOMO     = 'mtn_momo';
    public const CATEGORY_AIRTEL_MONEY = 'airtel_money';
    public const CATEGORY_BANK_DEPOSIT = 'bank_deposit';
    public const CATEGORY_OTHER_MANUAL = 'other_manual';

    public const MANUAL_CATEGORIES = [
        self::CATEGORY_MTN_MOMO,
        self::CATEGORY_AIRTEL_MONEY,
        self::CATEGORY_BANK_DEPOSIT,
        self::CATEGORY_OTHER_MANUAL,
    ];

    protected $fillable = [
        'name',
        'type',
        'method_category',
        'verification_mode',
        'currency',
        'recipient_name',
        'destination',
        'instructions',
        'is_active',
        'details',
        'credentials',
        'description',
        'sort_order',
    ];

    protected $casts = [
        'is_active'   => 'boolean',
        'details'     => 'encrypted:array',
        'credentials' => 'encrypted:array',
        'sort_order'  => 'integer',
    ];

    protected $hidden = [
        'credentials',
        'details', // Hide encrypted administrative details from API responses
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeByType($query, string $type)
    {
        return $query->where('type', $type);
    }

    public function scopeManual($query)
    {
        return $query->where('verification_mode', 'manual');
    }

    public function scopeConfiguredManual($query)
    {
        return $query->where('verification_mode', 'manual')
            ->where('is_active', true)
            ->whereNotNull('recipient_name')
            ->where('recipient_name', '!=', '')
            ->whereNotNull('destination')
            ->where('destination', '!=', '');
    }

    public function scopeAutomatic($query)
    {
        return $query->where('verification_mode', 'automatic');
    }

    public function scopeWebhook($query)
    {
        return $query->where('verification_mode', 'webhook');
    }

    public function isConfiguredManualDestination(): bool
    {
        return $this->verification_mode === 'manual'
            && $this->is_active === true
            && trim((string) $this->recipient_name) !== ''
            && trim((string) $this->destination) !== '';
    }

    /**
     * Customer-safe representation for manual deposit instructions.
     */
    public function toCustomerArray(): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'type'            => $this->type,
            'method_category' => $this->method_category,
            'currency'        => $this->currency ?? 'UGX',
            'recipient_name'  => $this->recipient_name,
            'destination'     => $this->destination,
            'instructions'    => $this->instructions,
            'description'     => $this->description,
            'sort_order'      => $this->sort_order,
        ];
    }
}
