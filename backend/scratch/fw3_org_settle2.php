<?php
/**
 * FW-3 requirement #1 — produce a CLEAN, actual Organization Sandbox settlement
 * end-to-end on a fresh Organization invoice (redirect flow + mock-page approve),
 * confirming the SubscriptionRenewed null-provider guard holds in the real path.
 *
 * Sandbox only. No live endpoints.
 *
 * Usage: php scratch/fw3_org_settle2.php [orgId] [planId] [channel]
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Subscription;
use App\Services\Payments\FlutterwaveProvider;
use App\Services\Payments\PlatformPaymentService;
use App\Support\RlsContext;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$c = TenantBootstrap::connectionName();
$orgId   = $argv[1] ?? '9a7a13e7-4bd9-46a4-aa9f-051568d596ff'; // salon01 (trialing free-trial)
$planId  = $argv[2] ?? '8bef83d9-6fde-4d6e-8c37-5bb742c9c9db'; // professional
$channel = $argv[3] ?? 'flutterwave_mtn_momo';
$phone   = $argv[4] ?? '0772123456';

echo "org={$orgId} plan={$planId} channel={$channel} phone={$phone}\n";

echo "\n== providers for org ==\n";
$providers = DB::connection($c)->table('providers')->where('organization_id', $orgId)->get();
if ($providers->isEmpty()) { echo "  (none -> representativeProviderId() will be NULL)\n"; }
foreach ($providers as $p) { echo "  {$p->id}\n"; }

$svc = app(PlatformPaymentService::class);
$org = TenantBootstrap::organization($orgId);
if (!$org) { echo "org not found via TenantBootstrap\n"; exit(1); }

// Mirror the real request: run the checkout inside the tenant RLS context.
$init = RlsContext::run($orgId, function () use ($svc, $org, $planId, $channel, $phone) {
    return $svc->startSubscriptionCheckout(
        $org,
        $planId,
        'monthly',
        'org-fw3-' . time() . '@example.test',
        'FW3 Organization Owner',
        $phone,
        null,
        $channel
    );
});
$link     = $init['payment_link'] ?? null;
$chargeId = $init['reference'] ?? null;
$invoiceId = $init['invoice_id'] ?? null;
echo "\nINIT invoice={$invoiceId} charge={$chargeId}\nlink={$link}\n";
if (!$link || !$chargeId) { echo "no link/charge\n"; exit(1); }

parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
$token = $q['token'] ?? null;
if (!$token) { echo "no token in link\n"; exit(1); }

$base = 'https://developersandbox-api.flutterwave.com';
$resp = Http::timeout(25)
    ->withHeaders([
        'X-Redirect-Session-Token' => $token,
        'X-Scenario-Key'           => 'scenario:auth_redirect&issuer:approved',
        'Accept'                   => 'application/json',
    ])
    ->withBody('{}', 'application/json')
    ->put($base . '/redirect-sessions/charges');
echo "\nAUTHORISE http=" . $resp->status() . "\n" . substr($resp->body(), 0, 300) . "\n";

$provider = app(FlutterwaveProvider::class);
$paid = false;
for ($i = 0; $i < 12; $i++) {
    sleep(2);
    try {
        $r = $provider->verifyPayment($chargeId);
        echo "poll {$i}: status={$r['status']} success=" . ($r['success'] ? 'YES' : 'NO') . "\n";
        if ($r['success']) { $paid = true; break; }
    } catch (\Throwable $e) { echo "poll {$i}: FAIL {$e->getMessage()}\n"; }
}
if (!$paid) { echo "\nCharge did not reach success; aborting.\n"; exit(0); }

try {
    $res = $svc->verifySubscriptionPayment($chargeId, $orgId);
    echo "\nVERIFY (NO THROW) result:\n" . json_encode([
        'success'    => $res['success'] ?? null,
        'status'     => $res['status'] ?? null,
        'invoice_id' => $res['invoice']->id ?? null,
        'subscription_id' => $res['subscription']->id ?? null,
    ], JSON_PRETTY_PRINT) . "\n";
} catch (\Throwable $e) {
    echo "\nVERIFY THREW (" . get_class($e) . "): " . $e->getMessage() . "\n";
}

// Post-settlement snapshot
$inv = DB::connection($c)->table('invoices')->where('id', $invoiceId)->first();
echo "\nPOST invoice {$inv->invoice_number} status={$inv->status} paid_at=" . ($inv->paid_at ?? 'NULL') . "\n";
foreach (DB::connection($c)->table('invoice_payments')->where('invoice_id', $invoiceId)->get() as $p) {
    echo "  pay {$p->id} status={$p->status} txn={$p->transaction_id} ext={$p->external_reference}\n";
}
foreach (DB::connection($c)->table('platform_payment_references')->where('invoice_id', $invoiceId)->get() as $r) {
    echo "  registry domain={$r->billing_domain} state={$r->claim_state} normalized={$r->normalized_reference}\n";
}
$sub = Subscription::where('organization_id', $orgId)->orderByDesc('created_at')->first();
if ($sub) {
    echo "  subscription {$sub->id} status={$sub->status} ends_at=" . ($sub->ends_at ?? 'NULL')
        . " representativeProviderId=" . var_export($sub->representativeProviderId(), true) . "\n";
}
echo "\ndone\n";
