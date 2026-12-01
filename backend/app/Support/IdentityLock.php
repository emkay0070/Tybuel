<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * IdentityLock — shared cross-table email identity lock (Phase 3).
 *
 * Normalized e-mail addresses are the natural key that spans the three
 * distributed identity tables (users, specialist_accounts, portal_accounts).
 * Because identity is intentionally NOT centralized in a single
 * login_identities table, two concurrent registrations for the same address
 * could each pass their own per-table uniqueness check and both commit — one
 * per table. A PostgreSQL transaction-scoped advisory lock keyed on the
 * normalized address serializes every identity-creating critical section so
 * the cross-table existence check and the insert are mutually exclusive.
 *
 * The lock key is derived exactly as the database definer functions derive it:
 *
 *     hashtextextended('identity:' || lower(btrim(email)), 0)
 *
 * Any PHP-level account-creation path that does NOT route through a definer
 * function (e.g. PortalAccount / User creation) must:
 *
 *   1. open a transaction,
 *   2. call IdentityLock::acquire() in its own dedicated statement,
 *   3. run the cross-table existence check, then
 *   4. insert.
 *
 * Advisory locks are session/transaction scoped: acquire() is only meaningful
 * inside an open transaction, and it is released automatically when the
 * transaction ends. The database uniqueness trigger remains the last line of
 * defense if a caller ever forgets.
 */
class IdentityLock
{
    /** Must match the LOCK_PREFIX const in the Phase 3 migration. */
    public const PREFIX = 'identity:';

    /**
     * Canonical, case-insensitive e-mail normalization. Mirrors the SQL
     * `lower(btrim(email))` used by every definer function and trigger.
     */
    public static function normalize(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    /**
     * Acquire the transaction-scoped advisory lock for the given address on the
     * active connection. MUST be called inside an open transaction so the lock
     * spans the subsequent existence check and insert.
     */
    public static function acquire(string $email, ?string $connection = null): void
    {
        $conn = DB::connection($connection);

        // Dedicated statement (not folded into the check) as required by the
        // approved design: the lock is taken before any cross-table read.
        $conn->selectOne(
            'SELECT pg_advisory_xact_lock(hashtextextended(?::text, 0))',
            [self::PREFIX . self::normalize($email)]
        );
    }

    /**
     * Cross-table normalized-email existence check. Evaluated on the caller's
     * connection (RLS applies) — the definer registration function performs its
     * own privileged equivalent internally.
     */
    public static function exists(string $email, ?string $connection = null): bool
    {
        $email = self::normalize($email);

        $row = DB::connection($connection)->selectOne(
            'SELECT '
            . 'EXISTS (SELECT 1 FROM users             WHERE lower(email) = ?) '
            . 'OR EXISTS (SELECT 1 FROM specialist_accounts WHERE lower(email) = ?) '
            . 'OR EXISTS (SELECT 1 FROM portal_accounts      WHERE lower(email) = ?) AS collision',
            [$email, $email, $email]
        );

        return (bool) ($row->collision ?? false);
    }
}
