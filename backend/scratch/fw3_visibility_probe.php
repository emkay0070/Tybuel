<?php
/**
 * FW-3 — confirm requirement #6 lifecycle artefacts for the settled invoice:
 *   payment status/history, invoice status, subscription, capability, and
 *   Platform Owner payment visibility (registry + audit log).
 *
 * Usage: php scratch/fw3_visibility_probe.php [invoiceId]
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$invoiceId = $argv[1] ?? '01a25f08-26a2-7081-bf55-cb68b42f89ad';
$admin = TenantBootstrap::connectionName();
echo "admin conn: {$admin}\ninvoice   : {$invoiceId}\n\n";

$inv = DB::connection($admin)->table('specialist_invoices')->where('id', $invoiceId)->first();
if (!$inv) { echo "invoice not found\n"; exit(1); }

echo "=== 1. INVOICE ===\n";
echo "number  : {$inv->invoice_number}\n";
echo "status  : {$inv->status}\n";
echo "total   : {$inv->total} {$inv->currency}\n";
echo "paid_at : " . ($inv->paid_at ?? 'NULL') . "\n\n";

echo "=== 2. PAYMENT HISTORY (specialist_invoice_payments) ===\n";
$pays = DB::connection($admin)->table('specialist_invoice_payments')
    ->where('specialist_invoice_id', $invoiceId)->orderByDesc('created_at')->get();
foreach ($pays as $p) {
    echo "  {$p->id}\n";
    echo "    status     : {$p->status}\n";
    echo "    gateway    : {$p->payment_gateway}\n";
    echo "    txn_id     : " . ($p->transaction_id ?? 'NULL') . "\n";
    echo "    ext_ref    : " . ($p->external_reference ?? 'NULL') . "\n";
    echo "    verified   : " . ($p->verified_amount ?? 'NULL') . " at " . ($p->verified_at ?? 'NULL') . "\n";
    echo "    processed  : " . ($p->processed_at ?? 'NULL') . "\n";
}
echo "\n";

echo "=== 3. SUBSCRIPTION ===\n";
$subs = DB::connection($admin)->table('specialist_subscriptions')
    ->where('specialist_id', $inv->specialist_id)->orderByDesc('created_at')->get();
foreach ($subs as $s) {
    $plan = DB::connection($admin)->table('plans')->where('id', $s->plan_id)->value('slug');
    echo "  {$s->id} status={$s->status} plan={$plan} ends_at=" . ($s->ends_at ?? 'NULL') . "\n";
}
echo "\n";

echo "=== 4. PLATFORM OWNER VISIBILITY — SETTLEMENT REGISTRY ===\n";
$refs = DB::connection($admin)->table('platform_payment_references')
    ->where('invoice_id', $invoiceId)->get();
foreach ($refs as $r) {
    echo "  domain={$r->billing_domain} state={$r->claim_state}\n";
    echo "    normalized : {$r->normalized_reference}\n";
    echo "    payment_id : {$r->payment_id}\n";
    echo "    settled_at : " . ($r->settled_at ?? 'NULL') . "\n";
}
echo "\n";

echo "=== 5. PLATFORM OWNER VISIBILITY — AUDIT LOG ===\n";
$logs = DB::connection($admin)->table('platform_payment_audit_logs')
    ->where('invoice_id', $invoiceId)->orderBy('created_at')->get();
foreach ($logs as $l) {
    echo "  [{$l->created_at}] {$l->action} (domain={$l->billing_domain})\n";
    echo "    " . json_encode($l->metadata) . "\n";
}
echo "\n=== done ===\n";
