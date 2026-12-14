<?php
/**
 * FW-3 — verify post-settlement Organization subscription state and identify the
 * null-provider path (the original TypeError trigger).
 *
 * Usage: php scratch/fw3_check_sub.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$a = TenantBootstrap::connectionName();

echo "=== subscriptions (org B2B) ===\n";
foreach (DB::connection($a)->table('subscriptions')->orderByDesc('created_at')->get() as $s) {
    $providers = DB::connection($a)->table('providers')->where('organization_id', $s->organization_id)->count();
    echo "  sub {$s->id} org={$s->organization_id} status={$s->status} plan="
        . DB::connection($a)->table('plans')->where('id', $s->plan_id)->value('slug')
        . " provider_id=" . ($s->provider_id ?? 'NULL')
        . " org_providers={$providers}\n";
}

echo "\n=== org 8e490ecd (salon001) providers ===\n";
foreach (DB::connection($a)->table('providers')->where('organization_id', '8e490ecd-13a4-45ae-8bcf-37ac3fe2b086')->get() as $p) {
    echo "  {$p->id}\n";
}

echo "\n=== new invoice INV-20261210-0001 ===\n";
$inv = DB::connection($a)->table('invoices')->where('invoice_number', 'INV-20261210-0001')->first();
if ($inv) {
    echo "  {$inv->id} status={$inv->status} sub={$inv->subscription_id} total={$inv->total}\n";
}
echo "\ndone\n";
