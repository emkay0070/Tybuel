<?php
/**
 * FW-3 — inspect every stored charge for the target invoice and report each
 * charge's live Flutterwave status + reference, to identify the charge whose
 * reference matches the invoice's stored association.
 *
 * Usage: php scratch/fw3_probe_charges.php <invoiceId>
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use App\Services\Payments\FlutterwaveProvider;

$invoiceId = $argv[1] ?? '01a25f08-26a2-7081-bf55-cb68b42f89ad';
$admin = TenantBootstrap::connectionName();

$invoice = DB::connection($admin)->table('specialist_invoices')->where('id', $invoiceId)->first();
if (!$invoice) { echo "invoice not found\n"; exit(1); }

$meta = json_decode($invoice->metadata ?? '{}', true);
echo "invoice {$invoice->invoice_number} status={$invoice->status}\n";
echo "  metadata.payment_reference  = " . ($meta['payment_reference'] ?? 'NULL') . "\n";
echo "  metadata.provider_reference = " . ($meta['provider_reference'] ?? 'NULL') . "\n\n";

$payments = DB::connection($admin)->table('specialist_invoice_payments')
    ->where('specialist_invoice_id', $invoiceId)->orderByDesc('created_at')->get();

$provider = app(FlutterwaveProvider::class);
$seen = [];
foreach ($payments as $p) {
    echo "payment {$p->id} status={$p->status} txn={$p->transaction_id} ext={$p->external_reference}\n";
    foreach (array_filter([$p->transaction_id, $p->external_reference]) as $cid) {
        if (!str_starts_with((string) $cid, 'chg_') || isset($seen[$cid])) continue;
        $seen[$cid] = true;
        try {
            $r = $provider->verifyPayment($cid);
            echo "   charge {$cid}: success=" . ($r['success'] ? 'YES' : 'NO')
                . " status={$r['status']} reference={$r['reference']}"
                . " amount={$r['amount']} {$r['currency']}\n";
        } catch (\Throwable $e) {
            echo "   charge {$cid}: PROBE FAIL " . $e->getMessage() . "\n";
        }
    }
}
echo "done\n";
