<?php

namespace App\Console\Commands;

use App\Services\SubscriptionNotificationService;
use Illuminate\Console\Command;

/**
 * Queue trial-lifecycle & renewal-lifecycle notifications for Organizations and Specialists.
 *
 * Every stage is guarded by durable idempotency markers (`subscription_notification_logs`
 * and `notification_jobs.idempotency_key`), so repeated or concurrent sweeps never double-enqueue.
 */
class SendTrialNotifications extends Command
{
    protected $signature = 'subscriptions:send-trial-notifications';

    protected $description = 'Queue Organization and Specialist trial and renewal lifecycle notifications';

    public function handle(SubscriptionNotificationService $notifications): int
    {
        $reminders = $notifications->sendDueReminders() + $notifications->sendDueSpecialistTrialReminders();
        $expired = $notifications->notifyExpiredTrials() + $notifications->notifyExpiredSpecialistTrials();
        $renewals = $notifications->notifyApproachingRenewals();
        $retried = $notifications->retryFailedSubscriptionNotifications();

        $this->info("Queued {$reminders} trial reminder(s), {$expired} expiry notification(s), {$renewals} renewal reminder(s); re-queued {$retried} failed job(s).");

        return self::SUCCESS;
    }
}
