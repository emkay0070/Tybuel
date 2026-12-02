<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One canonical (live) subscription per Organization.
 *
 * A blanket UNIQUE(organization_id) would forbid the historical subscription
 * rows that billing history depends on. Instead this is a PARTIAL unique index:
 * at most one subscription may be in a live state (trialing, active, past_due)
 * per Organization, while any number of terminal (cancelled, expired) rows are
 * retained for history and audit.
 *
 * Lifecycle mapping:
 *   • trialing / active / past_due → live, exactly one allowed.
 *   • cancelled / expired          → terminal/historical, unlimited.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Connection: index DDL runs as the postgres superuser.
 *   php artisan migrate --database=pgsql_tybuel_admin
 * ─────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    /**
     * Admin (superuser) connection for DDL. Never run this as tybuel_app.
     */
    protected $connection = 'pgsql_tybuel_admin';

    /**
     * See 2026_12_03_000001: the schema must also be created in the test
     * database, which connects as an RLS-bypassing superuser.
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        DB::connection($this->connection)->statement(
            "CREATE UNIQUE INDEX IF NOT EXISTS subscriptions_organization_live_unique
                ON subscriptions (organization_id)
                WHERE status IN ('trialing', 'active', 'past_due')"
        );
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement(
            'DROP INDEX IF EXISTS subscriptions_organization_live_unique'
        );
    }
};
