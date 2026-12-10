<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Specialist;
use App\Models\SpecialistSubscription;
use App\Services\SpecialistCapabilityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SpecialistCapabilityResolverTest extends TestCase
{
    use RefreshDatabase;

    private SpecialistCapabilityResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new SpecialistCapabilityResolver();
    }

    #[Test]
    public function unsubscribed_specialist_has_no_permanent_free_plan_but_retains_account_access()
    {
        $specialist = Specialist::factory()->create();

        // Account settings and profile viewing remain preserved
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_SETTINGS'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_PROFILE'));

        // Workspace and Pro capabilities are NOT silently granted without a subscription
        $gatedCapabilities = [
            'SPECIALIST_WORKSPACE',
            'SPECIALIST_CALENDAR',
            'SPECIALIST_APPOINTMENTS',
            'SPECIALIST_CRAFT',
            'SPECIALIST_CLIENTS',
            'SPECIALIST_VERIFICATION',
            'SPECIALIST_CAREER',
            'SPECIALIST_INTELLIGENCE',
            'SPECIALIST_FINANCE',
            'SPECIALIST_JOURNEY',
        ];

        foreach ($gatedCapabilities as $capability) {
            $this->assertFalse(
                $this->resolver->allows($specialist->id, $capability),
                "Unsubscribed specialist should NOT receive {$capability}"
            );
        }
    }

    #[Test]
    public function pro_specialist_has_access_to_all_capabilities()
    {
        $specialist = Specialist::factory()->create();
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
        ]);

        $allCapabilities = [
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
        ];

        foreach ($allCapabilities as $capability) {
            $this->assertTrue(
                $this->resolver->allows($specialist->id, $capability),
                "Pro specialist should have access to {$capability}"
            );
        }
    }

    #[Test]
    public function cancelled_and_past_due_subscriptions_deny_paid_and_workspace_capabilities()
    {
        $specialist = Specialist::factory()->create();
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_CANCELLED,
        ]);

        $this->assertFalse($this->resolver->allows($specialist->id, 'SPECIALIST_INTELLIGENCE'));
        $this->assertFalse($this->resolver->allows($specialist->id, 'SPECIALIST_CALENDAR'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_SETTINGS'));

        $pastDueSpec = Specialist::factory()->create();
        SpecialistSubscription::factory()->create([
            'specialist_id' => $pastDueSpec->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_PAST_DUE,
        ]);

        $this->assertFalse($this->resolver->allows($pastDueSpec->id, 'SPECIALIST_INTELLIGENCE'));
        $this->assertFalse($this->resolver->allows($pastDueSpec->id, 'SPECIALIST_CALENDAR'));
        $this->assertTrue($this->resolver->allows($pastDueSpec->id, 'SPECIALIST_SETTINGS'));
    }

    #[Test]
    public function trialing_specialist_has_pro_access_until_expiry()
    {
        $specialist = Specialist::factory()->create();
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_TRIALING,
            'trial_ends_at' => now()->addDays(30),
        ]);

        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_INTELLIGENCE'));
        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_CALENDAR'));
    }

    #[Test]
    public function get_capabilities_summary_returns_none_for_no_subscription()
    {
        $specialist = Specialist::factory()->create();

        $summary = $this->resolver->getCapabilitiesSummary($specialist->id);

        $this->assertFalse($summary['has_subscription']);
        $this->assertNull($summary['plan']);
        $this->assertSame('none', $summary['subscription']['status']);
        $this->assertFalse($summary['features']['SPECIALIST_INTELLIGENCE']);
        $this->assertFalse($summary['features']['SPECIALIST_CALENDAR']);
        $this->assertTrue($summary['features']['SPECIALIST_SETTINGS']);
    }

    #[Test]
    public function get_capabilities_summary_returns_pro_tier_for_active_subscription()
    {
        $specialist = Specialist::factory()->create();
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
        ]);

        $summary = $this->resolver->getCapabilitiesSummary($specialist->id);

        $this->assertTrue($summary['has_subscription']);
        $this->assertEquals('specialist-pro', $summary['plan']['slug']);
        $this->assertEquals('Pro', $summary['plan']['name']);
        $this->assertTrue($summary['features']['SPECIALIST_INTELLIGENCE']);
        $this->assertTrue($summary['features']['SPECIALIST_CALENDAR']);
    }

    #[Test]
    public function cache_is_cleared_on_capability_change()
    {
        $specialist = Specialist::factory()->create();

        $this->assertFalse($this->resolver->allows($specialist->id, 'SPECIALIST_INTELLIGENCE'));

        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();
        SpecialistSubscription::factory()->create([
            'specialist_id' => $specialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_ACTIVE,
        ]);

        $this->resolver->clearCache($specialist->id);

        $this->assertTrue($this->resolver->allows($specialist->id, 'SPECIALIST_INTELLIGENCE'));
    }

    #[Test]
    public function capability_lookup_is_scoped_to_the_requested_specialist()
    {
        $unsubscribedSpecialist = Specialist::factory()->create();
        $trialingSpecialist = Specialist::factory()->create();
        $proPlan = Plan::where('slug', 'specialist-pro')->firstOrFail();

        SpecialistSubscription::factory()->create([
            'specialist_id' => $trialingSpecialist->id,
            'plan_id'       => $proPlan->id,
            'status'        => SpecialistSubscription::STATUS_TRIALING,
            'trial_ends_at' => now()->addDays(30),
        ]);

        $this->assertFalse($this->resolver->allows($unsubscribedSpecialist->id, 'SPECIALIST_INTELLIGENCE'));
        $this->assertTrue($this->resolver->allows($trialingSpecialist->id, 'SPECIALIST_INTELLIGENCE'));
    }
}
