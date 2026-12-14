<?php
/**
 * PO-5 browser acceptance — isolated test identity provisioner (LOCAL DEV ONLY).
 *
 * Creates or refreshes a dedicated, non-production acceptance identity used
 * solely for the PO-5 integrated workspace browser pass.
 *
 * Hard safety contract enforced here:
 *  - `owner@tybuel.io` (PLATFORM_OWNERS bootstrap) is never read for mutation
 *    and is explicitly refused as a target;
 *  - only the single `po5-acceptance@tybuel.test` account and its own
 *    `platform_admin_assignments` row are written;
 *  - no other user, role, permission, setting or commercial record is touched.
 *
 * Usage:  php scratch/po5_browser_identity.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\PlatformAdminAssignment;
use App\Models\User;
use App\Services\PlatformAuthorizationService;

const EMAIL = 'po5-acceptance@tybuel.test';
const OWNER_EMAIL = 'owner@tybuel.io';
const ROLE = 'platform_super_admin';
const LOCAL_PASSWORD = 'Po5-Acceptance-Local-Only-2026!';

if (strtolower(EMAIL) === strtolower(OWNER_EMAIL)) {
    fwrite(STDERR, "Refused: target must not be the Platform Owner.\n");
    exit(2);
}

$user = User::query()->whereRaw('lower(email) = ?', [EMAIL])->first();

if ($user === null) {
    $user = new User([
        'name'     => 'PO-5 Acceptance',
        'email'    => EMAIL,
        'password' => LOCAL_PASSWORD,
        'status'   => 'active',
    ]);
    // email_verified_at is outside the fillable set by design; force-fill it
    // so the Platform Gate's verified-identity requirement is satisfied.
    $user->forceFill(['email_verified_at' => now()])->save();
    $created = true;
} else {
    // Refresh only what the acceptance run needs; never reassign identity.
    $user->forceFill([
        'status'            => 'active',
        'email_verified_at' => $user->email_verified_at ?? now(),
        'password'          => LOCAL_PASSWORD,
    ])->save();
    $created = false;
}

$assignment = PlatformAdminAssignment::query()
    ->where('user_id', $user->id)
    ->where('role', ROLE)
    ->first();

if ($assignment === null) {
    $assignment = PlatformAdminAssignment::create([
        'user_id'      => $user->id,
        'role'         => ROLE,
        'status'       => PlatformAdminAssignment::STATUS_ACTIVE,
        'activated_at' => now(),
        'last_reason'  => 'PO-5 integrated workspace acceptance run (isolated local identity)',
    ]);
} elseif ($assignment->status !== PlatformAdminAssignment::STATUS_ACTIVE) {
    $assignment->update([
        'status'       => PlatformAdminAssignment::STATUS_ACTIVE,
        'activated_at' => $assignment->activated_at ?? now(),
        'last_reason'  => 'PO-5 acceptance run — reactivated isolated local identity',
    ]);
}

$resolved = app(PlatformAuthorizationService::class)->resolvePlatformRole($user);

printf("created=%s\n", $created ? 'yes' : 'reused');
printf("user_id=%s\n", $user->id);
printf("email=%s\n", $user->email);
printf("email_verified=%s\n", $user->email_verified_at ? 'yes' : 'NO');
printf("business_status=%s\n", $user->status);
printf("assignment_status=%s\n", $assignment->status);
printf("resolved_platform_role=%s\n", $resolved ?? 'NONE');
printf("password=Po5-Acceptance-Local-Only-2026!\n");
echo "owner_account_touched=no\n";
