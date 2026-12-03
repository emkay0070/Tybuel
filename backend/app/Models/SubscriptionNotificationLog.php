<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SubscriptionNotificationLog — the durable idempotency marker for
 * Organization-scoped subscription/trial lifecycle notifications.
 *
 * A row means "this notification stage has already been queued for this
 * recipient". It is written atomically with the NotificationJob it guards and
 * must never be deleted, so repeated or concurrent scheduler runs cannot
 * enqueue the same reminder twice.
 *
 * It is NOT a delivery record: delivery status, attempts and retries live on
 * NotificationJob.
 */
class SubscriptionNotificationLog extends Model
{
    use HasUuids;

    protected $table = 'subscription_notification_logs';

    protected $fillable = [
        'organization_id',
        'subscription_id',
        'notification_type',
        'recipient',
        'notification_job_id',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function notificationJob(): BelongsTo
    {
        return $this->belongsTo(NotificationJob::class);
    }
}
