<?php
/**
 * PO-5 browser acceptance — restricted-role test identity provisioner (LOCAL DEV ONLY).
 *
 * Creates the second, deliberately narrow identity used to verify that the
 * Platform workspace is permission-aware: a `support` delegate sees only the
 * modules its effective permissions allow, and gated modules refuse server-side.
 *
 * Hard safety contract:
 *  - `owner@tybuel.io` is never a target and is refused explicitly;
 *  - only `po5-support@tybuel.test` and its own assignment row are written;
 *  - no grants are made here — the role's own capability set is used as-is.
 *
 * Usage:  php scratch/po5_limited_identity.php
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

const EMAIL = 'po5-support@tybuel.test';
const OWNER_EMAIL = 'owner@tybuel.io';
const ROLE = 'support';
const LOCAL_PASSWORD = 'Po5-Support-Local-Only-2026!';

if (strtolower(EMAIL) === strtolower(OWNER_EMAIL)) {
    fwrite(STDERR, "Refused: target must not be the Platform Owner.\n");
    exit(2);
}

$user = User::query()->whereRaw('lower(email) = ?', [EMAIL])->first();

if ($user === null) {
    $user = new User([
        'name'     => 'PO-5 Support Probe',
        'email'    => EMAIL,
        'password' => LOCAL_PASSWORD,
        'status'   => 'active',
    ]);
    $user->forceFill(['email_verified_at' => now()])->save();
    $created = true;
} else {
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
        'last_reason'  => 'PO-5 permission-awareness check (isolated local identity)',
    ]);
} elseif ($assignment->status !== PlatformAdminAssignment::STATUS_ACTIVE) {
    $assignment->update([
        'status'       => PlatformAdminAssignment::STATUS_ACTIVE,
        'activated_at' => $assignment->activated_at ?? now(),
        'last_reason'  => 'PO-5 permission-awareness check — reactivated isolated local identity',
    ]);
}

$resolved = app(PlatformAuthorizationService::class)->resolvePlatformRole($user);
$caps = app(PlatformAuthorizationService::class)->effectiveCapabilities($user);

printf("created=%s\n", $created ? 'yes' : 'reused');
printf("user_id=%s\n", $user->id);
printf("email=%s\n", $user->email);
printf("assignment_status=%s\n", $assignment->status);
printf("resolved_platform_role=%s\n", $resolved ?? 'NONE');
printf("granted_permission_count=%d\n", count(array_filter((array) $caps)));
printf("password=Po5-Support-Local-Only-2026!\n");
echo "owner_account_touched=no\n";
