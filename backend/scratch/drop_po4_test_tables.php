<?php

$pdo = new PDO('pgsql:host=127.0.0.1;port=5433;dbname=yo_salon_test', 'postgres', '0000');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

foreach ([
    'platform_admin_audit_logs',
    'platform_system_operation_runs',
    'platform_admin_assignments',
    'platform_settings',
] as $table) {
    $pdo->exec("drop table if exists {$table} cascade");
    echo "dropped {$table}\n";
}
