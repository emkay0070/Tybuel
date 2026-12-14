<?php
/**
 * FW-3 — discover principals to authenticate for requirements #4 (specialist
 * workspace) and #5 (Platform Owner admin UI). Sandbox only.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;

$c = TenantBootstrap::connectionName();
echo "conn: {$c}\n\n";

echo "=== USERS ===\n";
foreach (DB::connection($c)->table('users')->get() as $u) {
    echo "  {$u->id} email={$u->email} platform_role=" . ($u->platform_role ?? 'NULL')
        . " pw_set=" . (!empty($u->password) ? 'Y' : 'N') . "\n";
}

echo "\n=== SPECIALIST ACCOUNTS ===\n";
foreach (DB::connection($c)->table('specialist_accounts')->limit(30)->get() as $a) {
    echo "  {$a->id} email=" . ($a->email ?? 'NULL') . " specialist_id=" . ($a->specialist_id ?? 'NULL')
        . " pw_set=" . (!empty($a->password) ? 'Y' : 'N') . "\n";
}

echo "\n=== PORTAL ACCOUNTS ===\n";
foreach (DB::connection($c)->table('portal_accounts')->limit(10)->get() as $p) {
    echo "  {$p->id} email=" . ($p->email ?? 'NULL') . " pw_set=" . (!empty($p->password) ? 'Y' : 'N') . "\n";
}

echo "\n=== SETTLED SPECIALIST INVOICES ===\n";
foreach (DB::connection($c)->table('specialist_invoices')->where('status', 'paid')->orderByDesc('updated_at')->limit(10)->get() as $i) {
    echo "  {$i->id} #{$i->invoice_number} status={$i->status} specialist=" . ($i->specialist_id ?? 'NULL')
        . " total={$i->total} {$i->currency} paid_at=" . ($i->paid_at ?? 'NULL') . "\n";
}

echo "\n=== SETTLED ORG INVOICES ===\n";
foreach (DB::connection($c)->table('invoices')->whereIn('status', ['paid', 'settled'])->orderByDesc('updated_at')->limit(10)->get() as $i) {
    echo "  {$i->id} #" . ($i->invoice_number ?? '?') . " status={$i->status} org=" . ($i->organization_id ?? 'NULL')
        . " total={$i->total} {$i->currency}\n";
}
echo "\ndone\n";
