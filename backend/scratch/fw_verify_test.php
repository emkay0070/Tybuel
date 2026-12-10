<?php
/**
 * FW-3 Sandbox verification probe.
 * Verifies the charge created in the previous probe.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;

$provider = app(FlutterwaveProvider::class);

$chargeId = $argv[1] ?? 'chg_9sO5tg97BQ';

echo "=== FW-3 Verify charge: $chargeId ===\n";
try {
    $result = $provider->verifyPayment($chargeId);
    echo "success: " . ($result['success'] ? 'YES' : 'NO') . "\n";
    echo "status:  " . $result['status'] . "\n";
    echo "amount:  " . $result['amount'] . "\n";
    echo "currency: " . $result['currency'] . "\n";
    echo "environment: " . $result['environment'] . "\n";
} catch (\Throwable $e) {
    echo "VERIFY FAIL: " . $e->getMessage() . "\n";
}
echo "=== done ===\n";
