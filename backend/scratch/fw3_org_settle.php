<?php
/**
 * FW-3 — Organization (B2B subscription) Sandbox settlement harness.
 *
 * Usage:
 *   php scratch/fw3_org_settle.php init
 *   php scratch/fw3_org_settle.php verify <referenceOrChargeId>
 *   php scratch/fw3_org_settle.php status
 *
 * Sandbox only. Never touches live endpoints.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Subscription;
use App\Services\Payments\PlatformPaymentService;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? 'status';
$c = TenantBootstrap::connectionName();

$invoiceId = '01a256e1-a083-7320-8100-36c5400ea36d'; // INV-20261208-0001

$print = function () use ($c, $invoiceId) {
    $inv = DB::connection($c)->table('invoices')->where('id', $invoiceId)->first();
    echo "invoice {$inv->invoice_number} status={$inv->status} total={$inv->total} {$inv->currency} paid_at=" . ($inv->paid_at ?? 'NULL') . "\n";
    echo "  meta=" . substr((string) $inv->metadata, 0, 400) . "\n";
    foreach (DB::connection($c)->table('invoice_payments')->where('invoice_id', $invoiceId)->orderByDesc('created_at')->get() as $p) {
        echo "  payment {$p->id} status={$p->status} txn={$p->transaction_id} ext={$p->external_reference}"
            . " verified=" . ($p->verified_amount ?? 'NULL') . " processed=" . ($p->processed_at ?? 'NULL') . "\n";
    }
    $meta = json_decode($inv->metadata ?? '{}', true);
    $subId = $meta['subscription_id'] ?? null;
    if ($subId) {
        $sub = DB::connection($c)->table('subscriptions')->where('id', $subId)->first();
        if ($sub) {
            echo "  subscription {$sub->id} status={$sub->status} plan={$sub->plan_id} cycle={$sub->billing_cycle}"
                . " ends_at=" . ($sub->ends_at ?? 'NULL') . "\n";
        }
    }
    foreach (DB::connection($c)->table('platform_payment_references')->where('invoice_id', $invoiceId)->get() as $r) {
        echo "  registry domain={$r->billing_domain} state={$r->claim_state} normalized={$r->normalized_reference}\n";
    }
};

if ($mode === 'init') {
    $svc = app(PlatformPaymentService::class);
    $result = $svc->initializeSubscriptionPayment(
        $invoiceId,
        'org-fw3-' . time() . '@example.test',
        'FW3 Organization Owner',
        '0772123456',
        'mtn_momo'
    );
    echo "INIT OK\n";
    echo "reference (charge id): " . ($result['reference'] ?? 'n/a') . "\n";
    echo "provider_reference   : " . ($result['provider_reference'] ?? 'n/a') . "\n";
    echo "payment_link         : " . ($result['payment_link'] ?? 'n/a') . "\n";
    echo "next_action          : " . ($result['next_action'] ?? 'n/a') . "\n";
    echo "payment_id           : " . ($result['payment_id'] ?? 'n/a') . "\n";
    echo "--- raw data ---\n";
    echo json_encode($result['data'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} elseif ($mode === 'verify') {
    $reference = $argv[2] ?? null;
    if (!$reference) { echo "usage: verify <referenceOrChargeId>\n"; exit(1); }
    $orgId = '8e490ecd-13a4-45ae-8bcf-37ac3fe2b086';
    echo "--- BEFORE ---\n"; $print();
    $svc = app(PlatformPaymentService::class);
    try {
        $res = $svc->verifySubscriptionPayment($reference, $orgId);
        echo "\nVERIFY result:\n" . json_encode([
            'success'                    => $res['success'] ?? null,
            'status'                     => $res['status'] ?? null,
            'requires_manual_resolution' => $res['requires_manual_resolution'] ?? null,
            'resolution_reason'          => $res['resolution_reason'] ?? null,
            'message'                    => $res['message'] ?? null,
            'invoice_id'                 => $res['invoice']->id ?? null,
            'subscription_id'            => $res['subscription']->id ?? null,
        ], JSON_PRETTY_PRINT) . "\n";
    } catch (\Throwable $e) {
        echo "\nVERIFY THREW (" . get_class($e) . "): " . $e->getMessage() . "\n";
    }
    echo "\n--- AFTER ---\n"; $print();
} else {
    echo "--- STATE ---\n"; $print();
}
echo "\ndone\n";
