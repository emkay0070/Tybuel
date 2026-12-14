<?php
/**
 * FW-3 — attempt to authorise the Organization Sandbox charge by following the
 * stored hosted redirect, then poll the charge status. Sandbox only.
 *
 * Usage: php scratch/fw3_org_authorize.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$c = TenantBootstrap::connectionName();
$invoiceId = '01a256e1-a083-7320-8100-36c5400ea36d';

$inv = DB::connection($c)->table('invoices')->where('id', $invoiceId)->first();
$meta = json_decode($inv->metadata ?? '{}', true);
$link = $meta['payment_link'] ?? null;
$chargeId = $meta['provider_reference'] ?? null;

if (!$link) { echo "no payment_link stored\n"; exit(1); }
echo "charge: {$chargeId}\n";
echo "link  : " . substr($link, 0, 80) . "...\n\n";

foreach ([true, false] as $follow) {
    echo $follow ? "== GET (follow redirects) ==\n" : "== GET (no follow) ==\n";
    try {
        $resp = Http::withOptions(['allow_redirects' => $follow])->timeout(25)->get($link);
        echo "  status: " . $resp->status() . "\n";
        echo "  final/effective: " . ($resp->header('Location') ?: '(n/a)') . "\n";
        $text = preg_replace('/\s+/', ' ', strip_tags($resp->body()));
        echo "  body: " . substr($text, 0, 600) . "\n\n";
    } catch (\Throwable $e) {
        echo "  FAIL: " . $e->getMessage() . "\n\n";
    }
    break; // first pass is enough to inspect
}

$provider = app(FlutterwaveProvider::class);
echo "== charge status ==\n";
try {
    $r = $provider->verifyPayment($chargeId);
    echo "  status={$r['status']} success=" . ($r['success'] ? 'YES' : 'NO') . " amount={$r['amount']} {$r['currency']}\n";
} catch (\Throwable $e) {
    echo "  FAIL: " . $e->getMessage() . "\n";
}
echo "done\n";
