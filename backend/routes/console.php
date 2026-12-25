<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use App\Jobs\ProcessSubscriptionRenewals;

// Schedule trending score refresh daily at midnight
Schedule::command('trending:refresh')->daily();

// Process subscription renewals every hour
Schedule::job(new ProcessSubscriptionRenewals)->hourly();

// Expire trials whose 30-day window has closed. Idempotent and safe to run
// repeatedly; entitlements are revoked server-side by CapabilityResolver.
Schedule::command('subscriptions:expire-trials')->hourly()->name('subscriptions.expire-trials')->withoutOverlapping();

// Expire unpaid paid periods (`ends_at <= now()`) across Organizations and Specialists.
Schedule::command('subscriptions:expire-subscriptions')->hourly()->name('subscriptions.expire-subscriptions')->withoutOverlapping();

// Retire self-serve checkouts left unpaid past the grace window. Idempotent and
// concurrency-safe; only pending_payment rows are affected and nothing is deleted.
Schedule::command('subscriptions:prune-abandoned-checkouts')->hourly()->name('subscriptions.prune-abandoned-checkouts')->withoutOverlapping();

// Queue Organization-scoped trial lifecycle notifications: 7/3/1-day reminders
// and the expiry notification. Idempotent (durable per-Organization markers)
// and safe to run repeatedly or concurrently.
Schedule::command('subscriptions:send-trial-notifications')->hourly()->name('subscriptions.trial-notifications')->withoutOverlapping();

// Drain the durable notification job queue (queued reminder/expiry emails and
// all other transactional email). Existing command — previously unscheduled.
Schedule::command('notifications:process')->everyMinute()->name('notifications.process')->withoutOverlapping();

// Sweep eligible pending settlements for automated payouts
Schedule::job(new \App\Jobs\ProcessScheduledPayouts)->hourly();

// Reconcile payouts stuck in processing state
Schedule::job(new \App\Jobs\ReconcileProcessingPayouts)->hourly();

// Auto-approve pending bookings that have passed the configured threshold.
// Runs every 15 minutes — auto-approval windows are in hours, not seconds.
Schedule::call(function () {
    app(\App\Services\BookingService::class)->processAutoApprovals();
})->everyFifteenMinutes()->name('booking.auto-approval')->withoutOverlapping();

// Process booking operational time states based on scheduled appointment time.
// Runs every minute for precise time-state tracking.
Schedule::command('bookings:process-time-states')->everyMinute()->name('booking.time-states')->withoutOverlapping();

// Mark bookings as no-show when grace period has elapsed without a session started.
// Server-side replacement for frontend-poll-dependent detection.
//
// REG-01: re-enabled after the business-timezone / future-appointment
// corrections landed in MarkNoShows. Eligibility is now resolved on the
// authoritative business clock (a future appointment can never qualify), so
// the automated run is safe to resume.
Schedule::command('bookings:mark-no-shows')->everyMinute()->name('booking.mark-no-shows')->withoutOverlapping();

// Expire pending payment requests that have passed their expiry time.
// Runs every minute to promptly release booking holds when payments expire.
Schedule::command('payments:expire-pending')->everyMinute()->name('payments.expire-pending')->withoutOverlapping();

