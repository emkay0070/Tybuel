<?php
/**
 * FW-3 — sandbox credential setup for ISOLATED TEST ACCOUNTS ONLY.
 *
 * Safety contract (do not weaken):
 *   1. Only the identities listed in $TEST_IDENTITIES may be touched. Every
 *      other identity — in particular a real or production account — is never
 *      resolved and never written.
 *   2. Writing credentials requires explicit authorization on the command line
 *      (--authorize). Without it this harness only reports and exits non-zero.
 *   3. The test credential is not hard-coded here. It is read from the
 *      FW3_TEST_PASSWORD environment variable and is never printed.
 *   4. Test identities must be provisioned as isolated test accounts. Missing
 *      identities are reported, never created, so a test can never silently
 *      depend on a real account being repurposed.
 *
 * Why: an earlier revision of this file overwrote the real platform owner
 * account (owner@tybuel.io) password without authorization, which broke owner
 * sign-in. Real accounts are read-only from here on; exercising the platform
 * owner path against a test identity requires that identity to be added to
 * PLATFORM_OWNERS deliberately, never by overwriting a real account.
 *
 * Usage:
 *   php backend/scratch/fw3_auth_setup.php                       # report only
 *   FW3_TEST_PASSWORD=... php backend/scratch/fw3_auth_setup.php --authorize
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Isolated test identities. Never add a real account here. */
const TEST_IDENTITIES = [
    'users'               => 'fw3.owner@tybuel.test',
    'specialist_accounts' => 'fw3.specialist@tybuel.test',
];

$authorized  = in_array('--authorize', $argv ?? [], true);
$testPassword = (string) getenv('FW3_TEST_PASSWORD');
$connection  = TenantBootstrap::connectionName();

echo "FW-3 test-credential harness (isolated test accounts only)\n";
echo "connection={$connection}\n";
echo 'authorized=' . ($authorized ? 'yes' : 'no') . "\n";

if ($authorized && $testPassword === '') {
    fwrite(STDERR, "Refused: --authorize requires FW3_TEST_PASSWORD to be set.\n");
    exit(2);
}

$exitCode = 0;

foreach (TEST_IDENTITIES as $table => $email) {
    $account = DB::connection($connection)->table($table)
        ->whereRaw('lower(email) = ?', [$email])
        ->first();

    if (! $account) {
        echo "[{$table}] {$email}: MISSING - provision this isolated test account first; skipped.\n";
        $exitCode = 1;
        continue;
    }

    if (! $authorized) {
        echo "[{$table}] {$email}: found id={$account->id} - unchanged (pass --authorize to write).\n";
        continue;
    }

    $attributes = [
        'password'   => Hash::make($testPassword),
        'updated_at' => now(),
    ];

    if ($table === 'users') {
        $attributes['email_verified_at'] = $account->email_verified_at ?? now();
    } else {
        $attributes['is_active'] = true;
    }

    DB::connection($connection)->table($table)->where('id', $account->id)->update($attributes);
    echo "[{$table}] {$email}: test credential written (id={$account->id}).\n";
}

echo "done\n";
exit($exitCode);
