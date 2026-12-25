<?php

require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
\App\Support\TenantBootstrap::class;
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$rows = DB::connection('pgsql_tybuel_admin')
    ->table('staff')
    ->where('provider_id', '01a23c63-135d-725f-a702-dd41b59f3a48')
    ->limit(2)
    ->get(['id', 'name']);

foreach ($rows as $r) {
    echo 'STAFF='.$r->id.' '.$r->name.PHP_EOL;
}
