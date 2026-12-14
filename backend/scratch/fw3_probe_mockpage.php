<?php
/**
 * FW-3 — inspect the Flutterwave v4 Sandbox mock redirect page to locate any
 * programmatic authorize endpoint. Sandbox only.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$c = TenantBootstrap::connectionName();
$inv = DB::connection($c)->table('invoices')->where('id', '01a256e1-a083-7320-8100-36c5400ea36d')->first();
$meta = json_decode($inv->metadata ?? '{}', true);
$link = $meta['payment_link'] ?? null;
if (!$link) { echo "no link\n"; exit(1); }

$resp = Http::timeout(20)->get($link);
$html = $resp->body();
echo "== HTML (len " . strlen($html) . ") ==\n";
// Print script/link tags
preg_match_all('/<script[^>]*src="([^"]+)"[^>]*>/i', $html, $m);
echo "scripts:\n";
foreach (array_unique($m[1]) as $s) echo "  $s\n";
preg_match_all('/<link[^>]*href="([^"]+)"/i', $html, $m2);
echo "links:\n";
foreach (array_unique($m2[1]) as $s) echo "  $s\n";

// fetch entry scripts and grep for api paths
$base = 'https://developersandbox.flutterwave.com';
foreach (array_slice(array_unique($m[1]), 0, 8) as $src) {
    $u = str_starts_with($src, 'http') ? $src : $base . $src;
    try {
        $js = Http::timeout(20)->get($u)->body();
    } catch (\Throwable $e) { echo "  fetch fail $u: {$e->getMessage()}\n"; continue; }
    foreach (['/charges', 'chargeId', 'redirect', 'authorize', 'simulate', 'SANDBOX_API', 'succeeded', 'status:'] as $needle) {
        $pos = strpos($js, $needle);
        if ($pos !== false) {
            echo "\n[$src] ...{$needle}...\n  " . substr($js, max(0, $pos - 120), 300) . "\n";
        }
    }
}
echo "\ndone\n";
