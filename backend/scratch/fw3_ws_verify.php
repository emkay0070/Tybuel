<?php
/**
 * FW-3 — requirements #4 and #5 through the REAL authenticated HTTP API.
 *
 *  #4 Authenticated specialist workspace: login -> capabilities, invoices,
 *     settled-invoice detail (paid capabilities granted by the paid plan).
 *  #5 Platform Owner admin UI: login -> platform payment overview, audit logs,
 *     pending invoices, submissions, and the settled invoice detail.
 *
 * Sandbox only.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Http;

$base = 'http://localhost:8000/api/v1';
$pw   = 'Fw3Sandbox!2026';
$settledInvoice = '01a25f08-26a2-7081-bf55-cb68b42f89ad'; // SINV-20261210-ZXFTJBHZ (specialist starter, paid)

function show(string $label, $resp): void
{
    echo "  {$label} http=" . $resp->status() . "\n";
    $body = $resp->body();
    echo "    " . substr($body, 0, 700) . "\n";
}

// ---------------------------------------------------------------------------
// #4 — Specialists' authenticated workspace
// ---------------------------------------------------------------------------
echo "==============================================\n";
echo "#4 SPECIALIST WORKSPACE (authenticated)\n";
echo "==============================================\n";
$login = Http::timeout(30)->acceptJson()->post($base . '/auth/login', [
    'email'    => 'professional01@gmail.com',
    'password' => $pw,
]);
echo "LOGIN http=" . $login->status() . "\n" . substr($login->body(), 0, 300) . "\n";
$specToken = $login->json('token');
if (!$specToken) { echo "specialist login failed -> abort #4\n"; }
else {
    $h = ['Authorization' => 'Bearer ' . $specToken, 'Accept' => 'application/json'];
    show('capabilities', Http::timeout(30)->withHeaders($h)->get($base . '/specialist-portal/capabilities'));
    show('plans',        Http::timeout(30)->withHeaders($h)->get($base . '/specialist-portal/plans'));
    show('invoices',     Http::timeout(30)->withHeaders($h)->get($base . '/specialist-portal/invoices'));
    show('invoice.detail', Http::timeout(30)->withHeaders($h)->get($base . '/specialist-portal/invoices/' . $settledInvoice));
    // Gated workspace route — proves the paid capability actually unlocks it.
    show('dashboard/stats (gated:SPECIALIST_WORKSPACE)',
        Http::timeout(30)->withHeaders($h)->get($base . '/specialist-portal/dashboard/stats'));
}

// ---------------------------------------------------------------------------
// #5 — Platform Owner administrative UI
// ---------------------------------------------------------------------------
echo "\n==============================================\n";
echo "#5 PLATFORM OWNER ADMIN (authenticated)\n";
echo "==============================================\n";
$alog = Http::timeout(30)->acceptJson()->post($base . '/auth/login', [
    'email'    => 'owner@tybuel.io',
    'password' => $pw,
]);
echo "LOGIN http=" . $alog->status() . "\n" . substr($alog->body(), 0, 300) . "\n";
$adminToken = $alog->json('token');
if (!$adminToken) { echo "owner login failed -> abort #5\n"; }
else {
    $h = ['Authorization' => 'Bearer ' . $adminToken, 'Accept' => 'application/json'];
    show('admin overview',    Http::timeout(30)->withHeaders($h)->get($base . '/admin/platform-payments/overview'));
    show('admin audit-logs',  Http::timeout(30)->withHeaders($h)->get($base . '/admin/platform-payments/audit-logs'));
    show('admin pending-invoices', Http::timeout(30)->withHeaders($h)->get($base . '/admin/platform-payments/pending-invoices'));
    show('admin submissions', Http::timeout(30)->withHeaders($h)->get($base . '/admin/platform-payments/submissions'));
    show('admin invoice.detail (org settled INV-20261210-0001)',
        Http::timeout(30)->withHeaders($h)->get($base . '/admin/platform-payments/invoices/01a25f5b-f72c-7138-b7ad-97767c1bdef8'));
}

echo "\ndone\n";
