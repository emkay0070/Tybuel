<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Plan extends Model
{
    use HasUuids;

    protected $fillable = [
        'provider_type',
        'name',
        'slug',
        'description',
        'monthly_price',
        'yearly_price',
        'currency',
        'features',
        'staff_limit',
        'branches_limit',
        'storage_limit_gb',
        'support_level',
        'is_active',
        'sort_order',
    ];

    protected $attributes = [
        'currency' => 'UGX',
    ];

    protected $casts = [
        'features' => 'array',
        'monthly_price' => 'decimal:2',
        'yearly_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(PlanEntitlement::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('monthly_price');
    }

    public function scopeForProvider($query, string $providerType)
    {
        return $query->where('provider_type', $providerType);
    }
}
