<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Configure Specialist Starter (UGX 15,000/mo, UGX 150,000/yr) and
 * Specialist Pro (UGX 35,000/mo, UGX 350,000/yr) packages, retire
 * `specialist-free`, and seed their `plan_entitlements`.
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

        // 1. Retire specialist-free without deleting historical records.
        $conn->table('plans')
            ->where('slug', 'specialist-free')
            ->update([
                'is_active'  => false,
                'updated_at' => $now,
            ]);

        // 2. Upsert specialist-starter and specialist-pro.
        $starterFeatures = json_encode([
            'Personal Specialist profile & public presence',
            'Services, pricing & duration management',
            'Personal calendar & working availability',
            'Upcoming & historical appointments management',
            'Basic personal client directory & history',
            'Personal workspace dashboard & basic stats',
        ]);

        $proFeatures = json_encode([
            'Everything in Starter',
            'Client assessments, notes & repeat-client insights',
            'Revenue & earnings reports',
            'Career milestones & events',
            'Growth goals & journey tracking',
            'Business intelligence insights',
        ]);

        $starterId = $conn->table('plans')->where('slug', 'specialist-starter')->value('id');
        if (!$starterId) {
            $starterId = (string) Str::uuid();
            $conn->table('plans')->insert([
                'id'               => $starterId,
                'provider_type'    => 'specialist',
                'name'             => 'Starter',
                'slug'             => 'specialist-starter',
                'description'      => 'Essential tools to establish and manage your independent professional practice.',
                'monthly_price'    => 15000.00,
                'yearly_price'     => 150000.00,
                'currency'         => 'UGX',
                'features'         => $starterFeatures,
                'staff_limit'      => 1,
                'branches_limit'   => 0,
                'storage_limit_gb' => 2,
                'support_level'    => 'email',
                'is_active'        => true,
                'sort_order'       => 1,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        } else {
            $conn->table('plans')->where('id', $starterId)->update([
                'provider_type' => 'specialist',
                'name'          => 'Starter',
                'monthly_price' => 15000.00,
                'yearly_price'  => 150000.00,
                'currency'      => 'UGX',
                'features'      => $starterFeatures,
                'is_active'     => true,
                'sort_order'    => 1,
                'updated_at'    => $now,
            ]);
        }

        $proId = $conn->table('plans')->where('slug', 'specialist-pro')->value('id');
        if (!$proId) {
            $proId = (string) Str::uuid();
            $conn->table('plans')->insert([
                'id'               => $proId,
                'provider_type'    => 'specialist',
                'name'             => 'Pro',
                'slug'             => 'specialist-pro',
                'description'      => 'Advanced client management, earnings insights, and growth tools for active specialists.',
                'monthly_price'    => 35000.00,
                'yearly_price'     => 350000.00,
                'currency'         => 'UGX',
                'features'         => $proFeatures,
                'staff_limit'      => 1,
                'branches_limit'   => 0,
                'storage_limit_gb' => 10,
                'support_level'    => 'priority',
                'is_active'        => true,
                'sort_order'       => 2,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        } else {
            $conn->table('plans')->where('id', $proId)->update([
                'provider_type' => 'specialist',
                'name'          => 'Pro',
                'description'   => 'Advanced client management, earnings insights, and growth tools for active specialists.',
                'monthly_price' => 35000.00,
                'yearly_price'  => 350000.00,
                'currency'      => 'UGX',
                'features'      => $proFeatures,
                'support_level' => 'priority',
                'is_active'     => true,
                'sort_order'    => 2,
                'updated_at'    => $now,
            ]);
        }

        // 3. Ensure billing_resources exist for all Specialist capability codes.
        $resources = [
            'SPECIALIST_WORKSPACE'       => ['Specialist Workspace', 'Access to personal dashboard and basic stats.'],
            'SPECIALIST_CALENDAR'        => ['Specialist Calendar', 'Personal appointment calendar and availability.'],
            'SPECIALIST_APPOINTMENTS'    => ['Specialist Appointments', 'Appointment management and session lifecycle.'],
            'SPECIALIST_PROFILE'         => ['Specialist Profile', 'Personal profile and public presence.'],
            'SPECIALIST_CRAFT'           => ['Specialist Craft', 'Services, pricing, durations, and expertise.'],
            'SPECIALIST_CLIENTS'         => ['Specialist Clients', 'Basic personal client directory and history.'],
            'SPECIALIST_SETTINGS'        => ['Specialist Settings', 'Account, subscription, and billing settings.'],
            'SPECIALIST_VERIFICATION'    => ['Specialist Verification', 'Professional verification submission.'],
            'SPECIALIST_CAREER'          => ['Specialist Career', 'Career tracking, milestones, and career events.'],
            'SPECIALIST_INTELLIGENCE'    => ['Specialist Intelligence', 'Business insights and analytics.'],
            'SPECIALIST_FINANCE'         => ['Specialist Finance', 'Revenue, earnings insights, and payment profiles.'],
            'SPECIALIST_JOURNEY'         => ['Specialist Journey', 'Growth goals and journey milestones.'],
            'SPECIALIST_CLIENT_INSIGHTS' => ['Specialist Client Insights', 'Pro-only client assessments, notes, and repeat insights.'],
        ];

        foreach ($resources as $code => [$name, $description]) {
            $exists = $conn->table('billing_resources')->where('code', $code)->exists();
            if (!$exists) {
                $conn->table('billing_resources')->insert([
                    'id'          => (string) Str::uuid(),
                    'code'        => $code,
                    'name'        => $name,
                    'type'        => 'feature',
                    'description' => $description,
                    'is_active'   => true,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
            }
        }

        $starterCodes = [
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_PROFILE',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_SETTINGS',
            'SPECIALIST_VERIFICATION',
        ];

        $proCodes = array_merge($starterCodes, [
            'SPECIALIST_CAREER',
            'SPECIALIST_INTELLIGENCE',
            'SPECIALIST_FINANCE',
            'SPECIALIST_JOURNEY',
            'SPECIALIST_CLIENT_INSIGHTS',
        ]);

        $syncEntitlements = function (string $planId, array $codes) use ($conn, $now): void {
            foreach ($codes as $code) {
                $existing = $conn->table('plan_entitlements')
                    ->where('plan_id', $planId)
                    ->where('resource_code', $code)
                    ->first();

                if ($existing) {
                    $conn->table('plan_entitlements')
                        ->where('id', $existing->id)
                        ->update([
                            'limit'      => 1,
                            'is_active'  => true,
                            'updated_at' => $now,
                        ]);
                } else {
                    $conn->table('plan_entitlements')->insert([
                        'id'            => (string) Str::uuid(),
                        'plan_id'       => $planId,
                        'resource_code' => $code,
                        'limit'         => 1,
                        'is_active'     => true,
                        'created_at'    => $now,
                        'updated_at'    => $now,
                    ]);
                }
            }
        };

        $syncEntitlements($starterId, $starterCodes);
        $syncEntitlements($proId, $proCodes);
    }

    public function down(): void
    {
        // Additive package catalogue configuration; preserve historical records on rollback.
    }
};
