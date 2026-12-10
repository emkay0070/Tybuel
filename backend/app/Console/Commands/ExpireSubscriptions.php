<?php

namespace App\Console\Commands;

use App\Services\SpecialistSubscriptionService;
use App\Services\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Expire paid Organization and Specialist subscriptions whose paid period
 * (`ends_at`) closed without verified renewal payment, applying any scheduled
 * lower package cleanly onto the expired row so unpaid reactivation cannot
 * retain the higher tier.
 */
class ExpireSubscriptions extends Command
{
    protected $signature = 'subscriptions:expire-subscriptions';

    protected $description = 'Transition active Organization and Specialist subscriptions whose paid period has ended without renewal to expired';

    public function handle(
        SubscriptionService $subscriptions,
        SpecialistSubscriptionService $specialistSubscriptions
    ): int {
        $downgrades = $subscriptions->applyDuePaidDowngrades();
        $expired = $subscriptions->expireDueSubscriptions() + $specialistSubscriptions->expireDueSubscriptions();

        $this->info("Applied {$downgrades} due downgrade(s) and expired {$expired} unpaid paid subscription(s).");

        return self::SUCCESS;
    }
}
