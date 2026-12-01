<?php
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$rows = DB::connection('pgsql_tybuel_admin')->table('specialists')->select('id', 'name', 'email', 'provider_id')->get();
echo "Existing specialists count: " . $rows->count() . "\n";
foreach ($rows as $r) {
    echo "ID: {$r->id}, Name: {$r->name}, Email: {$r->email}, ProviderID: " . var_export($r->provider_id, true) . "\n";
}
