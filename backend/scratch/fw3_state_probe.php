<?php
/**
 * FW-3 — enumerate Sandbox payment artefacts across all domains so we can
 * identify what already exists (reuse) vs. what still must be produced.
 *
 * Usage: php scratch/fw3_state_probe.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$c = TenantBootstrap::connectionName();
echo "conn: {$c}\n\n";

$has = fn (string $t) => DB::connection($c)->getSchemaBuilder()->hasTable($t);

// ---- Organization (B2B subscription) domain ----
echo "=== ORGANIZATION invoices (invoices) ===\n";
if ($has('invoices')) {
    $rows = DB::connection($c)->table('invoices')->orderByDesc('created_at')->limit(20)->get();
    foreach ($rows as $r) {
        echo "  {$r->id} #{$r->invoice_number} status={$r->status} total={$r->total} {$r->currency} paid_at=" . ($r->paid_at ?? 'NULL') . "\n";
        echo "    meta=" . substr((string) $r->metadata, 0, 200) . "\n";
    }
} else { echo "  (no invoices table)\n"; }

echo "\n=== ORGANIZATION invoice_payments ===\n";
if ($has('invoice_payments')) {
    foreach (DB::connection($c)->table('invoice_payments')->orderByDesc('created_at')->limit(30)->get() as $p) {
        echo "  {$p->id} inv={$p->invoice_id} status={$p->status} gateway=" . ($p->payment_gateway ?? 'NULL')
            . " txn=" . ($p->transaction_id ?? 'NULL') . " ext=" . ($p->external_reference ?? 'NULL') . "\n";
    }
} else { echo "  (no invoice_payments table)\n"; }

// ---- Booking (B2C) domain ----
echo "\n=== BOOKING payment requests (payment_requests) ===\n";
if ($has('payment_requests')) {
    foreach (DB::connection($c)->table('payment_requests')->orderByDesc('created_at')->limit(20)->get() as $r) {
        echo "  {$r->id} status={$r->status} amount=" . ($r->amount ?? '?') . " provider=" . ($r->provider ?? '?')
            . " provider_ref=" . ($r->provider_reference ?? 'NULL') . "\n";
    }
} else { echo "  (no payment_requests table)\n"; }

echo "\n=== BOOKING transactions ===\n";
if ($has('transactions')) {
    foreach (DB::connection($c)->table('transactions')->orderByDesc('created_at')->limit(20)->get() as $t) {
        echo "  {$t->id} type=" . ($t->type ?? '?') . " status=" . ($t->status ?? '?')
            . " amount=" . ($t->amount ?? '?') . " ref=" . ($t->reference ?? ($t->transaction_id ?? 'NULL')) . "\n";
    }
} else { echo "  (no transactions table)\n"; }

// ---- Shared settlement registry ----
echo "\n=== platform_payment_references (all domains) ===\n";
if ($has('platform_payment_references')) {
    foreach (DB::connection($c)->table('platform_payment_references')->orderByDesc('created_at')->limit(30)->get() as $r) {
        echo "  domain={$r->billing_domain} state={$r->claim_state} normalized={$r->normalized_reference} invoice={$r->invoice_id} payment={$r->payment_id}\n";
    }
} else { echo "  (no platform_payment_references table)\n"; }

echo "\n=== done ===\n";
