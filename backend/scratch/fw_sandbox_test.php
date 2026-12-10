<?php
/**
 * FW-3 Sandbox connectivity probe (no real money, sandbox only).
 * Tests: OAuth token, customer create, payment method create, charge init.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

$provider = app(FlutterwaveProvider::class);

echo "=== FW-3 Sandbox Connectivity Probe ===\n";
echo "configured: " . ($provider->isConfigured() ? 'YES' : 'NO') . "\n";
echo "sandbox:    " . ($provider->isSandbox() ? 'YES' : 'NO') . "\n";

// 1. OAuth token
echo "\n--- 1. OAuth token ---\n";
try {
    $ref = new ReflectionClass($provider);
    $m = $ref->getMethod('getAccessToken');
    $m->setAccessible(true);
    $token = $m->invoke($provider);
    echo "token obtained: " . substr($token, 0, 12) . "... (len " . strlen($token) . ")\n";
} catch (\Throwable $e) {
    echo "TOKEN FAIL: " . $e->getMessage() . "\n";
    exit(1);
}

// 2. Create customer
echo "\n--- 2. Create customer ---\n";
$email = 'fw3-test-' . time() . '@example.test';
try {
    $ref = new ReflectionClass($provider);
    $m = $ref->getMethod('getOrCreateCustomer');
    $m->setAccessible(true);
    $cid = $m->invoke($provider, $email, 'FW3 Test', '0772123456');
    echo "customer id: $cid\n";
} catch (\Throwable $e) {
    echo "CUSTOMER FAIL: " . $e->getMessage() . "\n";
    exit(1);
}

// 3. Create payment method (MTN MoMo)
echo "\n--- 3. Create MTN MoMo payment method ---\n";
try {
    $ref = new ReflectionClass($provider);
    $m = $ref->getMethod('createPaymentMethod');
    $m->setAccessible(true);
    $pmid = $m->invoke($provider, $cid, '0772123456', 'MTN');
    echo "payment method id (MTN): $pmid\n";
} catch (\Throwable $e) {
    echo "PM FAIL: " . $e->getMessage() . "\n";
}

// 4. Initialize a charge
echo "\n--- 4. Initialize charge (1000 UGX, MTN) ---\n";
try {
    $result = $provider->initializePayment([
        'amount'      => 1000,
        'currency'    => 'UGX',
        'email'       => $email,
        'phone'       => '0772123456',
        'network'     => 'MTN',
        'reference'   => 'FW3-PROBE-' . time(),
        'redirect_url'=> 'https://example.test/callback',
        'metadata'    => ['probe' => true],
    ]);
    echo "success: " . ($result['success'] ? 'YES' : 'NO') . "\n";
    echo "reference: " . ($result['reference'] ?? 'n/a') . "\n";
    echo "payment_link: " . ($result['payment_link'] ?? 'n/a') . "\n";
    echo "next_action: " . ($result['next_action'] ?? 'n/a') . "\n";
    echo "instruction: " . ($result['instruction'] ?? 'n/a') . "\n";
} catch (\Throwable $e) {
    echo "CHARGE FAIL: " . $e->getMessage() . "\n";
}

echo "\n=== Probe complete ===\n";
