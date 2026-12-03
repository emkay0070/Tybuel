<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\MembershipController;
use App\Models\NotificationJob;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\SubscriptionNotificationLog;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SubscriptionNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * M6 — Organization-scoped trial lifecycle notifications.
 *
 * Covers trial activation, 7/3/1-day expiry reminders, expiry notification,
 * idempotency across repeated scheduler runs, recipient isolation, retry of
 * failed delivery, and timezone/boundary handling. Delivery uses the existing
 * durable NotificationJob queue; idempotency uses the durable
 * subscription_notification_logs marker.
 */
class TrialNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['name' => 'Salon', 'is_active' => true, 'is_independent' => false, 'is_owner_managed' => false]
        );
    }

    private function plan(): Plan
    {
        return Plan::create([
            'name'          => 'Trial Notification Plan',
            'slug'          => 'trial-notification-' . uniqid(),
            'monthly_price' => 50000,
            'is_active'     => true,
        ]);
    }

    private function organization(): Organization
    {
        return Organization::factory()->create();
    }

    private function subscription(Organization $org, Plan $plan, array $attributes): Subscription
    {
        return Subscription::create(array_merge([
            'organization_id' => $org->id,
            'plan_id'         => $plan->id,
            'status'          => 'trialing',
            'billing_cycle'   => 'monthly',
            'starts_at'       => Carbon::now()->subDays(30),
        ], $attributes));
    }

    private function trialing(Organization $org, Plan $plan, Carbon $endsAt): Subscription
    {
        return $this->subscription($org, $plan, [
            'status'        => 'trialing',
            'trial_ends_at' => $endsAt,
            'ends_at'       => $endsAt,
        ]);
    }

    private function request(string $providerId, string $method = 'GET', array $payload = []): Request
    {
        $request = Request::create('/api/v1/membership', $method, $payload);
        $request->attributes->set('provider_id', $providerId);

        return $request;
    }

    private function controller(): MembershipController
    {
        return app(MembershipController::class);
    }

    private function service(): SubscriptionNotificationService
    {
        return app(SubscriptionNotificationService::class);
    }

    // ── 1. Trial activation ──────────────────────────────────────────────────

    public function test_trial_activation_notifies_the_organization_owner(): void
    {
        $org = $this->organization();
        $owner = User::find($org->owner_user_id);
        $provider = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $response = $this->controller()->startTrial(
            $this->request($provider->id, 'POST', ['plan_id' => $plan->id])
        );
        $this->assertSame(201, $response->getStatusCode());

        $subscription = Subscription::where('organization_id', $org->id)->sole();

        $job = NotificationJob::where('related_type', SubscriptionNotificationService::RELATED_TYPE)->sole();
        $this->assertSame('email', $job->type);
        $this->assertSame($owner->email, $job->recipient);
        $this->assertSame('pending', $job->status);
        $this->assertNull($job->sent_at);
        $this->assertSame($subscription->id, $job->related_id);

        // Message communicates the plan, the window and the no-payment promise.
        $this->assertStringContainsString('started', strtolower($job->subject));
        $this->assertStringContainsString($plan->name, $job->message);
        $this->assertStringContainsString('30 days', $job->message);
        $this->assertStringContainsString('No payment details', $job->message);
        $this->assertSame(30, $job->data['trial_days']);

        $this->assertDatabaseHas('subscription_notification_logs', [
            'organization_id'   => $org->id,
            'notification_type' => SubscriptionNotificationService::TYPE_TRIAL_STARTED,
            'recipient'         => $owner->email,
        ]);
    }

    // ── 2. No duplicate activation on idempotent replay ──────────────────────

    public function test_idempotent_trial_replay_does_not_duplicate_the_activation_notification(): void
    {
        $org = $this->organization();
        $provider = Provider::factory()->forOrganization($org)->create();
        $plan = $this->plan();

        $this->controller()->startTrial($this->request($provider->id, 'POST', ['plan_id' => $plan->id]));

        $second = $this->controller()->startTrial(
            $this->request($provider->id, 'POST', ['plan_id' => $plan->id])
        );
        $this->assertSame(200, $second->getStatusCode());
        $this->assertTrue($second->getData(true)['already_started']);

        $this->assertSame(1, NotificationJob::where('related_type', SubscriptionNotificationService::RELATED_TYPE)->count());
        $this->assertSame(1, SubscriptionNotificationLog::where('notification_type', SubscriptionNotificationService::TYPE_TRIAL_STARTED)->count());
    }

    // ── 3-5. Reminders ───────────────────────────────────────────────────────

    public function test_seven_day_reminder_is_queued(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $subscription = $this->trialing($org, $plan, Carbon::now()->addDays(7)->subMinute());

        $queued = $this->service()->sendDueReminders();

        $this->assertSame(1, $queued);
        $job = NotificationJob::where('related_id', $subscription->id)->sole();
        $this->assertStringContainsString('7 days', $job->subject);
        $this->assertDatabaseHas('subscription_notification_logs', [
            'subscription_id'   => $subscription->id,
            'notification_type' => 'trial_expiring_7',
        ]);
    }

    public function test_three_day_reminder_is_queued(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $subscription = $this->trialing($org, $plan, Carbon::now()->addDays(3)->subMinute());

        $queued = $this->service()->sendDueReminders();

        $this->assertSame(1, $queued);
        $job = NotificationJob::where('related_id', $subscription->id)->sole();
        $this->assertStringContainsString('3 days', $job->subject);
        $this->assertDatabaseHas('subscription_notification_logs', [
            'subscription_id'   => $subscription->id,
            'notification_type' => 'trial_expiring_3',
        ]);
    }

    public function test_one_day_reminder_is_queued(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $subscription = $this->trialing($org, $plan, Carbon::now()->addDay()->subMinute());

        $queued = $this->service()->sendDueReminders();

        $this->assertSame(1, $queued);
        $job = NotificationJob::where('related_id', $subscription->id)->sole();
        $this->assertStringContainsString('1 day', $job->subject);
        $this->assertDatabaseHas('subscription_notification_logs', [
            'subscription_id'   => $subscription->id,
            'notification_type' => 'trial_expiring_1',
        ]);
    }

    // ── 6. No duplicate reminder on repeated scheduler execution ──────────────

    public function test_repeated_scheduler_runs_do_not_duplicate_reminders(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $subscription = $this->trialing($org, $plan, Carbon::now()->addDays(7)->subMinute());

        $this->artisan('subscriptions:send-trial-notifications')->assertExitCode(0);
        $this->artisan('subscriptions:send-trial-notifications')->assertExitCode(0);

        $this->assertSame(1, NotificationJob::where('related_id', $subscription->id)->count());
        $this->assertSame(1, SubscriptionNotificationLog::where('subscription_id', $subscription->id)->count());
    }

    // ── 7. Expiry notification ───────────────────────────────────────────────

    public function test_expired_trial_queues_an_expiry_notification(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $subscription = $this->subscription($org, $plan, [
            'status'        => 'expired',
            'trial_ends_at' => Carbon::now()->subDay(),
            'ends_at'       => Carbon::now()->subDay(),
        ]);

        $queued = $this->service()->notifyExpiredTrials();
        $this->assertSame(1, $queued);

        $job = NotificationJob::where('related_id', $subscription->id)->sole();
        $this->assertStringContainsString('ended', strtolower($job->subject));
        $this->assertStringContainsString('paid subscription', $job->message);
        $this->assertStringContainsString('preserved', $job->message);
        $this->assertStringContainsString('Online payment is not available', $job->message);
        // Must never imply a payment was taken or a paid plan activated.
        $this->assertStringContainsString('No payment has been taken', $job->message);

        $this->assertDatabaseHas('subscription_notification_logs', [
            'subscription_id'   => $subscription->id,
            'notification_type' => SubscriptionNotificationService::TYPE_TRIAL_EXPIRED,
        ]);

        // Idempotent: a second sweep queues nothing further.
        $this->assertSame(0, $this->service()->notifyExpiredTrials());
        $this->assertSame(1, NotificationJob::where('related_id', $subscription->id)->count());
    }

    // ── 8. No notification for paid subscriptions ────────────────────────────

    public function test_paid_subscriptions_receive_no_trial_notifications(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $this->subscription($org, $plan, [
            'status'        => 'active',
            'trial_ends_at' => null,
            'ends_at'       => null,
        ]);

        $this->assertSame(0, $this->service()->sendDueReminders());
        $this->assertSame(0, $this->service()->notifyExpiredTrials());
        $this->assertSame(0, NotificationJob::where('related_type', SubscriptionNotificationService::RELATED_TYPE)->count());
    }

    // ── 9. No notification for cancelled/inactive subscriptions ──────────────

    public function test_cancelled_and_lapsed_subscriptions_receive_no_notifications(): void
    {
        $plan = $this->plan();

        // Cancelled subscription with a past trial end.
        $this->subscription($this->organization(), $plan, [
            'status'        => 'cancelled',
            'cancelled_at'  => Carbon::now(),
            'trial_ends_at' => Carbon::now()->subDay(),
            'ends_at'       => Carbon::now()->subDay(),
        ]);

        // Lapsed (past trial_ends_at) but not yet swept: never reminded.
        $this->trialing($this->organization(), $plan, Carbon::now()->subHour());

        $this->assertSame(0, $this->service()->sendDueReminders());
        $this->assertSame(0, $this->service()->notifyExpiredTrials());
        $this->assertSame(0, NotificationJob::where('related_type', SubscriptionNotificationService::RELATED_TYPE)->count());
    }

    // ── 10. Organization recipient isolation ─────────────────────────────────

    public function test_recipients_are_isolated_per_organization(): void
    {
        $plan = $this->plan();
        $orgA = $this->organization();
        $orgB = $this->organization();

        $ownerA = User::find($orgA->owner_user_id);
        $ownerB = User::find($orgB->owner_user_id);
        $this->assertNotSame($ownerA->email, $ownerB->email);

        // An active admin belongs to A only; an ordinary member must be ignored.
        $adminUser = User::factory()->create();
        OrganizationMembership::create([
            'organization_id' => $orgA->id,
            'user_id'         => $adminUser->id,
            'role'            => OrganizationMembership::ROLE_ADMIN,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $memberUser = User::factory()->create();
        OrganizationMembership::create([
            'organization_id' => $orgA->id,
            'user_id'         => $memberUser->id,
            'role'            => OrganizationMembership::ROLE_MEMBER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $subA = $this->trialing($orgA, $plan, Carbon::now()->addDays(7)->subMinute());
        $subB = $this->trialing($orgB, $plan, Carbon::now()->addDays(7)->subMinute());

        $this->service()->sendDueReminders();

        // Owner + admin of A, and the owner of B only.
        $this->assertTrue(NotificationJob::where('related_id', $subA->id)->where('recipient', $ownerA->email)->exists());
        $this->assertTrue(NotificationJob::where('related_id', $subA->id)->where('recipient', $adminUser->email)->exists());
        $this->assertTrue(NotificationJob::where('related_id', $subB->id)->where('recipient', $ownerB->email)->exists());

        // Ordinary member is never notified.
        $this->assertFalse(NotificationJob::where('recipient', $memberUser->email)->exists());

        // No cross-organization leakage.
        $this->assertFalse(NotificationJob::where('related_id', $subB->id)->where('recipient', $ownerA->email)->exists());
        $this->assertFalse(NotificationJob::where('related_id', $subB->id)->where('recipient', $adminUser->email)->exists());
        $this->assertFalse(NotificationJob::where('related_id', $subA->id)->where('recipient', $ownerB->email)->exists());

        $this->assertSame(3, NotificationJob::where('related_type', SubscriptionNotificationService::RELATED_TYPE)->count());
    }

    // ── 11. Retry / failure behaviour ────────────────────────────────────────

    public function test_failed_delivery_is_retryable_without_duplicating_success(): void
    {
        $org = $this->organization();
        $plan = $this->plan();
        $subscription = $this->trialing($org, $plan, Carbon::now()->addDays(7)->subMinute());

        $this->service()->sendDueReminders();
        $job = NotificationJob::where('related_id', $subscription->id)->sole();

        // Simulate a delivery failure.
        $job->markAsFailed('SMTP timeout');
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame(1, $job->fresh()->attempts);

        // A retry re-queues the existing row — never a new one.
        $this->assertSame(1, $this->service()->retryFailedSubscriptionNotifications());
        $this->assertSame('pending', $job->fresh()->status);
        $this->assertSame(1, NotificationJob::where('related_id', $subscription->id)->count());
        $this->assertSame(1, SubscriptionNotificationLog::where('subscription_id', $subscription->id)->count());

        // Delivery is only marked sent once the provider reports success.
        $results = app(NotificationService::class)->processPendingJobs();
        $this->assertSame(1, $results['sent']);
        $this->assertSame('sent', $job->fresh()->status);
        $this->assertNotNull($job->fresh()->sent_at);

        // Exhausted jobs (attempts >= 3) are never retried again.
        $job->fresh()->update(['status' => 'failed', 'attempts' => 3]);
        $this->assertSame(0, $this->service()->retryFailedSubscriptionNotifications());
    }

    // ── 12. Timezone and trial-end boundary handling ─────────────────────────

    public function test_reminder_band_is_anchored_to_the_trial_timestamp_not_local_date(): void
    {
        $plan = $this->plan();
        $originalTz = config('app.timezone');

        // The same relative window is exercised under several local timezones.
        // Because the band decision is computed from the authoritative
        // trial_ends_at instant (second-level arithmetic), it must not depend on
        // the local calendar date — a naive day-difference implementation would
        // drift by one near day boundaries.
        try {
            foreach (['UTC', 'Pacific/Kiritimati', 'America/Anchorage', 'Asia/Shanghai'] as $tz) {
                config(['app.timezone' => $tz]);
                date_default_timezone_set($tz);

                // ~6 days 23 hours remaining → inside the 7-day band (6, 7].
                $inBand = $this->trialing($this->organization(), $plan, Carbon::now()->addDays(7)->subHour());
                // ~7 days 6 hours remaining → above the band, no reminder.
                $above = $this->trialing($this->organization(), $plan, Carbon::now()->addDays(7)->addHours(6));
                // ~5 days 12 hours remaining → inside no band at all.
                $gap = $this->trialing($this->organization(), $plan, Carbon::now()->addDays(6)->subHours(12));
                // Already lapsed (still trialing) → excluded entirely.
                $lapsed = $this->trialing($this->organization(), $plan, Carbon::now()->subMinute());

                $this->service()->sendDueReminders();

                $this->assertTrue(
                    SubscriptionNotificationLog::where('subscription_id', $inBand->id)
                        ->where('notification_type', 'trial_expiring_7')->exists(),
                    "7-day reminder should fire for a trial ending in ~6.96 days under {$tz}"
                );
                $this->assertFalse(
                    SubscriptionNotificationLog::where('subscription_id', $above->id)->exists(),
                    "No reminder should fire above the 7-day band under {$tz}"
                );
                $this->assertFalse(
                    SubscriptionNotificationLog::where('subscription_id', $gap->id)->exists(),
                    "No reminder should fire between bands under {$tz}"
                );
                $this->assertFalse(
                    SubscriptionNotificationLog::where('subscription_id', $lapsed->id)->exists(),
                    "No reminder should fire for a lapsed trial under {$tz}"
                );
            }
        } finally {
            config(['app.timezone' => $originalTz]);
            date_default_timezone_set($originalTz);
        }
    }
}
