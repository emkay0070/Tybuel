<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Extends the `bookings` RLS policy so a portal customer can read — and
 * update (cancel/reschedule) — their own bookings across organizations.
 *
 * Customers are platform-global: they book at providers belonging to any
 * organization, while portal requests run with an empty
 * `app.current_organization_id`. The organization-only policy therefore made
 * every customer booking invisible (the portal bookings list, home cards and
 * booking management all silently returned nothing).
 *
 * SetPortalCustomerDbContext publishes the authenticated customer id as the
 * transaction-local `app.current_customer_id` session variable (server-side
 * only — never client input), and this policy recognises it as a second
 * tenant selector alongside the organization clause.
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
            'DROP POLICY IF EXISTS booking_tenant_isolation ON public.bookings'
        );
        DB::connection($this->connection)->statement(
            "CREATE POLICY booking_tenant_isolation ON public.bookings USING ({$clause}) WITH CHECK ({$clause})"
        );
    }

    public function down(): void
    {
        $clause = $this->organizationClause();

        DB::connection($this->connection)->statement(
            'DROP POLICY IF EXISTS booking_tenant_isolation ON public.bookings'
        );
        DB::connection($this->connection)->statement(
            "CREATE POLICY booking_tenant_isolation ON public.bookings USING ({$clause}) WITH CHECK ({$clause})"
        );
    }
};
