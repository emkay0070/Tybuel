<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->uuid('provider_id')->nullable()->change();
            $table->uuid('organization_id')->nullable()->after('id')->index();
            $table->string('organization_role')->nullable()->after('role');
            $table->string('authority_scope')->nullable()->after('organization_role');
            $table->jsonb('location_ids')->nullable()->after('location_id');

            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->onDelete('cascade');
        });

        // Extend status check constraint to include 'revoked' and enforce valid enum values.
        DB::connection($this->connection)->statement(
            'ALTER TABLE invitations DROP CONSTRAINT IF EXISTS invitations_status_check'
        );
        DB::connection($this->connection)->statement(
            "ALTER TABLE invitations ADD CONSTRAINT invitations_status_check CHECK (status IN ('pending', 'accepted', 'expired', 'revoked'))"
        );
        DB::connection($this->connection)->statement(
            "ALTER TABLE invitations ADD CONSTRAINT invitations_org_role_check CHECK (organization_role IS NULL OR organization_role IN ('org_admin', 'org_member'))"
        );
        DB::connection($this->connection)->statement(
            "ALTER TABLE invitations ADD CONSTRAINT invitations_authority_scope_check CHECK (authority_scope IS NULL OR authority_scope IN ('provider_wide', 'location_scoped'))"
        );

        // Enable tenant-isolated RLS on invitations.
        // Public token lookup/acceptance runs via TenantBootstrap (pre-context read)
        // followed by RlsContext::run($orgId) — never via broad public SELECT/UPDATE.
        $orgIdExpr = "NULLIF(current_setting('app.current_organization_id', true), '')::uuid";

        DB::connection($this->connection)->statement('ALTER TABLE invitations ENABLE ROW LEVEL SECURITY');
        DB::connection($this->connection)->statement('ALTER TABLE invitations FORCE ROW LEVEL SECURITY');
        DB::connection($this->connection)->statement('DROP POLICY IF EXISTS invitation_tenant_isolation ON invitations');
        DB::connection($this->connection)->statement("
            CREATE POLICY invitation_tenant_isolation ON invitations
            AS PERMISSIVE FOR ALL
            TO PUBLIC
            USING (
                organization_id = {$orgIdExpr}
                OR (
                    provider_id IS NOT NULL
                    AND provider_id IN (
                        SELECT id FROM providers
                        WHERE organization_id = {$orgIdExpr}
                    )
                )
            )
            WITH CHECK (
                (
                    organization_id IS NOT NULL
                    AND organization_id = {$orgIdExpr}
                )
                OR (
                    provider_id IS NOT NULL
                    AND provider_id IN (
                        SELECT id FROM providers
                        WHERE organization_id = {$orgIdExpr}
                    )
                )
            )
        ");
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('DROP POLICY IF EXISTS invitation_tenant_isolation ON invitations');
        DB::connection($this->connection)->statement('ALTER TABLE invitations NO FORCE ROW LEVEL SECURITY');
        DB::connection($this->connection)->statement('ALTER TABLE invitations DISABLE ROW LEVEL SECURITY');

        DB::connection($this->connection)->statement('ALTER TABLE invitations DROP CONSTRAINT IF EXISTS invitations_authority_scope_check');
        DB::connection($this->connection)->statement('ALTER TABLE invitations DROP CONSTRAINT IF EXISTS invitations_org_role_check');
        DB::connection($this->connection)->statement('ALTER TABLE invitations DROP CONSTRAINT IF EXISTS invitations_status_check');
        DB::connection($this->connection)->statement(
            "ALTER TABLE invitations ADD CONSTRAINT invitations_status_check CHECK (status IN ('pending', 'accepted', 'expired'))"
        );

        Schema::table('invitations', function (Blueprint $table) {
            $table->dropForeign(['organization_id']);
            $table->dropColumn(['organization_id', 'organization_role', 'authority_scope', 'location_ids']);
            $table->uuid('provider_id')->nullable(false)->change();
        });
    }
};
