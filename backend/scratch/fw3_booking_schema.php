<?php
/**
 * FW-3 requirement #3 — inspect schemas + priced services needed to build a
 * payable booking fixture for a real customer-facing checkout.
 *
 * Usage: php scratch/fw3_booking_schema.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$a = TenantBootstrap::connectionName();
$cols = function (string $t) use ($a) {
    echo "--- {$t} columns ---\n  ";
    echo implode(', ', Schema::connection($a)->getColumnListing($t));
    echo "\n";
};

foreach (['bookings', 'services', 'payment_methods', 'payment_requests', 'transactions', 'customers'] as $t) {
    $cols($t);
}

echo "\n=== services (provider 01a23691 salon01) ===\n";
foreach (DB::connection($a)->table('services')->where('provider_id', '01a23691-fd20-72aa-824a-fc4c85aa6826')->get() as $s) {
    echo "  {$s->id} name=" . ($s->name ?? '?') . " price=" . ($s->price ?? '?') . " active=" . ($s->is_active ?? '?')
        . " location_id=" . ($s->location_id ?? 'NULL') . "\n";
}
echo "\n=== services (provider 01a23c63 testsalon01) ===\n";
foreach (DB::connection($a)->table('services')->where('provider_id', '01a23c63-135d-725f-a702-dd41b59f3a48')->get() as $s) {
    echo "  {$s->id} name=" . ($s->name ?? '?') . " price=" . ($s->price ?? '?') . " active=" . ($s->is_active ?? '?')
        . " location_id=" . ($s->location_id ?? 'NULL') . "\n";
}

echo "\n=== sample booking row ===\n";
$b = DB::connection($a)->table('bookings')->orderByDesc('created_at')->first();
if ($b) { foreach ((array) $b as $k => $v) { echo "  {$k} = " . (is_scalar($v) || $v === null ? var_export($v, true) : json_encode($v)) . "\n"; } }

echo "\n=== booking_services rows ===\n";
if (Schema::connection($a)->hasTable('booking_services')) {
    foreach (DB::connection($a)->table('booking_services')->limit(10)->get() as $r) {
        echo "  booking_id={$r->booking_id} service_id=" . ($r->service_id ?? '?') . " price=" . ($r->price ?? '?') . "\n";
    }
}
echo "\ndone\n";
