<?php

namespace App\Services;

use App\Support\IdentityLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * SpecialistRegistrationService — the ONLY sanctioned way to create a brand-new
 * global Specialist identity together with its SpecialistAccount.
 *
 * The application role no longer holds INSERT on specialist_accounts (Phase 3);
 * creation is delegated to the hardened SECURITY DEFINER function
 * register_specialist(), owned by tybuel_register_definer, which:
 *   - normalizes the e-mail and rejects malformed input,
 *   - takes the shared transaction-scoped identity advisory lock,
 *   - performs the cross-table existence check, and
 *   - inserts the Specialist and SpecialistAccount atomically.
 *
 * Registration is for NEW identities only. An identity that already exists
 * (and is therefore potentially owned by somebody else) must be claimed through
 * SpecialistClaimService — supplying an id/email/name/phone alone never
 * establishes ownership.
 */
class SpecialistRegistrationService
{
    /**
     * @return array{specialist_id: string, account_id: string, email: string}
     *
     * @throws ValidationException when the address already belongs to an identity.
     */
    public function register(
        string $name,
        string $email,
        string $password,
        ?string $phone = null,
        ?string $connection = null
    ): array {
        $connection = $connection ?? DB::getDefaultConnection();
        $normalizedEmail = IdentityLock::normalize($email);
        $name = trim($name);
        $phone = $phone !== null && trim($phone) !== '' ? trim($phone) : null;

        // Hash outside the transaction — bcrypt is deliberately slow and must
        // not extend the window during which the identity lock is held.
        $passwordHash = Hash::make($password);

        try {
            $row = DB::connection($connection)->transaction(function () use (
                $connection,
                $name,
                $normalizedEmail,
                $passwordHash,
                $phone
            ) {
                return DB::connection($connection)->selectOne(
                    'SELECT * FROM register_specialist(?, ?, ?, ?)',
                    [$name, $normalizedEmail, $passwordHash, $phone]
                );
            });
        } catch (QueryException $e) {
            if ($this->isDuplicateIdentity($e)) {
                // Uniform and enumeration-safe: the same message is returned
                // whether the address belongs to a customer, another account, or an
                // existing (claimed or unclaimed) specialist profile. An existing
                // profile is never auto-claimed here — the person is directed to
                // the claim-verification flow instead.
                throw ValidationException::withMessages([
                    'email' => [
                        'This email is already registered. If it is your specialist profile, '
                        . 'request a verification link to claim it.',
                    ],
                ]);
            }

            throw $e;
        }

        if (!$row || !$row->specialist_id || !$row->account_id) {
            throw new \RuntimeException('Specialist registration did not return an identity.');
        }

        // Grant the newly registered Specialist their one-time 30-day no-card trial.
        app(SpecialistSubscriptionService::class)->startTrialForNewSpecialist(
            (string) $row->specialist_id,
            $connection
        );

        return [
            'specialist_id' => (string) $row->specialist_id,
            'account_id'    => (string) $row->account_id,
            'email'         => $normalizedEmail,
        ];
    }

    /**
     * The definer function and the cross-table trigger both raise SQLSTATE
     * 23505 for a duplicate identity; the per-table unique index raises it too.
     */
    private function isDuplicateIdentity(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '23505';
    }
}
