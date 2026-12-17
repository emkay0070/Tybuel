<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $plans = [
            // Specialist Plans — catalogue must match the approved commercial
            // migration (2026_12_04_000004_configure_specialist_starter_and_pro_packages):
            // Starter UGX 15,000/mo, Pro UGX 35,000/mo, no permanent Free package.
            // firstOrCreate never updates an existing row, so a database already
            // configured by the migration keeps its approved values untouched.
            [
                'provider_type' => 'specialist',
                'name' => 'Free',
                'slug' => 'specialist-free',
                'description' => 'Retired — no permanent Free package is offered',
                'monthly_price' => 0,
                'yearly_price' => 0,
                'features' => [
                    'Workspace',
                    'Calendar',
                    'Appointments',
                    'Profile',
                    'Craft',
                    'Clients',
                    'Settings',
                    'Verification',
                ],
                'staff_limit' => 1,
                'branches_limit' => 0,
                'storage_limit_gb' => 1,
                'support_level' => 'community',
                // Retired: this row exists only for historical subscription
                // references. It must never be active or reactivated.
                'is_active' => false,
                'sort_order' => 1,
            ],
            [
                'provider_type' => 'specialist',
                'name' => 'Starter',
                'slug' => 'specialist-starter',
                'description' => 'Essential tools to establish and manage your independent professional practice.',
                'monthly_price' => 15000,
                'yearly_price' => 150000,
                'currency' => 'UGX',
                'features' => [
                    'Personal Specialist profile & public presence',
                    'Services, pricing & duration management',
                    'Personal calendar & working availability',
                    'Upcoming & historical appointments management',
                    'Basic personal client directory & history',
                    'Personal workspace dashboard & basic stats',
                ],
                'staff_limit' => 1,
                'branches_limit' => 0,
                'storage_limit_gb' => 2,
                'support_level' => 'email',
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'provider_type' => 'specialist',
                'name' => 'Pro',
                'slug' => 'specialist-pro',
                'description' => 'Advanced client management, earnings insights, and growth tools for active specialists.',
                'monthly_price' => 35000,
                'yearly_price' => 350000,
                'currency' => 'UGX',
                'features' => [
                    'Everything in Starter',
                    'Client assessments, notes & repeat-client insights',
                    'Revenue & earnings reports',
                    'Career milestones & events',
                    'Growth goals & journey tracking',
                    'Business intelligence insights',
                ],
                'staff_limit' => 1,
                'branches_limit' => 0,
                'storage_limit_gb' => 10,
                'support_level' => 'priority',
                'is_active' => true,
                'sort_order' => 2,
            ],
            // Retired trial pseudo-plan (preserved row, not offered).
            // Trialing is represented by subscription status + trial dates, so
            // this plan is seeded inactive and hidden from plan listings.
            // Approved trial duration: 30 days.
            [
                'provider_type' => 'salon',
                'name' => 'Free Trial',
                'slug' => 'free-trial',
                'description' => '30 days to experience Tybuel',
                'monthly_price' => 0,
                'yearly_price' => 0,
                'features' => [
                    'Smart Analytics',
                    'Online Booking',
                    'Customer Profiles',
                    'Workspace',
                    'Calendar',
                    'Appointments',
                    'Profile',
                    'Craft',
                    'Clients',
                    'Settings',
                ],
                'staff_limit' => 5,
                'branches_limit' => 1,
                'storage_limit_gb' => 5,
                'support_level' => 'email',
                'is_active' => false,
                'sort_order' => 1,
            ],
            // Retired spa trial pseudo-plan (preserved row, not offered).
            // Approved trial duration: 30 days.
            [
                'provider_type' => 'spa',
                'name' => 'Free Trial',
                'slug' => 'spa-free-trial',
                'description' => '30 days to experience Tybuel',
                'monthly_price' => 0,
                'yearly_price' => 0,
                'features' => [
                    'Smart Analytics',
                    'Online Booking',
                    'Customer Profiles',
                    'Workspace',
                    'Calendar',
                    'Appointments',
                    'Profile',
                    'Craft',
                    'Clients',
                    'Settings',
                ],
                'staff_limit' => 5,
                'branches_limit' => 1,
                'storage_limit_gb' => 5,
                'support_level' => 'email',
                'is_active' => false,
                'sort_order' => 1,
            ],
            // Retired permanent free plan (preserved row, not offered).
            [
                'provider_type' => 'salon',
                'name' => 'Free',
                'slug' => 'free',
                'description' => 'Everything you need to get started',
                'monthly_price' => 0,
                'yearly_price' => 0,
                'features' => [
                    'Workspace',
                    'Calendar',
                    'Appointments',
                    'Profile',
                    'Craft',
                    'Clients',
                    'Settings',
                    'Basic booking management',
                ],
                'staff_limit' => 1,
                'branches_limit' => 1,
                'storage_limit_gb' => 1,
                'support_level' => 'community',
                'is_active' => false,
                'sort_order' => 2,
            ],
            [
                'provider_type' => 'salon',
                'name' => 'Starter',
                'slug' => 'starter',
                'description' => 'For growing spaces',
                'monthly_price' => 50000,
                'yearly_price' => 500000,
                // Customer-facing copy only: every line must be a capability the
                // product actually delivers today (commercial prices, capacity
                // limits and add-on prices remain pending owner approval).
                'features' => [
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
                'staff_limit' => 2,
                'branches_limit' => 1,
                'storage_limit_gb' => 5,
                'support_level' => 'email',
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'provider_type' => 'salon',
                'name' => 'Professional',
                'slug' => 'professional',
                'description' => 'For established spaces',
                'monthly_price' => 150000,
                'yearly_price' => 1500000,
                'features' => [
                    'Everything in Starter',
                    'Multiple locations',
                    'Expanded workforce capacity',
                    'Advanced analytics',
                    'Email support',
                ],
                'staff_limit' => 10,
                'branches_limit' => 2,
                'storage_limit_gb' => 25,
                'support_level' => 'email',
                'is_active' => true,
                'sort_order' => 4,
            ],
            [
                'provider_type' => 'salon',
                'name' => 'Premium',
                'slug' => 'premium',
                'description' => 'For spaces ready to scale',
                'monthly_price' => 350000,
                'yearly_price' => 3500000,
                'features' => [
                    'Everything in Professional',
                    'Multi-location management',
                    'Larger organizational capacity',
                    'Staff performance tracking',
                    'Email support',
                ],
                'staff_limit' => 25,
                'branches_limit' => 5,
                'storage_limit_gb' => 100,
                'support_level' => 'email',
                'is_active' => true,
                'sort_order' => 5,
            ],
            [
                'provider_type' => 'salon',
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'description' => 'For larger operations and growing networks',
                'monthly_price' => 750000,
                'yearly_price' => 7500000,
                'features' => [
                    'Everything in Premium',
                    'Unlimited staff',
                    'Unlimited locations',
                    'Customized capacity',
                    'Email support',
                ],
                'staff_limit' => null, // Unlimited
                'branches_limit' => null, // Unlimited
                'storage_limit_gb' => 500,
                'support_level' => 'email',
                'is_active' => true,
                'sort_order' => 6,
            ],
        ];

        foreach ($plans as $planData) {
            Plan::firstOrCreate(
                ['slug' => $planData['slug']],
                $planData
            );
            $this->command->info('Plan created: ' . $planData['name']);
        }
    }
}
