<?php
/**
 * FW-3 — diagnose the "starter capability: NOT GRANTED" observation:
 * inspect the settled subscription's plan + its SPECIALIST_WORKSPACE entitlement.
 *
 * Usage: php scratch/fw3_cap_probe.php [specialistId]
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use App\Services\SpecialistCapabilityResolver;

$sid = $argv[1] ?? '14ea0e2e-be14-4af8-b056-2efcf809d9e6';
$admin = TenantBootstrap::connectionName();
echo "admin conn: {$admin}\nspecialist: {$sid}\n\n";

$subs = DB::connection($admin)->table('specialist_subscriptions')
    ->where('specialist_id', $sid)->orderByDesc('created_at')->get();

foreach ($subs as $s) {
    $plan = DB::connection($admin)->table('plans')->where('id', $s->plan_id)->first();
    echo "subscription {$s->id}\n";
    echo "  status   : {$s->status}\n";
    echo "  cycle    : " . ($s->billing_cycle ?? 'NULL') . "\n";
    echo "  starts   : " . ($s->starts_at ?? 'NULL') . "\n";
    echo "  ends_at  : " . ($s->ends_at ?? 'NULL') . "\n";
    echo "  plan_id  : {$s->plan_id}\n";
    echo "  plan     : " . ($plan ? "{$plan->slug} / {$plan->name} / type={$plan->provider_type} / active=" . ($plan->is_active ? '1' : '0') : 'MISSING') . "\n";

    if ($plan) {
        $ents = DB::connection($admin)->table('plan_entitlements')
            ->where('plan_id', $plan->id)->orderBy('resource_code')->get(['resource_code', 'limit', 'is_active']);
        echo "  entitlements (" . count($ents) . "):\n";
        foreach ($ents as $e) {
            echo "    {$e->resource_code} limit={$e->limit} active=" . ($e->is_active ? '1' : '0') . "\n";
        }
        $ws = DB::connection($admin)->table('plan_entitlements')
            ->where('plan_id', $plan->id)->where('resource_code', 'SPECIALIST_WORKSPACE')->first();
        echo "  SPECIALIST_WORKSPACE row: " . ($ws ? "limit={$ws->limit} active=" . ($ws->is_active ? '1' : '0') : 'NONE') . "\n";
    }
    echo "\n";
}

$modelRows = \App\Models\SpecialistSubscription::with('plan')
    ->where('specialist_id', $sid)->get();
echo "MODEL query rows: " . $modelRows->count() . "\n";
foreach ($modelRows as $m) {
    echo "  model {$m->id} status={$m->status} ends_at={$m->ends_at} isActive=" . ($m->isActive() ? 'true' : 'false')
        . " plan=" . ($m->plan ? $m->plan->slug : 'NULL') . "\n";
}
echo "model conn: " . (new \App\Models\SpecialistSubscription())->getConnectionName() . "\n";
echo "default conn: " . config('database.default') . "\n\n";

$cap = app(SpecialistCapabilityResolver::class)->allows($sid, 'SPECIALIST_WORKSPACE');
echo "resolver allows(SPECIALIST_WORKSPACE) [no ctx]: " . ($cap ? 'true' : 'false') . "\n";

// Now mirror the portal: set the transaction-local RLS context on the runtime
// connection (pgsql_tybuel), exactly as SetSpecialistDbContext does.
$runtime = 'pgsql_tybuel';
$prev = DB::getDefaultConnection();
DB::setDefaultConnection($runtime);
$conn = DB::connection($runtime);
$conn->beginTransaction();
$conn->statement("SELECT set_config('app.current_specialist_id', ?, true)", [$sid]);

$modelCtx = \App\Models\SpecialistSubscription::with('plan')->where('specialist_id', $sid)->get();
echo "MODEL query rows [with ctx]: " . $modelCtx->count() . "\n";
$capCtx = app(SpecialistCapabilityResolver::class)->allows($sid, 'SPECIALIST_WORKSPACE');
echo "resolver allows(SPECIALIST_WORKSPACE) [with ctx]: " . ($capCtx ? 'true' : 'false') . "\n";

$conn->rollBack();
DB::setDefaultConnection($prev);

$sum = app(SpecialistCapabilityResolver::class)->getCapabilitiesSummary($sid);
echo "summary.has_subscription: " . ($sum['has_subscription'] ? 'true' : 'false') . "\n";
echo "summary.plan: " . json_encode($sum['plan']) . "\n";
echo "summary.features.SPECIALIST_WORKSPACE: " . ($sum['features']['SPECIALIST_WORKSPACE'] ? 'true' : 'false') . "\n";
echo "=== done ===\n";
