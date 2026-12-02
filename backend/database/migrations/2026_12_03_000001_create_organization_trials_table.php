<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Durable one-time trial consumption, owned by the Organization.
 *
 * Design intent
 * ─────────────
 * Trial eligibility must NOT be derivable from the Subscription row: a
 * subscription can be deleted or can expire, and either must not restore
 * eligibility. This table therefore records trial consumption independently.
 *
 *   • UNIQUE(organization_id)  — an Organization may consume exactly one trial,
 *                                permanently.
 *   • subscription_id nullable — set NULL when the Subscription is deleted so
 *                                the consumption record outlives the
 *                                subscription (referential integrity preserved
 *                                without destroying the marker).
 *   • organization_id          — the trial belongs to the Organization, never a
 *                                Provider (cascades only if the Organization is
 *                                hard-deleted).
 *
 * RLS mirrors `subscriptions`: tenant isolation keyed on organization_id, using
 * the same session variable app.current_organization_id.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Connection: DDL must run as the postgres superuser (tybuel_app cannot create
 * tables or enable FORCE ROW LEVEL SECURITY). Run migrations via:
 *   php artisan migrate --database=pgsql_tybuel_admin
 * tybuel_app still receives DML rights through the database's ALTER DEFAULT
 * PRIVILEGES and connects as the runtime role afterwards.
 * ─────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    /**
     * Admin (superuser) connection for DDL. Never run this as tybuel_app.
     */
    protected $connection = 'pgsql_tybuel_admin';

    /**
     * Outside tests this privileged DDL must run as the superuser admin
     * connection against the live database. The test suite provisions its own
     * database and already connects to it as an RLS-bypassing superuser, so the
     * table must be created in the test database instead.
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        Schema::connection($this->connection)->create('organization_trials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('plan_id')->nullable();
            $table->uuid('subscription_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('trial_ends_at');
            $table->timestamps();

            // One lifetime trial per Organization.
            $table->unique('organization_id', 'organization_trials_organization_id_unique');

            // Historical references only — never block deletion of the plan or
            // the subscription. Nulling subscription_id deliberately retains the
            // consumption record after the subscription is gone.
            $table->foreign('organization_id')->references('id')->on('organizations')->onDelete('cascade');
            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('set null');
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->onDelete('set null');
            $table->index('subscription_id');
        });

        $this->enableTenantRls();
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('organization_trials');
    }

    /**
     * Tenant-isolated RLS matching the subscriptions policy, so an Organization
     * can only ever read or write its own trial record.
     */
    private function enableTenantRls(): void
    {
        $conn = DB::connection($this->connection);
        $orgIdExpr = "NULLIF(current_setting('app.current_organization_id', true), '')::uuid";

        $conn->statement('ALTER TABLE organization_trials ENABLE ROW LEVEL SECURITY');
        $conn->statement('ALTER TABLE organization_trials FORCE ROW LEVEL SECURITY');

        $conn->statement('DROP POLICY IF EXISTS organization_trial_tenant_isolation ON organization_trials');
        $conn->statement("
            CREATE POLICY organization_trial_tenant_isolation ON organization_trials
            AS PERMISSIVE FOR ALL
            TO PUBLIC
            USING (organization_id = {$orgIdExpr})
            WITH CHECK (organization_id = {$orgIdExpr})
        ");
    }
};
