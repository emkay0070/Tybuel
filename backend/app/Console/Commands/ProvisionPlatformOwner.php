<?php

namespace App\Console\Commands;

use App\Domain\Platform\PlatformRole;
use App\Models\User;
use App\Services\PlatformAuthorizationService;
use App\Support\IdentityLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Provision or recover an authorized TYBUEL Platform Owner account.
 *
 * Security properties:
 *  - Platform authority is NEVER assigned by this command. It remains derived
 *    exclusively from config/platform.php (PLATFORM_OWNERS), so no second role
 *    system is introduced and no role escalation is possible.
 *  - The command refuses to operate on any identity that is not already listed
 *    in PLATFORM_OWNERS, and never creates a duplicate Owner account.
 *  - The password is entered interactively (hidden) and confirmed, or supplied
 *    on STDIN for authorized local automation. It is never hardcoded, logged,
 *    nor exposed through any HTTP endpoint.
 *  - Hashing uses Laravel's supported hasher; email verification and account
 *    history are preserved.
 */
class ProvisionPlatformOwner extends Command
{
    protected $signature = 'platform:provision-owner
        {email? : The Platform Owner email address (defaults to the first configured PLATFORM_OWNERS entry)}
        {--password-stdin : Read the new password from STDIN instead of prompting (authorized local provisioning)}
        {--force : Skip the explicit confirmation prompt when modifying an existing account}';

    protected $description = 'Provision or recover an authorized TYBUEL Platform Owner account (PLATFORM_OWNERS authority)';

    public function handle(PlatformAuthorizationService $platformAuth): int
    {
        $email = IdentityLock::normalize($this->argument('email') ?: $this->defaultOwnerEmail());

        if ($email === '') {
            $this->error('No email supplied and PLATFORM_OWNERS is empty. Nothing to do.');

            return self::FAILURE;
        }

        if (! $this->isConfiguredPlatformOwner($email)) {
            $this->error("Refused: {$email} is not listed in PLATFORM_OWNERS.");
            $this->line('Platform authority is owned by the PLATFORM_OWNERS configuration. Add the address there first (delegated administration is PO-4).');

            return self::FAILURE;
        }

        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            return $this->provisionNewOwner($email, $platformAuth);
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['User ID', $user->id],
                ['Email', $user->email],
                ['Status', (string) $user->status],
                ['Email verified', $user->hasVerifiedEmail() ? 'yes' : 'no'],
                ['Platform role', (string) $platformAuth->resolvePlatformRole($user)],
            ]
        );

        if (! $this->option('force')) {
            $confirmed = $this->confirm(
                "This will REPLACE the password of the existing account {$email} and revoke all of its authentication tokens. Continue?",
                false
            );

            if (! $confirmed) {
                $this->warn('Aborted. No changes were made.');

                return self::FAILURE;
            }
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        // Query-builder write so Laravel hashes exactly once (the model's
        // `hashed` cast would otherwise double-hash an already-hashed value).
        // The email column is untouched, so the model's email-dirty hook never
        // clears existing verification.
        //
        // Tokens are revoked through the table (not the morphMany relation)
        // because personal_access_tokens.tokenable_id is a string column while
        // a User's primary key is an integer — an integer bind fails on
        // PostgreSQL.
        $revoked = DB::transaction(function () use ($user, $password) {
            DB::table('users')->where('id', $user->id)->update([
                'password' => Hash::make($password),
                'updated_at' => now(),
            ]);

            return DB::table('personal_access_tokens')
                ->where('tokenable_type', $user->getMorphClass())
                ->where('tokenable_id', (string) $user->id)
                ->delete();
        });

        $fresh = $user->fresh();

        $this->info("Password updated for {$email}.");
        $this->line("Authentication tokens revoked: {$revoked}");
        $this->line('Email verification preserved: '.($fresh && $fresh->hasVerifiedEmail() ? 'yes' : 'no'));
        $this->line('Platform authority preserved: '.(string) $platformAuth->resolvePlatformRole($fresh));

        return self::SUCCESS;
    }

    private function provisionNewOwner(string $email, PlatformAuthorizationService $platformAuth): int
    {
        // Guard the shared cross-table identity space: if the address already
        // belongs to a customer or specialist identity, creating a User would
        // collide with, or silently shadow, another identity.
        if (IdentityLock::exists($email)) {
            $this->error("Refused: {$email} already exists as a customer or specialist identity. No account was created.");

            return self::FAILURE;
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $user = new User([
            'name' => 'Platform Owner',
            'email' => $email,
            // Eloquent hashes this exactly once via the `hashed` cast.
            'password' => $password,
            'status' => 'registered',
        ]);
        $user->email_verified_at = now();
        $user->save();

        $this->info("Created Platform Owner account {$email} (User ID {$user->id}).");
        $this->line('Email verification: verified');
        $this->line('Platform authority: '.(string) $platformAuth->resolvePlatformRole($user->fresh()));

        return self::SUCCESS;
    }

    /**
     * @return string|null The new password, or null when entry was refused/aborted.
     */
    private function resolvePassword(): ?string
    {
        if ($this->option('password-stdin')) {
            $line = fgets(STDIN);
            $password = $line === false ? '' : rtrim($line, "\r\n");

            if ($password === '') {
                $this->error('Refused: no password received on STDIN. No changes were made.');

                return null;
            }

            return $password;
        }

        $password = (string) $this->secret('New Platform Owner password (hidden)');
        if ($password === '') {
            $this->error('Refused: password cannot be empty. No changes were made.');

            return null;
        }

        if (strlen($password) < 12) {
            $this->error('Refused: password must be at least 12 characters. No changes were made.');

            return null;
        }

        $confirmation = (string) $this->secret('Confirm new Platform Owner password');
        if ($password !== $confirmation) {
            $this->error('Refused: password confirmation did not match. No changes were made.');

            return null;
        }

        return $password;
    }

    private function defaultOwnerEmail(): string
    {
        $emails = config('platform.roles.'.PlatformRole::PLATFORM_OWNER, []);

        return is_array($emails) && $emails !== [] ? (string) $emails[0] : '';
    }

    private function isConfiguredPlatformOwner(string $email): bool
    {
        $emails = config('platform.roles.'.PlatformRole::PLATFORM_OWNER, []);
        if (! is_array($emails)) {
            return false;
        }

        $normalized = array_map(fn ($e) => IdentityLock::normalize($e), $emails);

        return in_array($email, $normalized, true);
    }
}
