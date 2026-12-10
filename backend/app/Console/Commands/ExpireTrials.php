<?php

namespace App\Console\Commands;

use App\Services\SpecialistSubscriptionService;
use App\Services\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Expire Organization and Specialist trials whose window has closed.
 *
 * Idempotent: only subscriptions still in `trialing` with an elapsed
 * `trial_ends_at` are transitioned, leaving active paid subscriptions untouched.
 */
class ExpireTrials extends Command
{
    protected $signature = 'subscriptions:expire-trials';

    protected $description = 'Transition trialing Organization and Specialist subscriptions whose trial window has ended to the expired state';

    public function handle(
        SubscriptionService $subscriptions,
        SpecialistSubscriptionService $specialistSubscriptions
    ): int {
        $expired = $subscriptions->expireDueTrials() + $specialistSubscriptions->expireDueTrials();

        $this->info("Expired {$expired} trial subscription(s).");

        return self::SUCCESS;
    }
}
