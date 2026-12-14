<?php
/**
 * FW-3 — Organization Sandbox settlement end-to-end in ONE run (the redirect
 * session token expires in ~5 minutes):
 *   1. initialise the Organization gateway checkout (fresh charge + token)
 *   2. authorise it on the Flutterwave Sandbox mock page API (MOMO approved)
 *   3. poll the charge until `succeeded`
 *   4. run server-authoritative verification -> atomic settlement
 *
 * Sandbox only. No live endpoints, no real money.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Payments\FlutterwaveProvider;
use App\Services\Payments\PlatformPaymentService;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$c = TenantBootstrap::connectionName();
$invoiceId = '01a256e1-a083-7320-8100-36c5400ea36d'; // INV-20261208-0001
$orgId     = '8e490ecd-13a4-45ae-8bcf-37ac3fe2b086';

$snapshot = function (string $label) use ($c, $invoiceId) {
    $inv = DB::connection($c)->table('invoices')->where('id', $invoiceId)->first();
    echo "\n--- {$label} ---\n";
    echo "invoice {$inv->invoice_number} status={$inv->status} paid_at=" . ($inv->paid_at ?? 'NULL') . "\n";
    foreach (DB::connection($c)->table('invoice_payments')->where('invoice_id', $invoiceId)->orderByDesc('created_at')->get() as $p) {
        echo "  pay {$p->id} status={$p->status} txn={$p->transaction_id} ext={$p->external_reference} verified=" . ($p->verified_amount ?? 'NULL') . " processed=" . ($p->processed_at ?? 'NULL') . "\n";
    }
    $meta = json_decode($inv->metadata ?? '{}', true);
    if (!empty($meta['subscription_id'])) {
        $s = DB::connection($c)->table('subscriptions')->where('id', $meta['subscription_id'])->first();
        if ($s) echo "  sub {$s->id} status={$s->status} plan={$s->plan_id} cycle={$s->billing_cycle} ends_at=" . ($s->ends_at ?? 'NULL') . "\n";
    }
    foreach (DB::connection($c)->table('platform_payment_references')->where('invoice_id', $invoiceId)->get() as $r) {
        echo "  registry domain={$r->billing_domain} state={$r->claim_state} normalized={$r->normalized_reference}\n";
    }
};

$snapshot('BEFORE');

$svc = app(PlatformPaymentService::class);

// 1. Initialise
$init = $svc->initializeSubscriptionPayment(
    $invoiceId,
    'org-fw3-' . time() . '@example.test',
    'FW3 Organization Owner',
    '0772123456',
    'mtn_momo'
);
$link = $init['payment_link'] ?? null;
$chargeId = $init['reference'] ?? null;
echo "\nINIT charge={$chargeId} payment_id=" . ($init['payment_id'] ?? '?') . "\nlink={$link}\n";
if (!$link || !$chargeId) { echo "no link/charge\n"; exit(1); }

parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
$token = $q['token'] ?? null;
if (!$token) { echo "no token in link\n"; exit(1); }

// 2. Authorise on the sandbox mock-page API
$base = 'https://developersandbox-api.flutterwave.com';
$resp = Http::timeout(25)
    ->withHeaders([
        'X-Redirect-Session-Token' => $token,
        'X-Scenario-Key'           => 'scenario:auth_redirect&issuer:approved',
        'Accept'                   => 'application/json',
    ])
    ->withBody('{}', 'application/json')
    ->put($base . '/redirect-sessions/charges');
echo "\nAUTHORISE http=" . $resp->status() . "\n" . substr($resp->body(), 0, 400) . "\n";

// 3. Poll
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

if (!$paid) { echo "\nCharge did not reach success; aborting settlement.\n"; $snapshot('AFTER (no settle)'); exit(0); }

// 4. Server-authoritative verification + settlement
try {
    $res = $svc->verifySubscriptionPayment($chargeId, $orgId);
    echo "\nVERIFY result:\n" . json_encode([
        'success'                    => $res['success'] ?? null,
        'status'                     => $res['status'] ?? null,
        'requires_manual_resolution' => $res['requires_manual_resolution'] ?? null,
        'resolution_reason'          => $res['resolution_reason'] ?? null,
        'invoice_id'                 => $res['invoice']->id ?? null,
        'subscription_id'            => $res['subscription']->id ?? null,
    ], JSON_PRETTY_PRINT) . "\n";
} catch (\Throwable $e) {
    echo "\nVERIFY THREW (" . get_class($e) . "): " . $e->getMessage() . "\n";
}

$snapshot('AFTER');
echo "\ndone\n";
