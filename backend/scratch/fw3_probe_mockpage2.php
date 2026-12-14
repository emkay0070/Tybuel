<?php
/**
 * FW-3 — fetch all Nuxt chunks from the Sandbox mock redirect page and locate
 * the authorize/simulate endpoint. Sandbox only.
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

$base = 'https://developersandbox.flutterwave.com';
$resp = Http::timeout(20)->get($link);
$html = $resp->body();
preg_match_all('/\/_nuxt\/[A-Za-z0-9_\-\.]+\.js/', $html, $m);
$chunks = array_unique($m[0]);
echo "chunks: " . count($chunks) . "\n";

$needles = ['developersandbox-api', '/charges/', 'charge_id', 'chargeId', 'authorize', 'simulate', 'succeeded', 'REDIRECT', 'redirects?', 'status='];
foreach ($chunks as $path) {
    try { $js = Http::timeout(20)->get($base . $path)->body(); }
    catch (\Throwable $e) { continue; }
    foreach ($needles as $n) {
        $off = 0;
        while (($pos = strpos($js, $n, $off)) !== false) {
            echo "\n[$path] `$n`:\n  " . substr($js, max(0, $pos - 150), 340) . "\n";
            $off = $pos + 1;
            break; // first occurrence per needle per chunk
        }
    }
}
echo "\ndone\n";
