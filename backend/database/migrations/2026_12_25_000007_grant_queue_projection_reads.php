<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function getConnection()
    {
        return app()->environment('testing') ? 'pgsql_tybuel_admin' : 'pgsql_tybuel_superuser';
    }

    public function up(): void
    {
        // The existing non-login definer role needs only these reads to
        // compute the boolean queue conflict. This matches FLOW-01's narrow
        // table grants and does not grant runtime access or expose rows.
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
GRANT SELECT ON bookings, booking_service, services, provider_booking_config
    TO tybuel_dependency_definer;
SQL);
    }

    public function down(): void
    {
        // FLOW-01 migration 000005 owns these shared definer-role grants.
    }
};
