<?php
/**
 * FW-3 requirement #3 — create one payable booking fixture (reusing a
 * Flutterwave payment method for the provider) under the tenant RLS context.
 *
 * Usage: php scratch/fw3_booking_fixture.php [expiresInMinutes] [amount]
 *   expiresInMinutes < 0 => already-expired payment (late-payment scenario)
 *
 * Prints: BOOKING_ID=... PAYMENT_METHOD_ID=...
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RlsContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$orgId      = '9a7a13e7-4bd9-46a4-aa9f-051568d596ff'; // salon01
$providerId = '01a23691-fd20-72aa-824a-fc4c85aa6826';
$locationId = '01a23692-009d-702d-a91f-6202a141f47f';
$serviceId  = '01a23692-8934-7115-9919-90ac9b5dce0d'; // Hair Treatment 12000

$expiresIn = isset($argv[1]) ? (int) $argv[1] : 45;
$amount    = isset($argv[2]) ? (int) $argv[2] : 12000;

[$pmId, $bookingId] = RlsContext::run($orgId, function () use ($providerId, $locationId, $serviceId, $expiresIn, $amount) {
    $now = now();

    $pmId = DB::table('payment_methods')
        ->where('provider_id', $providerId)
        ->where('provider', 'flutterwave')
        ->value('id');

    if (!$pmId) {
        $pmId = DB::table('payment_methods')->insertGetId([
            'provider_id'     => $providerId,
            'provider'        => 'flutterwave',
            'display_name'    => 'Flutterwave (Customer Checkout)',
            'account_name'    => 'Tybuel Sandbox',
            'currency'        => 'UGX',
            'is_primary'      => true,
            'is_active'       => true,
            'type'            => 'gateway',
            'supports_online_payment' => true,
            'environment'     => 'sandbox',
            'metadata'        => json_encode(['fw3_fixture' => true]),
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
    }

    $custId = (string) Str::uuid();
    DB::table('customers')->insert([
        'id'         => $custId,
        'name'       => 'FW3 Booking Customer',
        'phone'      => '+256772123456',
        'email'      => 'fw3-booking-' . uniqid() . '@example.test',
        'visits'     => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $bookingId = (string) Str::uuid();
    DB::table('bookings')->insert([
        'id'               => $bookingId,
        'provider_id'      => $providerId,
        'location_id'      => $locationId,
        'customer_id'      => $custId,
        'service_id'       => $serviceId,
        'date'             => now()->addDay()->toDateString(),
        'time'             => '10:00',
        'status'           => 'pending_payment',
        'payment_status'   => 'pending',
        'payment_strategy' => 'full_payment',
        'deposit_required' => false,
        'amount_due'       => $amount,
        'amount_paid'      => 0,
        'amount_remaining' => $amount,
        'payment_expires_at' => now()->addMinutes($expiresIn),
        'idempotency_key'  => (string) Str::uuid(),
        'created_at'       => $now,
        'updated_at'       => $now,
    ]);

    return [$pmId, $bookingId];
});

echo "BOOKING_ID={$bookingId}\nPAYMENT_METHOD_ID={$pmId}\n";
