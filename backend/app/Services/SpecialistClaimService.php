<?php

namespace App\Services;

use App\Support\IdentityLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * SpecialistClaimService — verification-gated claiming of an EXISTING specialist
 * profile.
 *
 * Lifecycle (all enforced by the SECURITY DEFINER functions owned by
 * tybuel_register_definer):
 *   - A cryptographically secure random token is generated here; only its
 *     SHA-256 digest is persisted (never the raw token, never plaintext).
 *   - The token is bound to the specialist id and the e-mail ALREADY STORED on
 *     the profile — a claim link can only ever reach the address on record.
 *   - Issuance is rate-limited (per-specialist cooldown) and invalidates any
 *     previously outstanding token.
 *   - Redemption is single-use, expiring and attempt-limited; the
 *     SpecialistAccount is created only on redemption (proof of e-mail
 *     possession) and atomically with token consumption.
 *
 * requestClaim() is enumeration-safe: identical outward behaviour whether or
 * not the supplied address matches an unclaimed profile.
 */
class SpecialistClaimService
{
    public const TTL_MINUTES = 30;
    public const MAX_ATTEMPTS = 5;
    public const COOLDOWN_SECONDS = 60;

    private EmailProvider $emailProvider;

    public function __construct(EmailProvider $emailProvider)
    {
        $this->emailProvider = $emailProvider;
    }

    /**
     * Issue (and deliver) a claim token for an existing unclaimed profile.
     * Returns void and never reveals whether the address matched anything.
     */
    public function requestClaim(string $email, ?string $connection = null): void
    {
        $connection = $connection ?? DB::getDefaultConnection();
        $normalizedEmail = IdentityLock::normalize($email);

        // 256 bits of CSPRNG entropy; only the digest is sent to the database.
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        try {
            $row = DB::connection($connection)->transaction(function () use (
                $connection,
                $normalizedEmail,
                $tokenHash
            ) {
                return DB::connection($connection)->selectOne(
                    'SELECT * FROM issue_specialist_claim_token(?, ?, ?, ?, ?)',
                    [
                        $normalizedEmail,
                        $tokenHash,
                        self::TTL_MINUTES,
                        self::MAX_ATTEMPTS,
                        self::COOLDOWN_SECONDS,
                    ]
                );
            });
        } catch (\Throwable $e) {
            // Never surface a distinguishing failure to the caller.
            Log::warning('Specialist claim token issuance failed', [
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($row && ($row->o_issued ?? false)) {
            $this->deliverClaimToken((string) $row->o_stored_email, $rawToken);
        }
    }

    /**
     * Redeem a claim token: prove e-mail possession (the token) and set the
     * password. The SpecialistAccount is created atomically with consumption.
     *
     * @return array{specialist_id: string, account_id: string}
     *
     * @throws ValidationException on any invalid / expired / consumed / already
     *         claimed token — always with the same uniform message.
     */
    public function redeemClaim(string $rawToken, string $password, ?string $connection = null): array
    {
        $connection = $connection ?? DB::getDefaultConnection();
        $tokenHash = hash('sha256', trim($rawToken));
        $passwordHash = Hash::make($password);

        try {
            $row = DB::connection($connection)->transaction(function () use (
                $connection,
                $tokenHash,
                $passwordHash
            ) {
                return DB::connection($connection)->selectOne(
                    'SELECT * FROM redeem_specialist_claim_token(?, ?)',
                    [$tokenHash, $passwordHash]
                );
            });
        } catch (QueryException $e) {
            if ($this->isIdentityConflict($e)) {
                throw $this->rejection();
            }

            throw $e;
        }

        if (!$row || !$row->o_specialist_id || !$row->o_account_id) {
            throw $this->rejection();
        }

        return [
            'specialist_id' => (string) $row->o_specialist_id,
            'account_id'    => (string) $row->o_account_id,
        ];
    }

    /**
     * Deliver the claim link to the e-mail stored on the profile. The raw token
     * is never logged or otherwise persisted.
     */
    private function deliverClaimToken(string $to, string $rawToken): void
    {
        $frontendUrl = rtrim(
            (string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')),
            '/'
        );
        $claimUrl = $frontendUrl . '/specialist-portal/claim?token=' . urlencode($rawToken);

        $message = "You requested to claim your Yo.Salon specialist profile.\n\n"
            . "Open the link below to verify this e-mail address and set your password:\n\n"
            . $claimUrl . "\n\n"
            . 'This link expires in ' . self::TTL_MINUTES . ' minutes and can only be used once. '
            . 'If you did not request this, you can safely ignore this e-mail.';

        $this->emailProvider->send(
            $to,
            'Claim your Yo.Salon specialist profile',
            $message
        );
    }

    /**
     * A concurrent identity conflict (e.g. the same address was registered or
     * claimed elsewhere) is reported as a uniform rejection, not a leak.
     */
    private function isIdentityConflict(QueryException $e): bool
    {
        return in_array($e->errorInfo[0] ?? null, ['22023', '23505'], true);
    }

    private function rejection(): ValidationException
    {
        return ValidationException::withMessages([
            'token' => ['This claim link is invalid or has expired.'],
        ]);
    }
}
