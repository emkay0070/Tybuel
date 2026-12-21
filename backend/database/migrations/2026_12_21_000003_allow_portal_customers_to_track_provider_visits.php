<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Extends the `customer_providers` RLS policy so a portal customer can record
 * their own provider relationship (the visit counter) across organizations.
 *
 * Booking creation ends with an `INSERT … ON CONFLICT DO UPDATE` upsert that
 * increments `visits`. PostgreSQL evaluates the upsert's update-path WITH CHECK
 * against every applicable policy, and the organization-only
 * `customer_provider_tenant_isolation` clause can never hold for portal
 * requests (empty `app.current_organization_id`) — so every portal booking
 * failed with "new row violates row-level security policy" AFTER the booking
 * row was created, rolling the whole transaction back with a 500.
 *
 * SetPortalCustomerDbContext publishes the authenticated customer id as the
 * transaction-local `app.current_customer_id` session variable (server-side
 * only — never client input), and this policy recognises it as a second
 * tenant selector alongside the organization clause: customers may touch only
 * their own rows, providers only within their organization.
 *
 * Recreates the policy idempotently; down() restores the original
 * organization-only version.
 */
return new class extends Migration
{
    /**
     * DDL runs as tybuel_admin (BYPASSRLS, policy owner) — tybuel_app is
     * least-privilege and cannot CREATE/DROP POLICY.
     */
    protected $connection = 'pgsql_tybuel_admin';

    private function organizationClause(): string
    {
        return "(provider_id IN (SELECT providers.id FROM providers WHERE providers.organization_id = (NULLIF(current_setting('app.current_organization_id', true), ''))::uuid))";
    }

    private function customerClause(): string
    {
        return "(customer_id = (NULLIF(current_setting('app.current_customer_id', true), ''))::uuid)";
    }

    public function up(): void
    {
        $clause = $this->organizationClause() . ' OR ' . $this->customerClause();

        DB::connection($this->connection)->statement(
            'DROP POLICY IF EXISTS customer_provider_tenant_isolation ON public.customer_providers'
        );
        DB::connection($this->connection)->statement(
            "CREATE POLICY customer_provider_tenant_isolation ON public.customer_providers USING ({$clause}) WITH CHECK ({$clause})"
        );
    }

    public function down(): void
    {
        $clause = $this->organizationClause();

        DB::connection($this->connection)->statement(
            'DROP POLICY IF EXISTS customer_provider_tenant_isolation ON public.customer_providers'
        );
        DB::connection($this->connection)->statement(
            "CREATE POLICY customer_provider_tenant_isolation ON public.customer_providers USING ({$clause}) WITH CHECK ({$clause})"
        );
    }
};
