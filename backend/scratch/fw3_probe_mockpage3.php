<?php
/**
 * FW-3 — broad scan of Nuxt chunks for the mock-page authorize call.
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
$html = Http::timeout(20)->get($link)->body();
preg_match_all('/\/_nuxt\/[A-Za-z0-9_\-\.]+\.js/', $html, $m);
$chunks = array_unique($m[0]);

// also pull referenced chunk names inside the entry
$all = $chunks;
foreach ($chunks as $p) {
    $js = Http::timeout(20)->get($base . $p)->body();
    if (preg_match_all('/\.\/([A-Za-z0-9_\-\.]+\.js)/', $js, $mm)) {
        foreach (array_unique($mm[1]) as $ref) { $cand = '/_nuxt/' . $ref; if (!in_array($cand, $all, true)) $all[] = $cand; }
    }
}
echo "total chunks: " . count($all) . "\n";

$needles = ['charges', 'authorize', 'approve', 'decline', 'succeeded', 'api/v', 'verify'];
foreach ($all as $path) {
    try { $js = Http::timeout(20)->get($base . $path)->body(); }
    catch (\Throwable $e) { continue; }
    foreach ($needles as $n) {
        $pos = stripos($js, $n);
        if ($pos !== false && strlen($js) < 400000) {
            $snip = preg_replace('/\s+/', ' ', substr($js, max(0, $pos - 100), 220));
            echo "[$path] `$n`: " . $snip . "\n";
        }
    }
}
echo "\ndone\n";
