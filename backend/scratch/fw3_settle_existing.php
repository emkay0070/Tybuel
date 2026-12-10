<?php
/**
 * FW-3 — verify the EXISTING successful Sandbox charge against its ORIGINAL
 * invoice (no new charge / no new payment link is minted).
 *
 * Usage: php scratch/fw3_settle_existing.php <chargeId>
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use App\Services\Payments\SpecialistGatewayCheckoutService;
use App\Services\SpecialistCapabilityResolver;

$charge = $argv[1] ?? 'chg_79IcEKmqgF';
$admin = TenantBootstrap::connectionName();
echo "admin conn: {$admin}\n";
echo "target charge: {$charge}\n\n";

$pay = DB::connection($admin)->table('specialist_invoice_payments')
    ->where('transaction_id', $charge)
    ->orWhere('external_reference', $charge)
    ->orderByDesc('created_at')
    ->first();

if (!$pay) {
    echo "NO stored payment associated with charge {$charge}\n";
    exit(1);
}

$invoice = DB::connection($admin)->table('specialist_invoices')->where('id', $pay->specialist_invoice_id)->first();

echo "=== BEFORE ===\n";
echo "invoice     : {$invoice->invoice_number} ({$invoice->id})\n";
echo "  status    : {$invoice->status}\n";
echo "  amount    : {$invoice->total} {$invoice->currency}\n";
echo "  specialist: {$invoice->specialist_id}\n";
echo "  metadata  : " . json_encode($invoice->metadata) . "\n";
echo "payment     : {$pay->id}\n";
echo "  status    : {$pay->status}\n";
echo "  txn/ext   : {$pay->transaction_id} / {$pay->external_reference}\n\n";

echo "=== VERIFY (settle against original invoice) ===\n";
$svc = app(SpecialistGatewayCheckoutService::class);
try {
    $result = $svc->verifyPayment($charge, $invoice->specialist_id);
    echo json_encode($result, JSON_PRETTY_PRINT) . "\n\n";
} catch (\Throwable $e) {
    echo "VERIFY THREW: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    exit(1);
}

echo "=== AFTER ===\n";
$invAfter = DB::connection($admin)->table('specialist_invoices')->where('id', $invoice->id)->first();
$payAfter = DB::connection($admin)->table('specialist_invoice_payments')->where('id', $pay->id)->first();
$sub = DB::connection($admin)->table('specialist_subscriptions')->where('specialist_id', $invoice->specialist_id)->orderByDesc('created_at')->first();
$refs = DB::connection($admin)->table('platform_payment_references')->where('invoice_id', $invoice->id)->get();

echo "invoice.status    : {$invAfter->status}\n";
echo "invoice.paid_at   : " . ($invAfter->paid_at ?? 'NULL') . "\n";
echo "payment.status    : {$payAfter->status}\n";
echo "payment.verified  : " . ($payAfter->verified_amount ?? 'NULL') . "\n";
echo "payment.processed : " . ($payAfter->processed_at ?? 'NULL') . "\n";
echo "subscription      : " . ($sub ? "#{$sub->id} status={$sub->status} plan={$sub->plan_id} ends_at={$sub->ends_at}" : 'NONE') . "\n";
foreach ($refs as $r) {
    echo "registry ref      : domain={$r->billing_domain} state={$r->claim_state} normalized={$r->normalized_reference}\n";
}
$cap = app(SpecialistCapabilityResolver::class)->allows($invoice->specialist_id, 'SPECIALIST_WORKSPACE');
echo "starter capability: " . ($cap ? 'GRANTED' : 'NOT GRANTED') . "\n";
echo "=== done ===\n";
