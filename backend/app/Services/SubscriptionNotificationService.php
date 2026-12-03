<?php

namespace App\Services;

use App\Models\NotificationJob;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\SpecialistAccount;
use App\Models\Subscription;
use App\Models\SubscriptionNotificationLog;
use App\Models\User;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * SubscriptionNotificationService — Organization-scoped notifications for the
 * 30-day trial lifecycle.
 *
 * Three notifications are produced, all owned by the Organization (never a
 * Provider):
 *   1. trial_started        — the trial has been activated.
 *   2. trial_expiring_{7,3,1} — reminders before expiry.
 *   3. trial_expired        — the trial has ended.
 *
 * Reliability model (reuses existing infrastructure):
 *   • Delivery is the existing durable NotificationJob queue: recipients are
 *     resolved to email addresses and one email job is enqueued per recipient.
 *     Delivery success/failure/retry stays on NotificationJob (sent_at/attempts),
 *     drained by `notifications:process`. A notification is only marked sent
 *     after the mail provider reports success.
 *   • Idempotency is a durable per-(Organization, stage, recipient) marker in
 *     `subscription_notification_logs`, written atomically with the job, so
 *     repeated or concurrent sweeps can never enqueue the same stage twice.
 *
 * Security: recipients are always resolved from the subscription's own
 * Organization (owner + active owner/admin memberships) inside that
 * Organization's RLS context. No cross-Organization data is ever read or sent.
 */
class SubscriptionNotificationService
{
    public const TYPE_TRIAL_STARTED = 'trial_started';
    public const TYPE_TRIAL_EXPIRED = 'trial_expired';

    /** Reminder stages, in days remaining before expiry. */
    public const REMINDER_STAGES = [7, 3, 1];

    /** Related-type tag used to scope durable delivery jobs and retries. */
    public const RELATED_TYPE = 'subscription';

    public function __construct(
        private readonly NotificationService $notifications
    ) {}

    public function reminderType(int $stage): string
    {
        return "trial_expiring_{$stage}";
    }

    // -------------------------------------------------------------------------
    // A. Trial activation
    // -------------------------------------------------------------------------

    /**
     * Notify the Organization's owner/admin recipients that the trial started.
     *
     * Called only when a trial is actually created (never on an idempotent
     * `already_started` replay), and additionally guarded by the durable
     * idempotency marker so it can never double-send.
     *
     * @return int number of notifications queued (0 when already queued or no recipients)
     */
    public function notifyTrialStarted(Subscription $subscription): int
    {
        if ($subscription->status !== 'trialing' || $subscription->trial_ends_at === null) {
            return 0;
        }

        $organizationId = $subscription->organization_id;
        $recipients = $this->recipientsForOrganization($organizationId);

        if (empty($recipients)) {
            return 0;
        }

        $planName = $subscription->plan?->name ?? 'your selected plan';
        $startsAt = $subscription->starts_at ?? $subscription->created_at;
        $subject = 'Your Tybuel free trial has started';

        $message = "Hello,\n\n"
            . "Your 30-day free trial has been activated.\n\n"
            . "Plan: {$planName}\n"
            . 'Trial start: ' . $this->format($startsAt) . "\n"
            . 'Trial end: ' . $this->format($subscription->trial_ends_at) . "\n"
            . "Duration: 30 days\n\n"
            . "No payment details were required to start your trial, and you will not be charged automatically. "
            . "When your trial ends, a paid subscription will be required to keep using subscription-dependent features. "
            . "Your business data is preserved.\n\n"
            . "The Tybuel Team";

        $data = [
            'plan_name'       => $planName,
            'trial_days'      => SubscriptionService::TRIAL_DAYS,
            'trial_starts_at' => $startsAt?->toIso8601String(),
            'trial_ends_at'   => $subscription->trial_ends_at->toIso8601String(),
        ];

        $queued = 0;

        foreach ($recipients as $recipient) {
            if ($this->queueOnce($organizationId, $subscription->id, self::TYPE_TRIAL_STARTED, $recipient, $subject, $message, $data)) {
                $queued++;
            }
        }

        return $queued;
    }

    // -------------------------------------------------------------------------
    // B. Approaching expiry reminders
    // -------------------------------------------------------------------------

    /**
     * Queue any due trial-expiry reminders (7/3/1 days remaining).
     *
     * Discovery is cross-tenant (a scheduled, pre-tenant operation) and reads
     * the authoritative `trial_ends_at` instant. Each reminder stage fires only
     * while the remaining time falls in its band `(stage-1, stage]` days, using
     * second-level timestamp arithmetic so it is immune to timezone and
     * day-boundary off-by-one errors. Only subscriptions still `trialing` with a
     * future `trial_ends_at` are considered — paid, cancelled and already
     * expired subscriptions are never reminded.
     *
     * @return int number of notifications queued this run
     */
    public function sendDueReminders(): int
    {
        $now = Carbon::now();

        $candidates = Subscription::on(TenantBootstrap::connectionName())
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', $now)
            ->where('trial_ends_at', '<=', $now->copy()->addDays(max(self::REMINDER_STAGES)))
            ->get(['id', 'organization_id', 'plan_id', 'trial_ends_at']);

        $queued = 0;

        foreach ($candidates as $candidate) {
            $remainingDays = ($candidate->trial_ends_at->getTimestamp() - $now->getTimestamp()) / 86400;

            foreach (self::REMINDER_STAGES as $stage) {
                if ($remainingDays > ($stage - 1) && $remainingDays <= $stage) {
                    $queued += $this->queueReminder($candidate, $stage);
                }
            }
        }

        return $queued;
    }

    private function queueReminder(Subscription $subscription, int $stage): int
    {
        $organizationId = $subscription->organization_id;
        $recipients = $this->recipientsForOrganization($organizationId);

        if (empty($recipients)) {
            return 0;
        }

        $endsOn = $this->format($subscription->trial_ends_at);
        $unit = $stage === 1 ? 'day' : 'days';
        $subject = "Your Tybuel free trial ends in {$stage} {$unit}";

        $message = "Hello,\n\n"
            . "Your Tybuel free trial ends in {$stage} {$unit}, on {$endsOn}.\n\n"
            . "To keep using subscription-dependent features without interruption, a paid subscription will be required "
            . "after your trial ends. Online payment is not available yet — our team will help you continue.\n\n"
            . "Your business data is preserved.\n\n"
            . "The Tybuel Team";

        $data = [
            'days_remaining' => $stage,
            'trial_ends_at'  => $subscription->trial_ends_at->toIso8601String(),
        ];

        $type = $this->reminderType($stage);
        $queued = 0;

        foreach ($recipients as $recipient) {
            if ($this->queueOnce($organizationId, $subscription->id, $type, $recipient, $subject, $message, $data)) {
                $queued++;
            }
        }

        return $queued;
    }

    // -------------------------------------------------------------------------
    // C. Trial expiry
    // -------------------------------------------------------------------------

    /**
     * Queue expiry notifications for trials that have actually expired.
     *
     * A trial is considered expired only from the authoritative subscription
     * state (`status = expired` with a `trial_ends_at`), never from a client
     * countdown. Cancelled and paid subscriptions are excluded. The durable
     * idempotency marker guarantees each Organization is notified at most once.
     *
     * @return int number of notifications queued this run
     */
    public function notifyExpiredTrials(): int
    {
        $connection = TenantBootstrap::connectionName();

        // Exclude subscriptions whose expiry notification has already been
        // queued. A correlated NOT EXISTS is used deliberately: a NOT IN against
        // a nullable `subscription_id` would evaluate to UNKNOWN for every row
        // as soon as a single NULL is present, silently suppressing all
        // notifications.
        $candidates = Subscription::on($connection)
            ->where('status', 'expired')
            ->whereNotNull('trial_ends_at')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('subscription_notification_logs')
                    ->whereColumn('subscription_notification_logs.subscription_id', 'subscriptions.id')
                    ->where('subscription_notification_logs.notification_type', self::TYPE_TRIAL_EXPIRED);
            })
            ->get(['id', 'organization_id', 'plan_id', 'trial_ends_at']);

        $queued = 0;

        foreach ($candidates as $candidate) {
            $queued += $this->queueExpiry($candidate);
        }

        return $queued;
    }

    private function queueExpiry(Subscription $subscription): int
    {
        $organizationId = $subscription->organization_id;
        $recipients = $this->recipientsForOrganization($organizationId);

        if (empty($recipients)) {
            return 0;
        }

        $endedOn = $this->format($subscription->trial_ends_at);
        $subject = 'Your Tybuel free trial has ended';

        $message = "Hello,\n\n"
            . "Your Tybuel free trial ended on {$endedOn}.\n\n"
            . "Subscription-dependent features now require a paid subscription. Your business data has been preserved "
            . "and nothing has been deleted.\n\n"
            . "Online payment is not available yet. To continue on a paid plan, please contact Tybuel support and we "
            . "will arrange your subscription.\n\n"
            . "No payment has been taken and no paid subscription has been activated.\n\n"
            . "The Tybuel Team";

        $data = [
            'trial_ends_at' => $subscription->trial_ends_at->toIso8601String(),
        ];

        $queued = 0;

        foreach ($recipients as $recipient) {
            if ($this->queueOnce($organizationId, $subscription->id, self::TYPE_TRIAL_EXPIRED, $recipient, $subject, $message, $data)) {
                $queued++;
            }
        }

        return $queued;
    }

    // -------------------------------------------------------------------------
    // Retry
    // -------------------------------------------------------------------------

    /**
     * Re-queue subscription notifications whose delivery failed, reusing the
     * existing durable rows. Bounded by the NotificationJob::failed() scope
     * (attempts < 3), so a job is never retried forever, and — because the
     * failed row is reused rather than a new one created — a retry can never
     * produce a duplicate *successful* notification.
     *
     * @return int number of jobs re-queued
     */
    public function retryFailedSubscriptionNotifications(): int
    {
        return NotificationJob::query()
            ->failed()
            ->where('related_type', self::RELATED_TYPE)
            ->update(['status' => 'pending', 'error_message' => null]);
    }

    // -------------------------------------------------------------------------
    // Recipients
    // -------------------------------------------------------------------------

    /**
     * Resolve the Organization's notification recipients: the designated owner
     * (User or SpecialistAccount) plus every active owner/admin membership.
     * Ordinary members/staff are deliberately excluded.
     *
     * Runs inside the Organization's RLS context so only that Organization's
     * governance data is ever read.
     *
     * @return array<int, string> unique email addresses
     */
    public function recipientsForOrganization(string $organizationId): array
    {
        $resolve = function () use ($organizationId): array {
            $organization = Organization::query()->find($organizationId);

            if (!$organization) {
                return [];
            }

            $emails = [];

            if ($organization->owner_user_id) {
                $this->pushEmail($emails, User::query()->whereKey($organization->owner_user_id)->value('email'));
            }

            if ($organization->owner_specialist_account_id) {
                $this->pushEmail(
                    $emails,
                    SpecialistAccount::query()->whereKey($organization->owner_specialist_account_id)->value('email')
                );
            }

            $memberships = OrganizationMembership::query()
                ->where('organization_id', $organizationId)
                ->whereIn('role', [OrganizationMembership::ROLE_OWNER, OrganizationMembership::ROLE_ADMIN])
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->get();

            foreach ($memberships as $membership) {
                if ($membership->user_id) {
                    $this->pushEmail($emails, User::query()->whereKey($membership->user_id)->value('email'));
                } elseif ($membership->specialist_account_id) {
                    $this->pushEmail(
                        $emails,
                        SpecialistAccount::query()->whereKey($membership->specialist_account_id)->value('email')
                    );
                }
            }

            return array_values(array_unique($emails));
        };

        // Already inside this Organization's context (e.g. an HTTP request
        // wrapped by SetOrganizationDatabaseContext)? Query directly.
        if (RlsContext::current() === $organizationId) {
            return $resolve();
        }

        // Pre-tenant sweeps have no context: open one for this Organization.
        return RlsContext::run($organizationId, $resolve);
    }

    private function pushEmail(array &$emails, ?string $email): void
    {
        if (is_string($email) && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emails[] = $email;
        }
    }

    // -------------------------------------------------------------------------
    // Idempotent queueing
    // -------------------------------------------------------------------------

    /**
     * Queue an email notification at most once per (Organization, stage,
     * recipient).
     *
     * The idempotency marker and the NotificationJob are written in one
     * transaction, so the decision is atomic. The UNIQUE constraint on the
     * marker makes concurrent workers safe: the loser of the race is a no-op.
     *
     * @return bool true when this call queued the notification
     */
    private function queueOnce(
        string $organizationId,
        ?string $subscriptionId,
        string $type,
        string $recipient,
        string $subject,
        string $message,
        array $data
    ): bool {
        if ($this->alreadyQueued($organizationId, $type, $recipient)) {
            return false;
        }

        try {
            DB::transaction(function () use ($organizationId, $subscriptionId, $type, $recipient, $subject, $message, $data) {
                $log = SubscriptionNotificationLog::create([
                    'organization_id'   => $organizationId,
                    'subscription_id'   => $subscriptionId,
                    'notification_type' => $type,
                    'recipient'         => $recipient,
                ]);

                $job = $this->notifications->queueEmail(
                    $recipient,
                    $subject,
                    $message,
                    $data,
                    self::RELATED_TYPE,
                    $subscriptionId,
                );

                $log->update(['notification_job_id' => $job->id]);
            });
        } catch (QueryException $e) {
            // A concurrent worker queued this exact notification first.
            if ($this->isUniqueViolation($e)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    private function alreadyQueued(string $organizationId, string $type, string $recipient): bool
    {
        return SubscriptionNotificationLog::query()
            ->where('organization_id', $organizationId)
            ->where('notification_type', $type)
            ->where('recipient', $recipient)
            ->exists();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '23505'
            || str_contains($e->getMessage(), 'subscription_notification_logs_unique');
    }

    private function format(?Carbon $moment): string
    {
        return $moment ? $moment->format('M j, Y') : 'n/a';
    }
}
