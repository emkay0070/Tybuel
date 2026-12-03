<?php

namespace App\Console\Commands;

use App\Services\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Retire abandoned self-serve checkouts.
 *
 * A `pending_payment` subscription is a checkout awaiting a gateway payment.
 * Those left unpaid past the grace window are transitioned to the terminal
 * `abandoned` status so they no longer linger as "awaiting payment".
 *
 * Idempotent and concurrency-safe: only rows still in `pending_payment` whose
 * age exceeds the grace window are considered, and the transition re-checks the
 * status under a row lock, so repeated or concurrent runs are no-ops. Paid,
 * trialing and genuinely overdue subscriptions are never touched, and no
 * business data or billing history is ever deleted.
 */
class PruneAbandonedCheckouts extends Command
{
    protected $signature = 'subscriptions:prune-abandoned-checkouts';

    protected $description = 'Retire pending_payment checkouts that were never paid within the grace window';

    public function handle(SubscriptionService $subscriptions): int
    {
        $abandoned = $subscriptions->expireAbandonedCheckouts();

        $this->info("Retired {$abandoned} abandoned checkout(s).");

        return self::SUCCESS;
    }
}
