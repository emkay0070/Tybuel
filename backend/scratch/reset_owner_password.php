<?php
/**
 * Password-reset worker for the existing Platform Owner account.
 *
 * Invoked only by reset_owner_password.ps1, which supplies the new password on
 * STDIN after a hidden local prompt. The password must never arrive through
 * command-line arguments, environment variables, files, or log output, and is
 * never echoed or persisted by this script.
 *
 * Preservation contract: only users.password is rewritten. Account identity,
 * email, email verification, platform-owner authority, permissions and
 * administrative history are untouched. Existing authentication tokens for the
 * account are revoked in the same transaction.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\PlatformAuthorizationService;
use App\Support\IdentityLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$email = 'owner@tybuel.io';

$stdin = fopen('php://stdin', 'rb');
$line = $stdin ? fgets($stdin) : false;
if ($stdin) {
    fclose($stdin);
}
$password = $line === false ? '' : rtrim($line, "\r\n");

if ($password === '') {
    fwrite(STDERR, "Refused: no password received on stdin. No changes made.\n");
    exit(2);
}

$user = User::whereRaw('lower(email) = ?', [IdentityLock::normalize($email)])->first();

if (! $user) {
    // Defensive: never fabricate the account, and never touch another identity.
    fwrite(STDERR, "Refused: {$email} not found. No changes made.\n");
    exit(3);
}

$verifiedBefore = $user->email_verified_at;
$roleBefore = app(PlatformAuthorizationService::class)->resolvePlatformRole($user);

[$tokensRevoked] = DB::transaction(function () use ($user, $password) {
    // Query builder (not Eloquent): the User model casts 'password' => 'hashed',
    // so the hash must be produced here explicitly and written as-is.
    DB::table('users')->where('id', $user->id)->update([
        'password'   => Hash::make($password),
        'updated_at' => now(),
    ]);

    return [$user->tokens()->delete()];
});

$user->refresh();

printf("account=%s id=%s\n", $email, $user->id);
echo "password=updated\n";
printf("email_verification=%s\n", $user->email_verified_at && $verifiedBefore ? 'preserved' : 'CHANGED');
printf("platform_authority=%s\n", app(PlatformAuthorizationService::class)->resolvePlatformRole($user) ?? 'none');
printf("authority_before=%s\n", $roleBefore ?? 'none');
printf("tokens_revoked=%d\n", $tokensRevoked);
echo "identity_and_permissions=untouched\n";
