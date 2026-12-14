<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\Organization;
use App\Models\PlatformPaymentAuditLog;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\Subscription;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PO-5 — Integrated Platform Workspace acceptance regressions.
 *
 * Both cases were found during the PO-5 browser acceptance pass against live
 * local data and are reproduced here so they cannot return unnoticed:
 *
 *  1. The Organizations directory projected a subscription row whose SELECT did
 *     not include `created_at`, which `presentSubscriptionRow()` reads
 *     unguarded — HTTP 500 for any organisation holding a subscription.
 *  2. The Audit Logs workspace defaults to "all domains" (no `domain` query
 *     parameter). The service keyed the union projection off `null`, so an
 *     empty string produced an empty union (`from () audit`) — HTTP 500.
 */
class PlatformWorkspaceIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(string $role = PlatformRole::PLATFORM_OWNER): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->platform_role = $role;
        return $user;
    }

    private function createOrganizationWithLiveSubscription(): Organization
    {
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationService::class)->createForBusinessOwner($owner, [
            'name' => 'PO5 Org ' . Str::random(5),
        ]);

        $salonType = ProviderType::byKey('salon')->firstOrFail();
        $provider = Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $salonType->id,
            'display_name'     => 'PO5 Salon ' . Str::random(4),
            'slug'             => 'po5-salon-' . Str::random(6),
            'status'           => 'active',
        ]);

        Subscription::create([
            'organization_id' => $org->id,
            'provider_id'     => $provider->id,
            'plan_id'         => Plan::where('slug', 'starter')->firstOrFail()->id,
            'status'          => 'active',
            'billing_cycle'   => 'monthly',
            'starts_at'       => now()->subDays(10),
            'renews_at'       => now()->addDays(20),
            'ends_at'         => now()->addDays(20),
        ]);

        return $org;
    }

    public function test_organizations_directory_lists_an_organisation_that_holds_a_live_subscription(): void
    {
        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $org = $this->createOrganizationWithLiveSubscription();

        $this->json('GET', '/api/v1/admin/platform-ecosystem/organizations')
            ->assertStatus(200)
            ->assertJsonStructure(['items', 'meta']);

        $row = collect($this->json('GET', '/api/v1/admin/platform-ecosystem/organizations')->json('items'))
            ->firstWhere('id', $org->id);

        $this->assertNotNull($row, 'The subscribed organisation must appear in the directory.');
        $this->assertArrayHasKey('subscription', $row);
        $this->assertSame('active', $row['subscription']['status'] ?? null);
        $this->assertNotEmpty($row['subscription']['created_at'] ?? null);
    }

    public function test_audit_log_list_without_a_domain_filter_returns_all_domains(): void
    {
        PlatformPaymentAuditLog::create([
            'action'         => 'gateway_payment_initialized',
            'subject_type'   => 'invoice_payment',
            'subject_id'     => (string) Str::uuid(),
            'billing_domain' => 'organization',
            'metadata'       => ['reference' => 'po5-probe'],
        ]);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        // The workspace's default view sends no `domain` parameter at all.
        $response = $this->json('GET', '/api/v1/admin/platform-audit?page=1&per_page=25')
            ->assertStatus(200)
            ->assertJsonStructure(['items', 'meta']);

        $this->assertNotEmpty($response->json('items'));
        $this->assertContains(
            'financial',
            array_unique(array_column($response->json('items'), 'domain'))
        );

        // An explicitly supported domain filter still resolves to its own union.
        $this->json('GET', '/api/v1/admin/platform-audit?domain=financial')
            ->assertStatus(200);
    }
}
