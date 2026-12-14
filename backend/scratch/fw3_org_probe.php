<?php
/**
 * FW-3 — inspect Organization + plan state so we can produce a clean, actual
 * Organization Sandbox settlement (requirement #1) and channel checks (#2).
 *
 * Usage: php scratch/fw3_org_probe.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$a = TenantBootstrap::connectionName();
echo "admin conn: {$a}\n\n";

echo "=== ORGANIZATIONS ===\n";
foreach (DB::connection($a)->table('organizations')->orderBy('created_at')->get() as $o) {
    echo "  {$o->id} name=" . ($o->name ?? '?') . " type=" . ($o->provider_type ?? ($o->type ?? '?')) . "\n";
}

echo "\n=== SUBSCRIPTIONS (org B2B) ===\n";
foreach (DB::connection($a)->table('subscriptions')->orderByDesc('created_at')->get() as $s) {
    $plan = DB::connection($a)->table('plans')->where('id', $s->plan_id)->value('slug');
    echo "  {$s->id} org={$s->organization_id} plan={$plan} status={$s->status} cycle={$s->billing_cycle} ends_at=" . ($s->ends_at ?? 'NULL') . "\n";
}

echo "\n=== ACTIVE PLANS ===\n";
foreach (DB::connection($a)->table('plans')->where('is_active', true)->orderBy('provider_type')->get() as $p) {
    echo "  {$p->id} {$p->slug} type={$p->provider_type} monthly={$p->monthly_price} yearly={$p->yearly_price}\n";
}

echo "\n=== GATEWAY PAYMENT METHODS / CHANNELS ===\n";
if (DB::connection($a)->getSchemaBuilder()->hasTable('platform_payment_methods')) {
    foreach (DB::connection($a)->table('platform_payment_methods')->get() as $m) {
        echo "  {$m->id} type={$m->type} cat=" . ($m->method_category ?? '?') . " mode=" . ($m->verification_mode ?? '?')
            . " cur=" . ($m->currency ?? '?') . " active=" . ($m->is_active ?? '?') . "\n";
    }
}

echo "\n=== org invoices (all) ===\n";
foreach (DB::connection($a)->table('invoices')->orderByDesc('created_at')->limit(10)->get() as $r) {
    echo "  {$r->id} #{$r->invoice_number} status={$r->status} sub={$r->subscription_id} total={$r->total}\n";
}

echo "\ndone\n";
