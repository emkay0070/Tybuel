<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 1 — Commercial catalogue integrity for the first client pilot.
 *
 * Customer-facing corrections only:
 *  - Re-retire permanent Free / legacy trial pseudo-plans (incl. specialist-free)
 *    so no seeder or catalogue edit can present them as purchasable.
 *  - Correct outdated 14-day trial descriptions to the approved 30 days.
 *  - Replace unsupported package promises in the business plan feature lists
 *    (SMS, API access, white-label, marketing tools, custom branding, wallet,
 *    24/7 phone support, dedicated account manager, SLA, training programs).
 *  - Normalize unestablished business support tiers to email support.
 *  - Ensure Starter's essential operational feature entitlements exist.
 *  - Ensure Specialist Starter/Pro capability entitlements exist (heals a
 *    plan_entitlements wipe caused by PlanEntitlementSeeder running after
 *    migration 2026_12_04_000004 on a fresh database).
 *
 * Deliberately does NOT touch: plan prices, staff/branch/storage limits,
 * add-on prices, specialist package prices, specialist support tiers,
 * subscriptions, invoices, payments, entitlement quotas or any tenant data.
 *
 * Additive and idempotent — safe to re-run.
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
        $now = now();

        // 1. Retired plans must never be active. Historical subscription rows
        //    keep their plan references; only availability is revoked.
        $conn->table('plans')
            ->whereIn('slug', ['free', 'free-trial', 'spa-free-trial', 'specialist-free'])
            ->update([
                'is_active'  => false,
                'updated_at' => $now,
            ]);

        // 2. Approved trial duration is 30 days — correct outdated copy on the
        //    retired trial pseudo-plans, including the legacy hyphenated form
        //    ("14-day free trial ...") and the "14 Days Access" feature bullet
        //    written by 2026_07_31_1900325_insert_default_plans_data.
        foreach (['free-trial', 'spa-free-trial'] as $slug) {
            $trialPlan = $conn->table('plans')->where('slug', $slug)->first();

            if (! $trialPlan) {
                continue;
            }

            $features = json_decode($trialPlan->features ?? '[]', true);

            // Tolerate legacy double-encoded feature JSON.
            while (is_string($features)) {
                $features = json_decode($features, true);
            }

            $features = is_array($features)
                ? array_values(array_filter($features, function ($feature) {
                    return stripos((string) $feature, '14 day') === false;
                }))
                : [];

            $conn->table('plans')->where('slug', $slug)->update([
                'description' => '30 days to experience Tybuel',
                'features'    => json_encode($features),
                'updated_at'  => $now,
            ]);
        }

        // 3. Business plan customer-facing copy: capabilities the product
        //    actually delivers. Prices, limits and support tier policy — the
        //    support value here only removes unestablished commitments.
        $businessFeatures = [
            'starter' => [
                'Public business profile',
                'Business discovery',
                'Online bookings',
                'Appointment calendar',
                'Service management',
                'Customer records',
                'Payment recording',
                'Automated booking statuses',
                'Staff management',
                'Essential permissions',
                'Organization Console',
                'Email support',
            ],
            'professional' => [
                'Everything in Starter',
                'Multiple locations',
                'Expanded workforce capacity',
                'Advanced analytics',
                'Email support',
            ],
            'premium' => [
                'Everything in Professional',
                'Multi-location management',
                'Larger organizational capacity',
                'Staff performance tracking',
                'Email support',
            ],
            'enterprise' => [
                'Everything in Premium',
                'Unlimited staff',
                'Unlimited locations',
                'Customized capacity',
                'Email support',
            ],
        ];

        foreach ($businessFeatures as $slug => $features) {
            $conn->table('plans')
                ->where('slug', $slug)
                ->update([
                    'features'      => json_encode($features),
                    'support_level' => 'email',
                    'updated_at'    => $now,
                ]);
        }

        // 4. Starter's established essential operational capabilities. These
        //    entitlements are required for the calendar and customer portal to
        //    pass CapabilityResolver checks on any plan-gated surface.
        $this->ensureFeatureEntitlements($conn, 'starter', [
            'CALENDAR_WEEK',
            'CALENDAR_MONTH',
            'CUSTOMER_PORTAL',
        ]);

        // 5. Specialist capability entitlements — restore if a seeder run wiped
        //    them. Mirrors migration 2026_12_04_000004; never touches prices.
        $this->ensureFeatureEntitlements($conn, 'specialist-starter', [
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_PROFILE',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_SETTINGS',
            'SPECIALIST_VERIFICATION',
        ]);

        $this->ensureFeatureEntitlements($conn, 'specialist-pro', [
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_PROFILE',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_SETTINGS',
            'SPECIALIST_VERIFICATION',
            'SPECIALIST_CAREER',
            'SPECIALIST_INTELLIGENCE',
            'SPECIALIST_FINANCE',
            'SPECIALIST_JOURNEY',
            'SPECIALIST_CLIENT_INSIGHTS',
        ]);
    }

    /**
     * Insert missing feature entitlements and reactivate inactive ones for the
     * given plan. Never deletes, never changes limits, never touches quota or
     * credit entitlements.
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
        // Additive catalogue corrections; preserve pilot data on rollback.
    }
};
