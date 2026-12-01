<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 — Specialist Registration, Identity Claiming & Account Integrity
 *
 * Builds on the Phase 1 database security foundation (commit d74ea81):
 *   - tybuel_register_definer  (NOLOGIN, BYPASSRLS) already owns identity-table
 *     INSERT/SELECT grants and is the sanctioned writer for identity rows.
 *   - tybuel_app               (LOGIN, NOBYPASSRLS) is the only application role.
 *
 * Contents
 *   1. specialist_claim_tokens — hashed, single-use, expiring claim tokens.
 *      Raw tokens are NEVER stored; only SHA-256 hashes are persisted.
 *   2. Case-insensitive unique indexes on users / specialist_accounts /
 *      portal_accounts (defense-in-depth; existing per-table UNIQUE constraints
 *      are retained). Existing case-variant duplicates abort the migration.
 *   3. enforce_identity_email_uniqueness trigger — cross-table normalized-email
 *      uniqueness as the last line of defense. No central login_identities table
 *      is introduced: identity stays distributed across the three role tables.
 *   4. register_specialist(...) — hardened SECURITY DEFINER registration that
 *      atomically creates Specialist + SpecialistAccount for a NEW identity.
 *   5. issue_specialist_claim_token(...) / redeem_specialist_claim_token(...) —
 *      the verification-gated claiming lifecycle for EXISTING profiles.
 *   6. Revocation of direct INSERT on specialist_accounts from tybuel_app/PUBLIC
 *      once every legitimate writer routes through the definer functions.
 *
 * All functions are owned by tybuel_register_definer, use a fixed
 * search_path = public, pg_temp, are REVOKEd from PUBLIC and granted EXECUTE
 * only to tybuel_app. The register definer receives NO tenant/assignment read
 * privileges — registration/claiming is identity-scoped only.
 *
 * Cross-table email locking uses a SHARED convention: a transaction-scoped
 * advisory lock keyed on hashtextextended('identity:' || lower(email), 0),
 * acquired in a dedicated statement BEFORE any cross-table existence check.
 * The PHP IdentityLock helper derives exactly the same key.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Connection requirements (superuser DDL): run with the ADMIN connection:
 *   php artisan migrate --database=pgsql_tybuel_admin
 * ─────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    /**
     * Outside tests this privileged DDL must run as the superuser admin
     * connection against the live database. The test suite provisions its own
     * database and already connects to it as an RLS-bypassing superuser, so the
     * registration/claiming schema must be created in the test database instead
     * — otherwise the application tests that route through register_specialist
     * hit a test database that never received these functions.
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    private const APP_ROLE = 'tybuel_app';
    private const REGISTER_ROLE = 'tybuel_register_definer';
    private const DEPENDENCY_ROLE = 'tybuel_dependency_definer';

    /** Shared advisory-lock identity prefix (must match App\Support\IdentityLock). */
    private const LOCK_PREFIX = 'identity:';

    public function up(): void
    {
        $this->createClaimTokenTable();
        $this->createCaseInsensitiveEmailIndexes();
        $this->createEmailUniquenessTrigger();
        $this->createRegistrationFunction();
        $this->createClaimFunctions();
        $this->revokeDirectAccountInsert();
    }

    public function down(): void
    {
        // Restore direct INSERT for tybuel_app (rollback of the lockdown).
        $this->statement(
            'GRANT INSERT ON specialist_accounts TO ' . self::APP_ROLE
        );

        foreach ([
            'redeem_specialist_claim_token(text, text)',
            'issue_specialist_claim_token(text, text, integer, integer, integer)',
            'register_specialist(text, text, text, text)',
        ] as $fn) {
            $this->statement("DROP FUNCTION IF EXISTS public.{$fn}");
        }

        $this->statement('DROP FUNCTION IF EXISTS public.enforce_identity_email_uniqueness()');

        foreach (['users', 'specialist_accounts', 'portal_accounts'] as $table) {
            $this->statement("DROP TRIGGER IF EXISTS enforce_identity_email_uniqueness ON {$table}");
        }

        $this->statement('DROP INDEX IF EXISTS users_email_lower_unique');
        $this->statement('DROP INDEX IF EXISTS specialist_accounts_email_lower_unique');
        $this->statement('DROP INDEX IF EXISTS portal_accounts_email_lower_unique');

        $this->statement('DROP TABLE IF EXISTS public.specialist_claim_tokens');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 1. Claim token table
    // ─────────────────────────────────────────────────────────────────────────

    private function createClaimTokenTable(): void
    {
        $this->statement("
            CREATE TABLE IF NOT EXISTS public.specialist_claim_tokens (
                id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                specialist_id  uuid NOT NULL REFERENCES public.specialists(id) ON DELETE CASCADE,
                email          text NOT NULL,
                token_hash     text NOT NULL,
                expires_at     timestamptz NOT NULL,
                consumed_at    timestamptz,
                invalidated_at timestamptz,
                attempts       integer NOT NULL DEFAULT 0,
                max_attempts   integer NOT NULL DEFAULT 5,
                issued_at      timestamptz NOT NULL DEFAULT now(),
                created_at     timestamptz NOT NULL DEFAULT now(),
                updated_at     timestamptz NOT NULL DEFAULT now()
            )
        ");

        $this->statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS specialist_claim_tokens_hash_unique
                ON public.specialist_claim_tokens (token_hash)'
        );
        $this->statement(
            'CREATE INDEX IF NOT EXISTS specialist_claim_tokens_lookup_idx
                ON public.specialist_claim_tokens (specialist_id, consumed_at, invalidated_at, expires_at)'
        );

        // No application reads/writes: RLS with no policy plus a full REVOKE.
        // Only the BYPASSRLS definer role (functions above) may touch this table.
        $this->statement('ALTER TABLE public.specialist_claim_tokens ENABLE ROW LEVEL SECURITY');
        $this->statement('ALTER TABLE public.specialist_claim_tokens FORCE ROW LEVEL SECURITY');

        // The setup script sets ALTER DEFAULT PRIVILEGES granting tybuel_app DML
        // on new tables; strip it here so claim tokens are unreachable by the app.
        $this->statement('REVOKE ALL ON public.specialist_claim_tokens FROM PUBLIC');
        $this->statement('REVOKE ALL ON public.specialist_claim_tokens FROM ' . self::APP_ROLE);
        $this->statement(
            'GRANT SELECT, INSERT, UPDATE ON public.specialist_claim_tokens TO ' . self::REGISTER_ROLE
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2. Case-insensitive per-table unique indexes
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create functional UNIQUE indexes over lower(email). Existing mixed-case
     * duplicates would make the index creation fail: detect them first and abort
     * with an actionable message so operators resolve them deliberately rather
     * than the migration silently corrupting identity.
     */
    private function createCaseInsensitiveEmailIndexes(): void
    {
        $duplicates = $this->conn()->select("
            SELECT 'users' AS source_table, lower(email) AS normalized_email, count(*) AS occurrences
              FROM users GROUP BY lower(email) HAVING count(*) > 1
            UNION ALL
            SELECT 'specialist_accounts', lower(email), count(*)
              FROM specialist_accounts GROUP BY lower(email) HAVING count(*) > 1
            UNION ALL
            SELECT 'portal_accounts', lower(email), count(*)
              FROM portal_accounts GROUP BY lower(email) HAVING count(*) > 1
        ");

        if (!empty($duplicates)) {
            $detail = implode('; ', array_map(
                fn ($row) => "{$row->source_table}:{$row->normalized_email} (x{$row->occurrences})",
                $duplicates
            ));
            throw new \RuntimeException(
                'Case-insensitive email uniqueness cannot be enforced — resolve these duplicate identities first: ' . $detail
            );
        }

        $this->statement('CREATE UNIQUE INDEX IF NOT EXISTS users_email_lower_unique ON users (lower(email))');
        $this->statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS specialist_accounts_email_lower_unique
                ON specialist_accounts (lower(email))'
        );
        $this->statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS portal_accounts_email_lower_unique
                ON portal_accounts (lower(email))'
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 3. Cross-table email uniqueness trigger (defense-in-depth)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Rejects any INSERT/UPDATE whose normalized email already exists in ANY of
     * the three identity tables (excluding the row being written). SECURITY
     * DEFINER, fixed search_path, read-only — the distribued identity model is
     * preserved (no central login_identities table).
     */
    private function createEmailUniquenessTrigger(): void
    {
        $this->statement("
            CREATE OR REPLACE FUNCTION public.enforce_identity_email_uniqueness()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
            DECLARE
                v_email text;
                v_collisions integer;
            BEGIN
                v_email := lower(btrim(COALESCE(NEW.email, '')));

                IF v_email = '' THEN
                    RETURN NEW;
                END IF;

                SELECT
                    (SELECT count(*) FROM users u
                      WHERE lower(u.email) = v_email
                        AND NOT (TG_TABLE_NAME = 'users' AND u.id::text = NEW.id::text))
                  + (SELECT count(*) FROM specialist_accounts sa
                      WHERE lower(sa.email) = v_email
                        AND NOT (TG_TABLE_NAME = 'specialist_accounts' AND sa.id::text = NEW.id::text))
                  + (SELECT count(*) FROM portal_accounts pa
                      WHERE lower(pa.email) = v_email
                        AND NOT (TG_TABLE_NAME = 'portal_accounts' AND pa.id::text = NEW.id::text))
                  INTO v_collisions;

                IF v_collisions > 0 THEN
                    RAISE EXCEPTION 'email identity is already registered'
                        USING ERRCODE = '23505';
                END IF;

                RETURN NEW;
            END
            \$\$
        ");

        $this->statement(
            'REVOKE ALL ON FUNCTION public.enforce_identity_email_uniqueness() FROM PUBLIC'
        );
        $this->statement(
            'GRANT EXECUTE ON FUNCTION public.enforce_identity_email_uniqueness() TO '
            . self::APP_ROLE . ', ' . self::REGISTER_ROLE
        );

        foreach (['users', 'specialist_accounts', 'portal_accounts'] as $table) {
            $this->statement("DROP TRIGGER IF EXISTS enforce_identity_email_uniqueness ON {$table}");
            $this->statement("
                CREATE TRIGGER enforce_identity_email_uniqueness
                BEFORE INSERT OR UPDATE OF email ON {$table}
                FOR EACH ROW
                EXECUTE FUNCTION public.enforce_identity_email_uniqueness()
            ");
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 4. Registration function
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Atomically creates a NEW global Specialist identity and its claimed
     * SpecialistAccount. Registration is for brand-new identities only; an
     * existing profile must be claimed through the verification-gated claim
     * flow — submitting an id/email alone never establishes ownership.
     */
    private function createRegistrationFunction(): void
    {
        $this->statement("
            CREATE OR REPLACE FUNCTION public.register_specialist(
                p_name          text,
                p_email         text,
                p_password_hash text,
                p_phone         text DEFAULT NULL
            )
            RETURNS TABLE (specialist_id uuid, account_id uuid)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
            DECLARE
                v_email       text;
                v_specialist  uuid;
                v_account     uuid;
                v_collision   boolean;
            BEGIN
                v_email := lower(btrim(COALESCE(p_email, '')));

                IF v_email = '' OR position('@' IN v_email) = 0 THEN
                    RAISE EXCEPTION 'a valid email is required' USING ERRCODE = '22023';
                END IF;

                IF p_password_hash IS NULL OR p_password_hash = '' THEN
                    RAISE EXCEPTION 'a password hash is required' USING ERRCODE = '22023';
                END IF;

                -- Dedicated statement: shared transaction-scoped identity lock,
                -- taken BEFORE the cross-table existence check.
                PERFORM pg_advisory_xact_lock(
                    hashtextextended('" . self::LOCK_PREFIX . "' || v_email, 0)
                );

                -- A global identity is unique per normalized email. Reject a
                -- collision against ANY of the three account tables, and also
                -- against an existing Specialist profile — claimed OR unclaimed.
                -- An existing profile must never spawn a second global identity,
                -- and it is never auto-claimed here: the caller is directed to the
                -- verification-gated claim flow. The same SQLSTATE is used for
                -- every collision so the response stays uniform (enumeration-safe).
                SELECT EXISTS (SELECT 1 FROM users             WHERE lower(email) = v_email)
                    OR EXISTS (SELECT 1 FROM specialist_accounts WHERE lower(email) = v_email)
                    OR EXISTS (SELECT 1 FROM portal_accounts     WHERE lower(email) = v_email)
                    OR EXISTS (SELECT 1 FROM specialists         WHERE lower(btrim(email)) = v_email)
                  INTO v_collision;

                IF v_collision THEN
                    RAISE EXCEPTION 'email is already registered' USING ERRCODE = '23505';
                END IF;

                v_specialist := gen_random_uuid();
                INSERT INTO specialists (id, name, email, phone, active, created_at, updated_at)
                VALUES (
                    v_specialist,
                    btrim(p_name),
                    v_email,
                    NULLIF(btrim(COALESCE(p_phone, '')), ''),
                    true,
                    now(),
                    now()
                );

                v_account := gen_random_uuid();
                INSERT INTO specialist_accounts
                    (id, specialist_id, email, password, is_active, created_at, updated_at)
                VALUES (
                    v_account,
                    v_specialist,
                    v_email,
                    p_password_hash,
                    true,
                    now(),
                    now()
                );

                RETURN QUERY SELECT v_specialist, v_account;
            END
            \$\$
        ");

        $this->ownAndGrant('register_specialist(text, text, text, text)');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 5. Claim token lifecycle functions
    // ─────────────────────────────────────────────────────────────────────────

    private function createClaimFunctions(): void
    {
        // 5a. Issuance --------------------------------------------------------
        $this->statement("
            CREATE OR REPLACE FUNCTION public.issue_specialist_claim_token(
                p_email            text,
                p_token_hash       text,
                p_ttl_minutes      integer DEFAULT 30,
                p_max_attempts     integer DEFAULT 5,
                p_cooldown_seconds integer DEFAULT 60
            )
            RETURNS TABLE (o_specialist_id uuid, o_stored_email text, o_issued boolean)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
            DECLARE
                v_email           text;
                v_specialist      uuid;
                v_stored_email    text;
                v_last_issued     timestamptz;
            BEGIN
                v_email := lower(btrim(COALESCE(p_email, '')));

                IF v_email = '' OR position('@' IN v_email) = 0
                   OR p_token_hash IS NULL OR p_token_hash = '' THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::text, false;
                    RETURN;
                END IF;

                PERFORM pg_advisory_xact_lock(
                    hashtextextended('" . self::LOCK_PREFIX . "' || v_email, 0)
                );

                -- Only an existing, still-unclaimed profile may be claimed. The
                -- token is bound to the STORED specialist email (never the value
                -- the caller supplied) so a claim link can only ever reach the
                -- address already on the profile.
                SELECT s.id, lower(s.email)
                  INTO v_specialist, v_stored_email
                  FROM specialists s
                 WHERE lower(s.email) = v_email
                   AND NOT EXISTS (
                       SELECT 1 FROM specialist_accounts sa WHERE sa.specialist_id = s.id
                   )
                 ORDER BY s.created_at
                 LIMIT 1;

                IF v_specialist IS NULL THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::text, false;
                    RETURN;
                END IF;

                -- Issuance rate limit: per-specialist cooldown.
                SELECT max(t.issued_at)
                  INTO v_last_issued
                  FROM specialist_claim_tokens t
                 WHERE t.specialist_id = v_specialist;

                IF v_last_issued IS NOT NULL
                   AND v_last_issued > now() - make_interval(secs => p_cooldown_seconds) THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::text, false;
                    RETURN;
                END IF;

                -- A new token invalidates every outstanding active token.
                UPDATE specialist_claim_tokens
                   SET invalidated_at = now(), updated_at = now()
                 WHERE specialist_id = v_specialist
                   AND consumed_at IS NULL
                   AND invalidated_at IS NULL;

                INSERT INTO specialist_claim_tokens
                    (id, specialist_id, email, token_hash, expires_at,
                     max_attempts, issued_at, created_at, updated_at)
                VALUES (
                    gen_random_uuid(),
                    v_specialist,
                    v_stored_email,
                    p_token_hash,
                    now() + make_interval(mins => p_ttl_minutes),
                    p_max_attempts,
                    now(),
                    now(),
                    now()
                );

                RETURN QUERY SELECT v_specialist, v_stored_email, true;
            END
            \$\$
        ");

        $this->ownAndGrant('issue_specialist_claim_token(text, text, integer, integer, integer)');

        // 5b. Redemption ------------------------------------------------------
        $this->statement("
            CREATE OR REPLACE FUNCTION public.redeem_specialist_claim_token(
                p_token_hash    text,
                p_password_hash text
            )
            RETURNS TABLE (o_specialist_id uuid, o_account_id uuid)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS \$\$
            DECLARE
                v_token      specialist_claim_tokens%ROWTYPE;
                v_account    uuid;
                v_has_account boolean;
            BEGIN
                -- Rejection is a uniform EMPTY result, never an exception. A
                -- normal return lets the attempt counter below commit, so
                -- repeated presentations are genuinely rate-limited instead of
                -- being rolled back together with the error.
                IF p_token_hash IS NULL OR p_token_hash = ''
                   OR p_password_hash IS NULL OR p_password_hash = '' THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::uuid;
                    RETURN;
                END IF;

                SELECT * INTO v_token
                  FROM specialist_claim_tokens
                 WHERE token_hash = p_token_hash
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::uuid;
                    RETURN;
                END IF;

                -- Redemption rate limit: every presentation of an existing
                -- token is counted and persisted.
                UPDATE specialist_claim_tokens
                   SET attempts = attempts + 1, updated_at = now()
                 WHERE id = v_token.id;

                IF v_token.consumed_at IS NOT NULL
                   OR v_token.invalidated_at IS NOT NULL
                   OR v_token.expires_at <= now() THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::uuid;
                    RETURN;
                END IF;

                IF v_token.attempts + 1 > v_token.max_attempts THEN
                    UPDATE specialist_claim_tokens
                       SET invalidated_at = now(), updated_at = now()
                     WHERE id = v_token.id;
                    RETURN QUERY SELECT NULL::uuid, NULL::uuid;
                    RETURN;
                END IF;

                SELECT EXISTS (
                    SELECT 1 FROM specialist_accounts WHERE specialist_id = v_token.specialist_id
                ) INTO v_has_account;

                IF v_has_account THEN
                    RETURN QUERY SELECT NULL::uuid, NULL::uuid;
                    RETURN;
                END IF;

                -- Possession of the emailed token is the verification: the account
                -- is created only here, atomically with token consumption.
                v_account := gen_random_uuid();
                INSERT INTO specialist_accounts
                    (id, specialist_id, email, password, email_verified_at, is_active, created_at, updated_at)
                VALUES (
                    v_account,
                    v_token.specialist_id,
                    lower(v_token.email),
                    p_password_hash,
                    now(),
                    true,
                    now(),
                    now()
                );

                UPDATE specialist_claim_tokens
                   SET consumed_at = now(), updated_at = now()
                 WHERE id = v_token.id;

                RETURN QUERY SELECT v_token.specialist_id, v_account;
            END
            \$\$
        ");

        $this->ownAndGrant('redeem_specialist_claim_token(text, text)');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 6. Lock down direct account creation
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * With every legitimate SpecialistAccount writer routed through the
     * registration/claiming definer functions, the application role no longer
     * needs INSERT on specialist_accounts. The register definer keeps its
     * INSERT (it is the sanctioned writer); the app role loses it.
     */
    private function revokeDirectAccountInsert(): void
    {
        $this->statement('REVOKE INSERT ON specialist_accounts FROM ' . self::APP_ROLE);
        $this->statement('REVOKE INSERT ON specialist_accounts FROM PUBLIC');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Transfer ownership of a SECURITY DEFINER function to the isolated register
     * definer role, strip PUBLIC execution and grant EXECUTE only to the app role.
     */
    private function ownAndGrant(string $signature): void
    {
        $this->statement(
            "ALTER FUNCTION public.{$signature} OWNER TO " . self::REGISTER_ROLE
        );
        $this->statement("REVOKE ALL ON FUNCTION public.{$signature} FROM PUBLIC");
        $this->statement(
            "GRANT EXECUTE ON FUNCTION public.{$signature} TO " . self::APP_ROLE
        );
    }

    private function conn(): \Illuminate\Database\ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function statement(string $sql): void
    {
        $this->conn()->statement($sql);
    }
};
