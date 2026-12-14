<?php
/**
 * FW-3 — dump the mock-page store logic (approve/decline calls) from the chunk.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Http;

$js = Http::timeout(25)->get('https://developersandbox.flutterwave.com/_nuxt/BO1PXuts.js')->body();
echo "len: " . strlen($js) . "\n";
$off = 0;
$count = 0;
while (($pos = strpos($js, 'redirect-sessions', $off)) !== false && $count < 6) {
    echo "\n=== hit @{$pos} ===\n";
    echo preg_replace('/\s+/', ' ', substr($js, max(0, $pos - 400), 900)) . "\n";
    $off = $pos + 5;
    $count++;
}
echo "\ndone\n";
