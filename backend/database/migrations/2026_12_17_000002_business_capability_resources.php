<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CE-3 — Register business capability codes as billing resources.
 *
 * CapabilityResolver::getCapabilitiesSummary only reports feature codes that
 * have a matching active `billing_resources` row of type `feature`. The two
 * booking-rule codes introduced by CE-2 (2026_12_17_000001) need those rows,
 * otherwise the frontend capability hook would never see them.
 *
 * ANALYTICS_ADVANCED / INTELLIGENCE_AI / BRANDING_CUSTOM already exist in
 * BillingResourceSeeder — they are ensured here only if missing (fresh DBs
 * where the seeder has not run yet).
 *
 * Additive and idempotent — never deletes, never changes prices or limits.
 */

return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        $conn = DB::connection($this->connection);

        $features = [
            'ANALYTICS_ADVANCED' => [
                'name'        => 'Advanced Analytics',
                'description' => 'Access to revenue trends, customer retention, and staff performance analytics.',
            ],
            'INTELLIGENCE_AI' => [
                'name'        => 'AI Intelligence Center',
                'description' => 'Access to AI-powered insights, demand forecasting, and business intelligence.',
            ],
            'BRANDING_CUSTOM' => [
                'name'        => 'Custom Branding',
                'description' => 'Ability to customize colors, fonts, logos, and white-label appearance.',
            ],
            'BOOKING_SERVICE_RULES' => [
                'name'        => 'Service-Specific Booking Rules',
                'description' => 'Per-service availability, approval, cancellation and payment rule overrides.',
            ],
            'BOOKING_LOCATION_RULES' => [
                'name'        => 'Location-Specific Booking Rules',
                'description' => 'Per-location booking rules and location-specific reminder configuration.',
            ],
        ];

        $now = now();

        foreach ($features as $code => $meta) {
            $exists = $conn->table('billing_resources')->where('code', $code)->exists();

            if ($exists) {
                $conn->table('billing_resources')
                    ->where('code', $code)
                    ->update(['is_active' => true, 'updated_at' => $now]);

                continue;
            }

            $conn->table('billing_resources')->insert([
                'id'          => (string) Str::uuid(),
                'code'        => $code,
                'name'        => $meta['name'],
                'description' => $meta['description'],
                'unit_label'  => null,
                'is_metered'  => false,
                'is_active'   => true,
                'type'        => 'feature',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Additive resource registration; preserve pilot data on rollback.
    }
};
