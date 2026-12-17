<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\NotificationJob;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\SpecialistInvoice;
use App\Models\SpecialistInvoicePayment;
use App\Models\SpecialistSubscription;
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
            || str_contains($e->getMessage(), 'subscription_notification_logs_unique')
            || str_contains($e->getMessage(), 'notification_jobs_idempotency_key_unique');
    }

    private function format(?Carbon $moment): string
    {
        return $moment ? $moment->format('M j, Y') : 'n/a';
    }

    // -------------------------------------------------------------------------
    // D. Commercial manual-deposit & renewal lifecycle notifications (MD-4)
    // -------------------------------------------------------------------------

    /**
     * Queue email at most once per idempotency key on the given connection.
     * Executes inside the caller's transaction (with savepoint guard on 23505)
     * so failed/rolled-back transactions never leak notifications.
     */
    public function queueBillingEmailOnce(
        string $idempotencyKey,
        string $recipient,
        string $subject,
        string $message,
        array $data = [],
        string $relatedType = self::RELATED_TYPE,
        ?string $relatedId = null,
        ?string $connection = null
    ): bool {
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $conn = $connection ?? DB::getDefaultConnection();

        if (NotificationJob::on($conn)->where('idempotency_key', $idempotencyKey)->exists()) {
            return false;
        }

        try {
            DB::connection($conn)->transaction(function () use (
                $conn,
                $idempotencyKey,
                $recipient,
                $subject,
                $message,
                $data,
                $relatedType,
                $relatedId
            ): void {
                NotificationJob::on($conn)->create([
                    'type'            => 'email',
                    'recipient'       => $recipient,
                    'subject'         => $subject,
                    'message'         => $message,
                    'data'            => $data,
                    'status'          => 'pending',
                    'related_type'    => $relatedType,
                    'related_id'      => $relatedId,
                    'idempotency_key' => $idempotencyKey,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    public function recipientsForSpecialist(string $specialistId, ?string $connection = null): array
    {
        $conn = $connection ?? DB::getDefaultConnection();
        $emails = [];

        $specialist = Specialist::on($conn)->find($specialistId);
        $this->pushEmail($emails, $specialist?->email);

        $accountEmails = SpecialistAccount::on($conn)
            ->where('specialist_id', $specialistId)
            ->pluck('email');

        foreach ($accountEmails as $email) {
            $this->pushEmail($emails, $email);
        }

        return array_values(array_unique($emails));
    }

    public function notifySpecialistTrialStarted(SpecialistSubscription $subscription, ?string $connection = null): int
    {
        if ($subscription->status !== SpecialistSubscription::STATUS_TRIALING || !$subscription->trial_ends_at) {
            return 0;
        }

        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $this->recipientsForSpecialist($subscription->specialist_id, $conn);
        if (empty($recipients)) {
            return 0;
        }

        $planName = $subscription->plan?->name ?? 'Specialist Starter';
        $subject = 'Your Tybuel Specialist free trial has started';
        $message = "Hello,\n\n"
            . "Your 30-day Specialist free trial on {$planName} is now active.\n"
            . 'Trial ends: ' . $this->format($subscription->trial_ends_at) . "\n\n"
            . "No card was required. To continue uninterrupted after your trial, choose a plan in Plans & Billing and submit a manual deposit.\n\n"
            . "The Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "spec_trial_started:{$subscription->id}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['trial_ends_at' => $subscription->trial_ends_at->toIso8601String()],
                'specialist_subscription',
                $subscription->id,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function sendDueSpecialistTrialReminders(): int
    {
        $conn = TenantBootstrap::connectionName();
        $now = Carbon::now();

        $candidates = SpecialistSubscription::on($conn)
            ->where('status', SpecialistSubscription::STATUS_TRIALING)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', $now)
            ->where('trial_ends_at', '<=', $now->copy()->addDays(max(self::REMINDER_STAGES)))
            ->get();

        $queued = 0;
        foreach ($candidates as $sub) {
            $remainingDays = ($sub->trial_ends_at->getTimestamp() - $now->getTimestamp()) / 86400;
            foreach (self::REMINDER_STAGES as $stage) {
                if ($remainingDays > ($stage - 1) && $remainingDays <= $stage) {
                    $unit = $stage === 1 ? 'day' : 'days';
                    $subject = "Your Tybuel Specialist trial ends in {$stage} {$unit}";
                    $message = "Hello,\n\nYour Tybuel Specialist free trial ends in {$stage} {$unit} (on " . $this->format($sub->trial_ends_at) . ").\n\nComplete a manual deposit in Plans & Billing to continue without losing access.\n\nThe Tybuel Team";
                    foreach ($this->recipientsForSpecialist($sub->specialist_id, $conn) as $recipient) {
                        if ($this->queueBillingEmailOnce(
                            "spec_trial_expiring_{$stage}:{$sub->id}:{$recipient}",
                            $recipient,
                            $subject,
                            $message,
                            ['days_remaining' => $stage, 'trial_ends_at' => $sub->trial_ends_at->toIso8601String()],
                            'specialist_subscription',
                            $sub->id,
                            $conn
                        )) {
                            $queued++;
                        }
                    }
                }
            }
        }

        return $queued;
    }

    public function notifyExpiredSpecialistTrials(): int
    {
        $conn = TenantBootstrap::connectionName();
        $candidates = SpecialistSubscription::on($conn)
            ->where('status', SpecialistSubscription::STATUS_EXPIRED)
            ->whereNotNull('trial_ends_at')
            ->get();

        $queued = 0;
        foreach ($candidates as $sub) {
            $queued += $this->notifySpecialistTrialExpired($sub, $conn);
        }

        return $queued;
    }

    public function notifySpecialistTrialExpired(SpecialistSubscription $sub, ?string $connection = null): int
    {
        $conn = $connection ?? DB::getDefaultConnection();
        $subject = 'Your Tybuel Specialist free trial has ended';
        $message = "Hello,\n\nYour 30-day Tybuel Specialist free trial ended on " . $this->format($sub->trial_ends_at) . ".\n\nPaid workspace features are paused until you submit and verify a manual deposit for Starter or Pro.\n\nThe Tybuel Team";
        $queued = 0;

        foreach ($this->recipientsForSpecialist($sub->specialist_id, $conn) as $recipient) {
            if ($this->queueBillingEmailOnce(
                "spec_trial_expired:{$sub->id}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['trial_ends_at' => $sub->trial_ends_at?->toIso8601String()],
                'specialist_subscription',
                $sub->id,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyOrganizationRenewalRequired(Subscription $subscription, Invoice $invoice, ?string $connection = null): int
    {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $this->recipientsForOrganization($subscription->organization_id);
        $planName = Plan::on($conn)->find($invoice->metadata['target_plan_id'] ?? $subscription->plan_id)?->name ?? 'Subscription';
        $amountLabel = ($invoice->currency ?? 'UGX') . ' ' . number_format((float) $invoice->total, 0);
        $subject = "Subscription renewal payment required ({$invoice->invoice_number})";
        $message = "Hello,\n\nYour organization subscription renewal invoice {$invoice->invoice_number} for {$planName} ({$amountLabel}) is ready.\n\nSubmit your manual deposit reference in Billing & Membership to keep your subscription active.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "org_renewal_required:{$invoice->id}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number],
                self::RELATED_TYPE,
                $subscription->id,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifySpecialistRenewalRequired(SpecialistSubscription $subscription, SpecialistInvoice $invoice, ?string $connection = null): int
    {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $this->recipientsForSpecialist($subscription->specialist_id, $conn);
        $planName = $invoice->plan?->name ?? Plan::on($conn)->find($invoice->plan_id)?->name ?? 'Specialist Plan';
        $amountLabel = ($invoice->currency ?? 'UGX') . ' ' . number_format((float) $invoice->total, 0);
        $subject = "Specialist subscription renewal payment required ({$invoice->invoice_number})";
        $message = "Hello,\n\nYour Specialist renewal invoice {$invoice->invoice_number} for {$planName} ({$amountLabel}) is ready.\n\nSubmit your manual deposit reference in Plans & Billing to continue uninterrupted.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "spec_renewal_required:{$invoice->id}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number],
                'specialist_subscription',
                $subscription->id,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyOrganizationSubscriptionExpired(Subscription $subscription, ?string $connection = null): int
    {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $this->recipientsForOrganization($subscription->organization_id);
        $endedKey = $subscription->ends_at?->toIso8601String() ?? 'none';
        $subject = 'Your Tybuel organization subscription has expired';
        $message = "Hello,\n\nYour Tybuel organization subscription expired on " . $this->format($subscription->ends_at) . ".\n\nPaid capabilities are paused while your data remains preserved. Submit a manual deposit in Billing & Membership to reactivate.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "org_sub_expired:{$subscription->id}:{$endedKey}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['ends_at' => $subscription->ends_at?->toIso8601String()],
                self::RELATED_TYPE,
                $subscription->id,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifySpecialistSubscriptionExpired(SpecialistSubscription $subscription, ?string $connection = null): int
    {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $this->recipientsForSpecialist($subscription->specialist_id, $conn);
        $endedKey = $subscription->ends_at?->toIso8601String() ?? 'none';
        $subject = 'Your Tybuel Specialist subscription has expired';
        $message = "Hello,\n\nYour Tybuel Specialist subscription expired on " . $this->format($subscription->ends_at) . ".\n\nPaid workspace features are paused while your profile and data remain preserved. Reactivate anytime in Plans & Billing.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "spec_sub_expired:{$subscription->id}:{$endedKey}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['ends_at' => $subscription->ends_at?->toIso8601String()],
                'specialist_subscription',
                $subscription->id,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyPaymentSubmitted(
        string $domain,
        string $ownerId,
        string $paymentId,
        string $invoiceNumber,
        float $amount,
        string $currency,
        string $reference,
        ?string $connection = null
    ): int {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $domain === 'specialist'
            ? $this->recipientsForSpecialist($ownerId, $conn)
            : $this->recipientsForOrganization($ownerId);

        $amountLabel = strtoupper($currency) . ' ' . number_format($amount, 0);
        $subject = "Manual deposit submitted for {$invoiceNumber}";
        $message = "Hello,\n\nWe received your manual deposit submission ({$amountLabel}, Ref: {$reference}) for invoice {$invoiceNumber}.\n\nYour subscription entitlements remain unchanged until a TYBUEL administrator verifies received funds.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "billing_payment_submitted:{$domain}:{$paymentId}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['invoice_number' => $invoiceNumber, 'reference' => $reference, 'domain' => $domain],
                'manual_payment',
                $paymentId,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyPaymentRejected(
        string $domain,
        string $ownerId,
        string $paymentId,
        string $invoiceNumber,
        string $reason,
        ?string $connection = null
    ): int {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $domain === 'specialist'
            ? $this->recipientsForSpecialist($ownerId, $conn)
            : $this->recipientsForOrganization($ownerId);

        $subject = "Manual deposit rejected for {$invoiceNumber}";
        $message = "Hello,\n\nYour manual deposit submission for invoice {$invoiceNumber} was not approved.\n\nReason: {$reason}\n\nYour existing subscription remains unchanged. Review the payment instructions and submit a valid transaction reference to retry.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "billing_payment_rejected:{$domain}:{$paymentId}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['invoice_number' => $invoiceNumber, 'reason' => $reason, 'domain' => $domain],
                'manual_payment',
                $paymentId,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyPaymentRequiresManualResolution(
        string $domain,
        string $ownerId,
        string $paymentId,
        string $invoiceNumber,
        string $reason,
        ?string $connection = null
    ): int {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $domain === 'specialist'
            ? $this->recipientsForSpecialist($ownerId, $conn)
            : $this->recipientsForOrganization($ownerId);

        $subject = "Payment received — pending activation review ({$invoiceNumber})";
        $message = "Hello,\n\nYour deposit for invoice {$invoiceNumber} has been verified as received, but your subscription state changed while the payment was pending review.\n\nNote: {$reason}\n\nA TYBUEL administrator is completing final activation review so no duplicate change occurs.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "billing_manual_resolution:{$domain}:{$paymentId}:{$recipient}",
                $recipient,
                $subject,
                $message,
                ['invoice_number' => $invoiceNumber, 'reason' => $reason, 'domain' => $domain],
                'manual_payment',
                $paymentId,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyPaymentVerifiedAndActivated(
        string $domain,
        string $ownerId,
        string $paymentId,
        string $invoiceId,
        string $invoiceNumber,
        string $planName,
        string $billingCycle,
        bool $downgradeApplied = false,
        ?string $connection = null
    ): int {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $domain === 'specialist'
            ? $this->recipientsForSpecialist($ownerId, $conn)
            : $this->recipientsForOrganization($ownerId);

        $subject = $downgradeApplied
            ? "Subscription renewed onto scheduled {$planName} plan ({$invoiceNumber})"
            : "Payment verified — {$planName} subscription active ({$invoiceNumber})";
        $bodyIntro = $downgradeApplied
            ? "Your payment for invoice {$invoiceNumber} has been verified and your scheduled downgrade to {$planName} ({$billingCycle}) is now active."
            : "Your payment for invoice {$invoiceNumber} has been verified and your {$planName} ({$billingCycle}) subscription is now active.";
        $message = "Hello,\n\n{$bodyIntro}\n\nYour updated workspace entitlements are available immediately.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "billing_payment_verified:{$domain}:{$paymentId}:{$recipient}",
                $recipient,
                $subject,
                $message,
                [
                    'invoice_id'         => $invoiceId,
                    'invoice_number'     => $invoiceNumber,
                    'plan_name'          => $planName,
                    'billing_cycle'      => $billingCycle,
                    'downgrade_applied'  => $downgradeApplied,
                    'domain'             => $domain,
                ],
                'manual_payment',
                $paymentId,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Payment verified for an add-on purchase (manual deposit approved by the
     * Platform Owner). Deliberately does NOT claim a subscription activation —
     * add-on settlements only grant purchased capacity.
     */
    public function notifyAddOnPaymentVerified(
        string $ownerId,
        string $paymentId,
        string $invoiceId,
        string $invoiceNumber,
        string $productName,
        ?string $connection = null
    ): int {
        $conn = $connection ?? DB::getDefaultConnection();
        $recipients = $this->recipientsForOrganization($ownerId);

        $subject = "Payment verified — {$productName} activated ({$invoiceNumber})";
        $bodyIntro = "Your payment for invoice {$invoiceNumber} has been verified and {$productName} has been added to your workspace.";
        $message = "Hello,\n\n{$bodyIntro}\n\nYour updated capacity is available immediately.\n\nThe Tybuel Team";

        $queued = 0;
        foreach ($recipients as $recipient) {
            if ($this->queueBillingEmailOnce(
                "billing_addon_verified:organization:{$paymentId}:{$recipient}",
                $recipient,
                $subject,
                $message,
                [
                    'invoice_id'     => $invoiceId,
                    'invoice_number' => $invoiceNumber,
                    'product_name'   => $productName,
                    'domain'         => 'organization',
                ],
                'manual_payment',
                $paymentId,
                $conn
            )) {
                $queued++;
            }
        }

        return $queued;
    }

    public function notifyApproachingRenewals(): int
    {
        $conn = TenantBootstrap::connectionName();
        $now = Carbon::now();
        $windowEnd = $now->copy()->addDays(3);
        $queued = 0;

        $orgSubs = Subscription::on($conn)
            ->with('plan')
            ->where('status', 'active')
            ->whereNotNull('renews_at')
            ->where('renews_at', '>', $now)
            ->where('renews_at', '<=', $windowEnd)
            ->get();

        foreach ($orgSubs as $sub) {
            $renewDate = $this->format($sub->renews_at);
            $cycleKey = $sub->renews_at->format('Y-m-d');
            $subject = "Upcoming subscription renewal on {$renewDate}";
            $message = "Hello,\n\nYour Tybuel organization subscription renews on {$renewDate}. Visit Billing & Membership to prepare your manual deposit in advance.\n\nThe Tybuel Team";
            foreach ($this->recipientsForOrganization($sub->organization_id) as $recipient) {
                if ($this->queueBillingEmailOnce(
                    "org_renewal_approaching:{$sub->id}:{$cycleKey}:{$recipient}",
                    $recipient,
                    $subject,
                    $message,
                    ['renews_at' => $sub->renews_at->toIso8601String()],
                    self::RELATED_TYPE,
                    $sub->id,
                    $conn
                )) {
                    $queued++;
                }
            }
        }

        $specSubs = SpecialistSubscription::on($conn)
            ->with('plan')
            ->where('status', SpecialistSubscription::STATUS_ACTIVE)
            ->whereNotNull('renews_at')
            ->where('renews_at', '>', $now)
            ->where('renews_at', '<=', $windowEnd)
            ->get();

        foreach ($specSubs as $sub) {
            $renewDate = $this->format($sub->renews_at);
            $cycleKey = $sub->renews_at->format('Y-m-d');
            $subject = "Upcoming Specialist subscription renewal on {$renewDate}";
            $message = "Hello,\n\nYour Tybuel Specialist subscription renews on {$renewDate}. Visit Plans & Billing to prepare your manual deposit in advance.\n\nThe Tybuel Team";
            foreach ($this->recipientsForSpecialist($sub->specialist_id, $conn) as $recipient) {
                if ($this->queueBillingEmailOnce(
                    "spec_renewal_approaching:{$sub->id}:{$cycleKey}:{$recipient}",
                    $recipient,
                    $subject,
                    $message,
                    ['renews_at' => $sub->renews_at->toIso8601String()],
                    'specialist_subscription',
                    $sub->id,
                    $conn
                )) {
                    $queued++;
                }
            }
        }

        return $queued;
    }
}
