<?php

$pdo = new PDO('pgsql:host=127.0.0.1;port=5433;dbname=yo_salon_test', 'postgres', '0000');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$n = $pdo->exec("delete from migrations where migration like '2026_12_12_000001%'");
echo "deleted {$n}\n";
