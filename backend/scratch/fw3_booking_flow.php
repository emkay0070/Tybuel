<?php
/**
 * FW-3 requirement #3 — drive the REAL customer-facing Flutterwave checkout
 * against the live local API and Flutterwave v4 Sandbox:
 *   1. POST /api/payments/customer/initialize   (public guest checkout)
 *   2. authorize the charge on the Sandbox mock-page API
 *   3. mode=callback : GET /api/payments/customer/status  (customer callback + verification)
 *      mode=webhook  : POST /api/v1/webhooks/flutterwave    (signed gateway webhook)
 *
 * Usage:
 *   php scratch/fw3_booking_flow.php <bookingId> <paymentMethodId> callback
 *   php scratch/fw3_booking_flow.php <bookingId> <paymentMethodId> webhook
 *
 * Sandbox only.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$bookingId = $argv[1] ?? null;
$pmId      = $argv[2] ?? null;
$mode      = $argv[3] ?? 'callback';
$base      = 'http://localhost:8000';
$fwBase    = 'https://developersandbox-api.flutterwave.com';
$secret    = (string) config('services.flutterwave.webhook_secret');
$admin     = TenantBootstrap::connectionName();

if (!$bookingId || !$pmId) { echo "usage: <bookingId> <pmId> <callback|webhook>\n"; exit(1); }

echo "booking={$bookingId} pm={$pmId} mode={$mode}\n\n";

// 1. Customer-facing initialize (public endpoint)
$initResp = Http::timeout(40)->acceptJson()->post($base . '/api/payments/customer/initialize', [
    'booking_id'        => $bookingId,
    'payment_method_id' => $pmId,
    'email'             => 'fw3-customer-' . time() . '@example.test',
    'customer_name'     => 'FW3 Customer',
    'customer_phone'    => '0772123456',
]);
echo "INITIALIZE http=" . $initResp->status() . "\n" . substr($initResp->body(), 0, 400) . "\n";
$init = $initResp->json();
$link = $init['payment_link'] ?? null;
$chargeId = $init['provider_reference'] ?? null;
if (!$link || !$chargeId) { echo "no link/charge -> abort\n"; exit(1); }

// 2. Authorize on the Sandbox mock page (skipped for the "interrupt" probe)
parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
$token = $q['token'] ?? null;

if ($mode === 'interrupt') {
    // Customer abandons: returns to the callback BEFORE paying.
    $st = Http::timeout(40)->acceptJson()->get($base . '/api/payments/customer/status', ['booking_id' => $bookingId]);
    echo "\nSTATUS(interrupted, unpaid) http=" . $st->status() . "\n" . substr($st->body(), 0, 400) . "\n";
}

if (!$token) { echo "no token\n"; exit(1); }
$auth = Http::timeout(25)->withHeaders([
    'X-Redirect-Session-Token' => $token,
    'X-Scenario-Key'           => 'scenario:auth_redirect&issuer:approved',
    'Accept'                   => 'application/json',
])->withBody('{}', 'application/json')->put($fwBase . '/redirect-sessions/charges');
echo "\nAUTHORISE http=" . $auth->status() . "\n";
sleep(2);

// 3a. Customer callback / active verification
if (in_array($mode, ['callback', 'interrupt', 'late'], true)) {
    if ($mode === 'late') {
        // The checkout was interrupted long enough that the payment request
        // expired; funds then arrive late.
        \App\Support\RlsContext::run('9a7a13e7-4bd9-46a4-aa9f-051568d596ff', function () use ($bookingId) {
            DB::table('payment_requests')->where('booking_id', $bookingId)
                ->update(['expires_at' => now()->subMinutes(5)]);
        });
        echo "  (payment request forced expired before late funds settle)\n";
    }

    $st = Http::timeout(40)->acceptJson()->get($base . '/api/payments/customer/status', ['booking_id' => $bookingId]);
    echo "\nSTATUS({$mode}) http=" . $st->status() . "\n" . substr($st->body(), 0, 500) . "\n";
}

// 3b. Signed gateway webhook
if ($mode === 'webhook') {
    $payload = json_encode([
        'event' => 'charge.succeeded',
        'data'  => [
            'id'       => $chargeId,
            'reference'=> $chargeId,
            'status'   => 'succeeded',
            'amount'   => 12000,
            'currency' => 'UGX',
            'metadata' => ['booking_id' => $bookingId, 'type' => 'booking_payment'],
        ],
    ]);
    $sig = base64_encode(hash_hmac('sha256', $payload, $secret, true));
    $wh = Http::timeout(40)->withHeaders([
        'flutterwave-signature' => $sig,
        'Accept'                => 'application/json',
        'Content-Type'          => 'application/json',
    ])->withBody($payload, 'application/json')->post($base . '/api/v1/webhooks/flutterwave');
    echo "\nWEBHOOK http=" . $wh->status() . "\n" . substr($wh->body(), 0, 400) . "\n";
}

// Snapshot
$pr = DB::connection($admin)->table('payment_requests')->where('booking_id', $bookingId)->orderByDesc('created_at')->first();
$bk = DB::connection($admin)->table('bookings')->where('id', $bookingId)->first();
$tx = DB::connection($admin)->table('transactions')->where('booking_id', $bookingId)->orderByDesc('created_at')->get();
echo "\n--- SNAPSHOT ---\n";
echo "payment_request status=" . ($pr->status ?? 'NULL') . " ref=" . ($pr->provider_reference ?? 'NULL') . "\n";
echo "booking status=" . ($bk->status ?? '?') . " payment_status=" . ($bk->payment_status ?? '?') . "\n";
echo "transactions=" . $tx->count() . "\n";
foreach ($tx as $t) {
    echo "  {$t->id} type={$t->type} status={$t->status} gross={$t->gross_amount} ref={$t->provider_reference}\n";
}
echo "done\n";
