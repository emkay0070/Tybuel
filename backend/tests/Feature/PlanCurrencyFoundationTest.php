<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SpecialistAccount;
use App\Models\User;
use App\Services\OrganizationService;
use App\Services\SpecialistRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * UGX Currency Foundation verification.
 */
class PlanCurrencyFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_plans_have_ugx_currency_and_specialist_packages_match_approved_prices(): void
    {
        $plans = Plan::all();
        $this->assertNotEmpty($plans);

        foreach ($plans as $plan) {
            $this->assertSame('UGX', $plan->currency);
        }

        $starter = Plan::where('slug', 'specialist-starter')->firstOrFail();
        $this->assertSame('UGX', $starter->currency);
        $this->assertSame('15000.00', (string) $starter->monthly_price);
        $this->assertSame('150000.00', (string) $starter->yearly_price);
        $this->assertTrue((bool) $starter->is_active);

        $pro = Plan::where('slug', 'specialist-pro')->firstOrFail();
        $this->assertSame('UGX', $pro->currency);
        $this->assertSame('35000.00', (string) $pro->monthly_price);
        $this->assertSame('350000.00', (string) $pro->yearly_price);
        $this->assertTrue((bool) $pro->is_active);
    }

    public function test_membership_plans_and_specialist_plans_endpoints_expose_currency(): void
    {
        $user = User::factory()->create();
        app(OrganizationService::class)->createForBusinessOwner($user, ['name' => 'Currency Test Org']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/membership/plans?provider_type=salon')
            ->assertStatus(200)
            ->assertJsonPath('plans.0.currency', 'UGX');

        $reg = app(SpecialistRegistrationService::class)->register(
            'Currency Specialist',
            'currency-spec-' . Str::random(6) . '@example.com',
            'SecretPass123!'
        );
        $account = SpecialistAccount::findOrFail($reg['account_id']);

        $this->actingAs($account, 'specialist')
            ->getJson('/api/v1/specialist-portal/plans')
            ->assertStatus(200)
            ->assertJsonPath('plans.0.slug', 'specialist-starter')
            ->assertJsonPath('plans.0.currency', 'UGX')
            ->assertJsonPath('plans.0.pricing_configured', true)
            ->assertJsonPath('plans.1.slug', 'specialist-pro')
            ->assertJsonPath('plans.1.currency', 'UGX')
            ->assertJsonPath('plans.1.pricing_configured', true);
    }
}
