<?php
/**
 * FW-3 requirement #3 — inspect Booking-domain fixtures available for a real
 * customer-facing Flutterwave checkout (booking, provider, location, service,
 * payment methods).
 *
 * Usage: php scratch/fw3_booking_probe.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$a = TenantBootstrap::connectionName();

$t = fn (string $name) => DB::connection($a)->getSchemaBuilder()->hasTable($name);

echo "=== bookings (" . ($t('bookings') ? DB::connection($a)->table('bookings')->count() : 'NO TABLE') . ") ===\n";
if ($t('bookings')) {
    foreach (DB::connection($a)->table('bookings')->orderByDesc('created_at')->limit(15)->get() as $b) {
        echo "  {$b->id} status=" . ($b->status ?? '?') . " payment_status=" . ($b->payment_status ?? '?')
            . " provider_id=" . ($b->provider_id ?? '?') . " location_id=" . ($b->location_id ?? '?')
            . " customer_id=" . ($b->customer_id ?? '?') . " service_id=" . ($b->service_id ?? '?')
            . " amount_due=" . ($b->amount_due ?? '?') . "\n";
    }
}

echo "\n=== payment_methods (flutterwave) ===\n";
if ($t('payment_methods')) {
    foreach (DB::connection($a)->table('payment_methods')->where('provider', 'flutterwave')->get() as $m) {
        echo "  {$m->id} provider={$m->provider} provider_id=" . ($m->provider_id ?? '?')
            . " type=" . ($m->type ?? '?') . " currency=" . ($m->currency ?? '?') . " active=" . ($m->is_active ?? '?') . "\n";
    }
    echo "  (all providers present: ";
    foreach (DB::connection($a)->table('payment_methods')->distinct()->pluck('provider') as $p) { echo $p . ' '; }
    echo ")\n";
}

echo "\n=== providers (with org) ===\n";
foreach (DB::connection($a)->table('providers')->orderBy('created_at')->limit(15)->get() as $p) {
    $loc = $t('locations') ? DB::connection($a)->table('locations')->where('provider_id', $p->id)->count() : 0;
    $svc = $t('services') ? DB::connection($a)->table('services')->where('provider_id', $p->id)->count() : 0;
    echo "  {$p->id} org=" . ($p->organization_id ?? '?') . " name=" . ($p->name ?? '?') . " locations={$loc} services={$svc}\n";
}

echo "\n=== locations ===\n";
foreach (DB::connection($a)->table('locations')->orderBy('created_at')->limit(15)->get() as $l) {
    echo "  {$l->id} provider_id=" . ($l->provider_id ?? '?') . " name=" . ($l->name ?? '?') . "\n";
}

echo "\n=== customers ===\n";
if ($t('customers')) {
    echo "  count=" . DB::connection($a)->table('customers')->count() . "\n";
    foreach (DB::connection($a)->table('customers')->limit(5)->get() as $cu) {
        echo "  {$cu->id} email=" . ($cu->email ?? '?') . "\n";
    }
}
echo "\ndone\n";
