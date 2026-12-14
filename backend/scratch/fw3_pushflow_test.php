<?php
/**
 * FW-3 — determine which Flutterwave v4 Sandbox mobile-money flow can reach
 * `succeeded` without a browser. Sandbox only.
 *
 * Usage: php scratch/fw3_pushflow_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;
use Illuminate\Support\Facades\Http;

$provider = app(FlutterwaveProvider::class);
$ref = new ReflectionClass($provider);
$token = $ref->getMethod('getAccessToken');            $token->setAccessible(true);
$getCust = $ref->getMethod('getOrCreateCustomer');     $getCust->setAccessible(true);
$mkPm = $ref->getMethod('createPaymentMethod');        $mkPm->setAccessible(true);

$accessToken = $token->invoke($provider);
$base = 'https://developersandbox-api.flutterwave.com';

// 1. Re-check the previously created redirect-flow charge.
echo "== existing redirect charge chg_76mHCcCBfE ==\n";
try {
    $r = $provider->verifyPayment('chg_76mHCcCBfE');
    echo "  status={$r['status']} success=" . ($r['success'] ? 'YES' : 'NO') . "\n";
} catch (\Throwable $e) { echo "  FAIL {$e->getMessage()}\n"; }

// 2. Push flow (NO X-Scenario-Key) — does it auto-succeed in sandbox?
echo "\n== push-flow charge (no scenario key) ==\n";
$email = 'fw3-push-' . time() . '@example.test';
$custId = $getCust->invoke($provider, $email, 'FW3 Push', '0772123456');
$pmId = $mkPm->invoke($provider, $custId, '0772123456', 'MTN');
echo "  customer=$custId payment_method=$pmId\n";

$resp = Http::timeout(20)->withHeaders([
    'Authorization' => 'Bearer ' . $accessToken,
    'Content-Type'  => 'application/json',
    'X-Idempotency-Key' => str_replace('-', '', uniqid('', true)),
])->post($base . '/charges', [
    'amount'            => 150000,
    'currency'          => 'UGX',
    'reference'         => 'FW3-PUSH-' . time(),
    'customer_id'       => $custId,
    'payment_method_id' => $pmId,
    'redirect_url'      => 'https://creature-arise-board-pipes.trycloudflare.com',
    'recurring'         => false,
]);
$j = $resp->json();
$charge = $j['data'] ?? [];
echo "  http=" . $resp->status() . " charge=" . ($charge['id'] ?? 'n/a')
    . " status=" . ($charge['status'] ?? 'n/a')
    . " next_action=" . (($charge['next_action']['type'] ?? 'n/a')) . "\n";
$chargeId = $charge['id'] ?? null;

if ($chargeId) {
    echo "  polling for auto-success...\n";
    for ($i = 0; $i < 6; $i++) {
        sleep(3);
        try {
            $r = $provider->verifyPayment($chargeId);
            echo "    poll {$i}: status={$r['status']} success=" . ($r['success'] ? 'YES' : 'NO') . "\n";
            if ($r['success']) break;
        } catch (\Throwable $e) { echo "    poll {$i}: FAIL {$e->getMessage()}\n"; }
    }
}
echo "done\n";
