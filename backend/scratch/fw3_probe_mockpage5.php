<?php
/**
 * FW-3 — extract the MOMO approve/decline scenario keys + callApi base URL.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Http;

$js = Http::timeout(25)->get('https://developersandbox.flutterwave.com/_nuxt/BO1PXuts.js')->body();
echo "=== region @8000..10500 ===\n";
echo preg_replace('/\s+/', ' ', substr($js, 8000, 2500)) . "\n\n";

$off = 0;
while (($pos = strpos($js, 'MOMO', $off)) !== false) {
    echo "=== MOMO @{$pos} ===\n" . preg_replace('/\s+/', ' ', substr($js, max(0, $pos - 60), 320)) . "\n";
    $off = $pos + 4;
}
echo "\n=== base url (Zr / SANDBOX_API) ===\n";
foreach (['SANDBOX_API', 'Zr=', 'createFetch', 'baseURL'] as $n) {
    $pos = strpos($js, $n);
    if ($pos !== false) echo "[$n] " . preg_replace('/\s+/', ' ', substr($js, max(0, $pos - 80), 260)) . "\n";
}
echo "\ndone\n";
