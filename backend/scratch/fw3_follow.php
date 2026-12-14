<?php
/**
 * FW-3 — follow a Flutterwave v4 Sandbox hosted redirect and report what it
 * does, then optionally poll the charge status. Sandbox only.
 *
 * Usage: php scratch/fw3_follow.php <url> [chargeId]
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;
use Illuminate\Support\Facades\Http;

$url = $argv[1] ?? null;
$chargeId = $argv[2] ?? null;
if (!$url) { echo "usage: follow <url> [chargeId]\n"; exit(1); }

echo "GET {$url}\n";
$resp = Http::withOptions(['allow_redirects' => false])->timeout(20)->get($url);
echo "  status: " . $resp->status() . "\n";
echo "  location: " . ($resp->header('Location') ?: '(none)') . "\n";
echo "  content-type: " . ($resp->header('Content-Type') ?: '(none)') . "\n";
echo "  body: " . substr(preg_replace('/\s+/', ' ', strip_tags($resp->body())), 0, 500) . "\n";

if ($chargeId) {
    $provider = app(FlutterwaveProvider::class);
    for ($i = 0; $i < 3; $i++) {
        try {
            $r = $provider->verifyPayment($chargeId);
            echo "poll {$i}: status={$r['status']} success=" . ($r['success'] ? 'YES' : 'NO') . "\n";
            if ($r['success']) break;
        } catch (\Throwable $e) {
            echo "poll {$i}: FAIL " . $e->getMessage() . "\n";
        }
        sleep(2);
    }
}
echo "done\n";
