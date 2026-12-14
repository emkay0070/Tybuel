<?php
/**
 * FW-3 requirement #2 — verify the MTN and AIRTEL mobile-money channel rails
 * against Flutterwave v4 Sandbox: payment-method creation for each network,
 * charge + hosted redirect, programmatic mock-page authorization, and terminal
 * `succeeded` verification.
 *
 * Sandbox only.
 *
 * Usage: php scratch/fw3_channel_verify.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;
use Illuminate\Support\Facades\Http;

$provider = app(FlutterwaveProvider::class);
$base = 'https://developersandbox-api.flutterwave.com';

echo "=== advertised channels ===\n";
foreach ($provider->getSupportedChannels('UGX') as $ch) {
    echo "  id={$ch['id']} network={$ch['network']} currency={$ch['currency']} env={$ch['environment']}\n";
}
echo "\n";

$cases = [
    ['label' => 'MTN',    'network' => 'MTN',    'phone' => '0772123456'],
    ['label' => 'AIRTEL', 'network' => 'AIRTEL', 'phone' => '0702123456'],
];

foreach ($cases as $case) {
    echo "=== {$case['label']} rail (network={$case['network']}, phone={$case['phone']}) ===\n";
    $email = 'fw3-' . strtolower($case['label']) . '-' . time() . '@example.test';

    try {
        $init = $provider->initializePayment([
            'reference'    => 'FW3-CH-' . strtoupper($case['label']) . '-' . time(),
            'amount'       => 10000,
            'currency'     => 'UGX',
            'email'        => $email,
            'customer_name'=> 'FW3 ' . $case['label'],
            'phone'        => $case['phone'],
            'network'      => $case['network'],
            'redirect_url' => config('services.flutterwave.redirect_url'),
        ]);
    } catch (\Throwable $e) {
        echo "  INIT FAILED: " . get_class($e) . ': ' . $e->getMessage() . "\n\n";
        continue;
    }

    $chargeId = $init['reference'];
    echo "  charge={$chargeId} next_action=" . ($init['next_action'] ?? '?') . "\n";
    echo "  link=" . substr((string) $init['payment_link'], 0, 90) . "...\n";

    parse_str((string) parse_url($init['payment_link'], PHP_URL_QUERY), $q);
    $token = $q['token'] ?? null;
    if (!$token) { echo "  no token -> cannot authorize\n\n"; continue; }

    $resp = Http::timeout(25)->withHeaders([
        'X-Redirect-Session-Token' => $token,
        'X-Scenario-Key'           => 'scenario:auth_redirect&issuer:approved',
        'Accept'                   => 'application/json',
    ])->withBody('{}', 'application/json')->put($base . '/redirect-sessions/charges');
    echo "  AUTHORISE http=" . $resp->status() . "\n";

    $status = null;
    for ($i = 0; $i < 10; $i++) {
        sleep(2);
        try {
            $r = $provider->verifyPayment($chargeId);
            $status = $r['status'];
            echo "  poll {$i}: status={$status} success=" . ($r['success'] ? 'YES' : 'NO') . "\n";
            if ($r['success']) break;
        } catch (\Throwable $e) { echo "  poll {$i}: FAIL {$e->getMessage()}\n"; }
    }
    echo "  RESULT {$case['label']}: terminal status={$status} rail=" . ($status === 'succeeded' ? 'OK' : 'CHECK') . "\n\n";
}

echo "done\n";
