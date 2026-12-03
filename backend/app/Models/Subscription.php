<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Subscription extends Model
{
    use HasUuids;

    /**
     * Statuses that represent a live (canonical) subscription.
     *
     * At most one subscription per Organization may be in one of these states
     * at any time — enforced by the `subscriptions_organization_live_unique`
     * partial index. Terminal statuses (cancelled, expired, abandoned) are
     * historical and may accumulate freely, so billing history is preserved.
     */
    public const LIVE_STATUSES = ['trialing', 'active', 'past_due'];

    /**
     * A self-serve checkout that has been started but not yet paid.
     *
     * Deliberately NOT in LIVE_STATUSES: an unpaid checkout is not a live
     * subscription. It grants no entitlements (CapabilityResolver), does not
     * occupy the one-live slot (subscriptions_organization_live_unique), and
     * blocks neither a retry nor the one-time free trial. Only a server-verified
     * payment transitions it to a paid status — InvoiceService::markAsPaid() →
     * SubscriptionService::activateSubscription().
     */
    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    /**
     * A `pending_payment` checkout that was never paid within the grace window
     * and has been retired by the abandon sweep.
     *
     * Terminal and historical like cancelled/expired: it is not live, grants no
     * entitlements, and is excluded from trial-expiry notifications (that sweep
     * targets `expired` rows with a non-null `trial_ends_at`). It exists purely
     * to free the checkout from the "awaiting payment" state without deleting
     * any billing history — the invoice and subscription rows are preserved.
     */
    public const STATUS_ABANDONED = 'abandoned';

    protected $fillable = [
        'organization_id',
        'provider_id',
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
        'trial_ends_at' => 'datetime',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'renews_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'metadata' => 'array',
        'is_over_limit' => 'boolean',
        'is_grandfathered' => 'boolean',
        'grandfathering_metadata' => 'array',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * A Provider that represents this subscription's Organization for the
     * operational records that are still provider-keyed (payment methods,
     * notifications, invoices). The Organization owns the subscription; this
     * only supplies a representative Provider id for those records.
     */
    public function representativeProviderId(): ?string
    {
        if ($this->provider_id) {
            return $this->provider_id;
        }

        return $this->organization?->providers()->orderBy('created_at')->value('id');
    }

    public function salon()
    {
        return $this->hasOneThrough(Salon::class, Provider::class, 'id', 'provider_id', 'provider_id', 'id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function billingEvents(): HasMany
    {
        return $this->hasMany(BillingEvent::class);
    }

    public function usage(): HasMany
    {
        return $this->hasMany(Usage::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeTrialing($query)
    {
        return $query->where('status', 'trialing');
    }

    /**
     * Restrict to live (canonical) subscriptions: trialing, active, past_due.
     */
    public function scopeLive($query)
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    /**
     * Deterministic canonical ordering for an Organization's subscriptions.
     *
     * Checkout-only statuses (`pending_payment`, `abandoned`) are excluded
     * entirely: an unpaid or retired checkout must never be reported as the
     * Organization's subscription, nor influence its reported plan or state.
     * Among the remaining (legitimate) rows — live rows first, then the most
     * recently created historical row. The partial unique index guarantees there
     * is never more than one live row to begin with.
     */
    public function scopeCanonical($query)
    {
        $query->whereNotIn('status', [self::STATUS_PENDING_PAYMENT, self::STATUS_ABANDONED]);

        $placeholders = implode(',', array_fill(0, count(self::LIVE_STATUSES), '?'));

        return $query
            ->orderByRaw("CASE WHEN status IN ({$placeholders}) THEN 0 ELSE 1 END", self::LIVE_STATUSES)
            ->orderByDesc('created_at');
    }

    /**
     * Whether the subscription currently grants access.
     *
     * The `active` status always grants access. A `trialing` subscription grants
     * access only while its trial window is open, keeping status reporting
     * consistent with the time-aware entitlement gate (CapabilityResolver) and
     * with the expiry sweep — a lapsed-but-not-yet-swept trial is never reported
     * as active.
     */
    public function isActive(): bool
    {
        return $this->status === 'active' || $this->isTrialing();
    }

    public function isTrialing(): bool
    {
        return $this->status === 'trialing' && $this->trial_ends_at?->isFuture();
    }

    public function onTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    public function cancelled(): bool
    {
        return !is_null($this->cancelled_at);
    }

    public function onGracePeriod(): bool
    {
        return $this->cancelled() && $this->ends_at && $this->ends_at->isFuture();
    }
}
