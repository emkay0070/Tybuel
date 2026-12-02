<?php

namespace App\Console\Commands;

use App\Services\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Expire trials whose window has closed.
 *
 * Idempotent: only subscriptions still in the `trialing` state with an elapsed
 * `trial_ends_at` are transitioned, so repeated scheduler runs cannot process
 * the same subscription twice. Business data and subscription history are never
 * touched.
 */
class ExpireTrials extends Command
{
    protected $signature = 'subscriptions:expire-trials';

    protected $description = 'Transition trialing subscriptions whose trial window has ended to the expired state';

    public function handle(SubscriptionService $subscriptions): int
    {
        $expired = $subscriptions->expireDueTrials();

        $this->info("Expired {$expired} trial subscription(s).");

        return self::SUCCESS;
    }
}
