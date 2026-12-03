<?php

namespace App\Console\Commands;

use App\Services\SubscriptionNotificationService;
use Illuminate\Console\Command;

/**
 * Queue trial-lifecycle notifications for every Organization.
 *
 * A single, safe-to-repeat sweep that:
 *   1. queues 7/3/1-day reminders for trials approaching expiry,
 *   2. queues the expiry notification for trials that have actually ended,
 *   3. re-queues delivery that previously failed (bounded, retryable).
 *
 * Every stage is guarded by a durable per-(Organization, stage, recipient)
 * marker written atomically with the delivery job, so repeated or concurrent
 * scheduler runs can never enqueue the same notification twice.
 */
class SendTrialNotifications extends Command
{
    protected $signature = 'subscriptions:send-trial-notifications';

    protected $description = 'Queue Organization-scoped trial activation reminders and expiry notifications';

    public function handle(SubscriptionNotificationService $notifications): int
    {
        $reminders = $notifications->sendDueReminders();
        $expired = $notifications->notifyExpiredTrials();
        $retried = $notifications->retryFailedSubscriptionNotifications();

        $this->info("Queued {$reminders} trial reminder(s), {$expired} expiry notification(s); re-queued {$retried} failed job(s).");

        return self::SUCCESS;
    }
}
