<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CE-2 — Business backend entitlement enforcement (additive, idempotent).
 *
 * Introduces the two missing booking-rule capability codes and guarantees the
 * full set of business enforcement entitlements exists per plan tier:
 *
 *  - Starter        : no rows added (essential ops only; analytics, service/
 *                     location booking rules, intelligence and custom branding
 *                     stay locked).
 *  - Professional+  : ANALYTICS_ADVANCED, BOOKING_SERVICE_RULES,
 *                     BOOKING_LOCATION_RULES.
 *  - Premium+       : + INTELLIGENCE_AI, BRANDING_CUSTOM.
 *  - Enterprise     : inherits Premium (explicit rows, mirrors baseFeatures).
 *  - Free trial     : full experience — all enforcement codes.
 *
 * Never deletes, never changes prices, limits, quotas, credits, subscriptions
 * or tenant data. Safe to re-run.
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

        $professionalCodes = [
            'ANALYTICS_ADVANCED',
            'BOOKING_SERVICE_RULES',
            'BOOKING_LOCATION_RULES',
        ];

        $premiumCodes = array_merge($professionalCodes, [
            'INTELLIGENCE_AI',
            'BRANDING_CUSTOM',
        ]);

        $this->ensureFeatureEntitlements($conn, 'professional', $professionalCodes);
        $this->ensureFeatureEntitlements($conn, 'premium', $premiumCodes);
        $this->ensureFeatureEntitlements($conn, 'enterprise', $premiumCodes);
        $this->ensureFeatureEntitlements($conn, 'free-trial', $premiumCodes);

        // Starter deliberately receives nothing here: essential ops stay open
        // through existing calendar/portal entitlements; gated capabilities
        // must have no active row for the plan.
    }

    /**
     * Insert missing feature entitlements and reactivate inactive ones for the
     * given plan. Never deletes, never touches limits/quota/credit rows.
     */
    private function ensureFeatureEntitlements($conn, string $planSlug, array $codes): void
    {
        $planId = $conn->table('plans')->where('slug', $planSlug)->value('id');

        if (!$planId) {
            return;
        }

        $now = now();

        foreach ($codes as $code) {
            $existing = $conn->table('plan_entitlements')
                ->where('plan_id', $planId)
                ->where('resource_code', $code)
                ->first();

            if ($existing) {
                if (!$existing->is_active) {
                    $conn->table('plan_entitlements')
                        ->where('id', $existing->id)
                        ->update([
                            'is_active'  => true,
                            'updated_at' => $now,
                        ]);
                }

                continue;
            }

            $conn->table('plan_entitlements')->insert([
                'id'            => (string) Str::uuid(),
                'plan_id'       => $planId,
                'resource_code' => $code,
                'limit'         => 1,
                'reset_period'  => 'never',
                'is_active'     => true,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Additive enforcement catalogue; preserve pilot data on rollback.
    }
};
