<?php

namespace Tests\Feature;

use App\Domain\Finance\Journal\JournalEntry;
use App\Domain\Finance\Journal\JournalPostingService;
use App\Models\Transaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use App\Models\BusinessCategory;
use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\ProviderUser;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganizationAdaptiveWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function seedCatalog(): array
    {
        $providerType = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            [
                'id'               => (string) Str::uuid(),
                'display_name'     => 'Salon',
                'is_independent'   => false,
                'is_owner_managed' => true,
                'is_active'        => true,
            ]
        );

        $category = BusinessCategory::firstOrCreate(
            ['slug' => 'hair_salon'],
            [
                'id'            => (string) Str::uuid(),
                'name'          => 'Hair Salon',
                'provider_type' => 'salon',
                'is_active'     => true,
            ]
        );

        return [$providerType, $category];
    }

    private function createOrgWithProvider(int $branchLimit = 5): array
    {
        [$providerType, $category] = $this->seedCatalog();

        $owner = User::factory()->create(['status' => 'active']);
        $org = Organization::create([
            'name'          => 'Acme Org',
            'slug'          => 'acme-org-' . Str::random(6),
            'type'          => Organization::TYPE_BUSINESS,
            'status'        => Organization::STATUS_ACTIVE,
            'owner_user_id' => $owner->id,
        ]);

        OrganizationMembership::create([
            'organization_id' => $org->id,
            'user_id'         => $owner->id,
            'role'            => OrganizationMembership::ROLE_OWNER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
            'accepted_at'     => now(),
        ]);

        $plan = Plan::create([
            'name'     => 'Growth',
            'slug'     => 'growth-' . Str::random(6),
            'price'    => 100,
            'currency' => 'USD',
            'limits'   => ['BRANCH' => $branchLimit, 'STAFF_SEAT' => 10],
            'features' => ['BOOKING_LOCATION_RULES' => true],
            'is_active'=> true,
        ]);

        $plan->entitlements()->create([
            'resource_code' => 'BRANCH', 'limit' => $branchLimit, 'reset_period' => 'never', 'is_active' => true,
        ]);
        Subscription::create([
            'organization_id' => $org->id,
            'plan_id'         => $plan->id,
            'status'          => 'active',
            'starts_at'       => now()->subDay(),
            'ends_at'         => now()->addMonth(),
        ]);

        $provider = Provider::create([
            'organization_id'      => $org->id,
            'provider_type_id'     => $providerType->id,
            'business_category_id' => $category->id,
            'display_name'         => 'Acme Salon',
            'slug'                 => 'acme-salon-' . Str::random(6),
            'status'               => 'active',
            'active'               => true,
        ]);

        $location = Location::create([
            'provider_id' => $provider->id,
            'name'        => 'Main Branch',
            'slug'        => 'main-branch-' . Str::random(6),
            'address'     => '123 Main St',
            'is_primary'  => true,
            'is_active'   => true,
        ]);

        ProviderUser::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id'         => $owner->id,
            'provider_id'     => $provider->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
        ]);

        return [$owner, $org, $provider, $location];
    }

    public function test_org_owner_can_create_additional_provider_and_updates_provider_count(): void
    {
        [$owner, $org] = $this->createOrgWithProvider(branchLimit: 3);

        Sanctum::actingAs($owner);

        $response = $this->withHeaders(['X-Organization-Id' => $org->id])
            ->postJson('/api/v1/organization/providers', [
                'name'          => 'Acme Studio Two',
                'category_slug' => 'hair_salon',
                'address'       => '456 Second Ave',
                'city'          => 'Kampala',
            ]);

        $response->assertCreated()
            ->assertJsonPath('provider_count', 2)
            ->assertJsonPath('provider.organization_id', $org->id)
            ->assertJsonPath('provider.primary_location.is_primary', true);

        $this->assertSame(1, Organization::count());
        $this->assertSame(1, Subscription::count());
        $this->assertSame(2, $org->providers()->count());
    }

    public function test_non_admin_org_member_cannot_create_additional_provider(): void
    {
        [, $org, $provider] = $this->createOrgWithProvider(branchLimit: 3);

        $member = User::factory()->create(['status' => 'active']);
        OrganizationMembership::create([
            'organization_id' => $org->id,
            'user_id'         => $member->id,
            'role'            => OrganizationMembership::ROLE_MEMBER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
            'accepted_at'     => now(),
        ]);

        ProviderUser::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id'         => $member->id,
            'provider_id'     => $provider->id,
            'role'            => 'manager',
            'authority_scope' => 'provider_wide',
        ]);

        Sanctum::actingAs($member);

        $this->withHeaders(['X-Organization-Id' => $org->id])
            ->postJson('/api/v1/organization/providers', [
                'name'          => 'Unauthorized Studio',
                'category_slug' => 'hair_salon',
                'address'       => '789 Third St',
            ])
            ->assertForbidden();
    }

    public function test_additional_provider_creation_respects_branch_capacity(): void
    {
        [$owner, $org] = $this->createOrgWithProvider(branchLimit: 1);

        Sanctum::actingAs($owner);

        $this->withHeaders(['X-Organization-Id' => $org->id])
            ->postJson('/api/v1/organization/providers', [
                'name'          => 'Over Limit Studio',
                'category_slug' => 'hair_salon',
                'address'       => '999 Limit Rd',
            ])
            ->assertForbidden()
            ->assertJsonPath('error', 'BRANCH_LIMIT_EXCEEDED');
    }

    public function test_location_scoped_manager_cannot_update_unassigned_location(): void
    {
        [, $org, $provider, $primaryLocation] = $this->createOrgWithProvider(branchLimit: 5);

        $otherLocation = Location::create([
            'provider_id' => $provider->id,
            'name'        => 'Branch Two',
            'slug'        => 'branch-two-' . Str::random(6),
            'address'     => '222 Branch Rd',
            'is_primary'  => false,
            'is_active'   => true,
        ]);

        $manager = User::factory()->create(['status' => 'active']);
        OrganizationMembership::create([
            'organization_id' => $org->id,
            'user_id'         => $manager->id,
            'role'            => OrganizationMembership::ROLE_MEMBER,
            'status'          => OrganizationMembership::STATUS_ACTIVE,
            'accepted_at'     => now(),
        ]);

        $pu = ProviderUser::forceCreate([
            'id' => (string) Str::uuid(),
            'user_id'         => $manager->id,
            'provider_id'     => $provider->id,
            'role'            => 'manager',
            'authority_scope' => 'location_scoped',
        ]);
        $pu->locationAuthorities()->create(['location_id' => $primaryLocation->id]);

        Sanctum::actingAs($manager);

        $this->withHeaders(['X-Organization-Id' => $org->id])
            ->patchJson("/api/v1/organization/locations/{$otherLocation->id}", [
                'name' => 'Hijacked Name',
            ])
            ->assertForbidden();

        $this->withHeaders(['X-Organization-Id' => $org->id])
            ->patchJson("/api/v1/organization/locations/{$primaryLocation->id}", [
                'name' => 'Updated Main Branch',
            ])
            ->assertOk()
            ->assertJsonPath('location.name', 'Updated Main Branch');

        $this->asRuntimeRole($provider);
        $this->withHeaders(['X-Provider-Id'=>$provider->id]);
        foreach (['all',$otherLocation->id] as $id) {
            $this->withHeaders(['X-Location-Id'=>$id])->getJson('/api/v1/transactions/summary')->assertForbidden();
            $this->getJson('/api/v1/analytics')->assertForbidden();
        }
        $this->withHeaders(['X-Location-Id'=>$primaryLocation->id])->getJson('/api/v1/transactions/summary')->assertOk();
    }
    public function test_dashboard_respects_location_and_booking_settings(): void
    {
        [$owner, $org, $provider, $location] = $this->createOrgWithProvider();
        Sanctum::actingAs($owner);
        $location->update(['accepting_online_bookings' => false]);
        $method = \App\Models\PaymentMethod::create([
            'provider_id' => $provider->id, 'type' => 'cash', 'provider' => 'cash', 'display_name' => 'Cash',
        ]);
        foreach ([[$location->id, 30, 'payment'], [null, 70, 'payment'], [$location->id, 10, 'refund']] as [$scope, $amount, $type]) {
            \App\Models\Transaction::create([
                'provider_id' => $provider->id, 'payment_method_id' => $method->id,
                'gross_amount' => $amount, 'currency' => 'UGX', 'type' => $type,
                'status' => 'completed', 'paid_at' => now(), 'internal_reference' => Str::uuid(),
                'metadata' => ['location_id' => $scope],
            ]);
        }
        $headers = ['X-Organization-Id' => $org->id, 'X-Provider-Id' => $provider->id];
        $this->withHeaders($headers + ['X-Location-Id' => $location->id])
            ->getJson('/api/v1/dashboard/operations')->assertOk()
            ->assertJsonPath('scope.location_id', $location->id)
            ->assertJsonPath('status.public_booking_enabled', false)
            ->assertJsonPath('financials.received', 30)
            ->assertJsonPath('financials.refunds', 10);
        $this->withHeaders($headers + ['X-Location-Id' => 'all'])
            ->getJson('/api/v1/dashboard/operations')->assertOk()
            ->assertJsonPath('scope.location_id', null)
            ->assertJsonPath('financials.received', 100);
    }

    public function test_dashboard_balances_follow_completed_payments(): void
    {
        $service = app(\App\Services\OperationalDashboardService::class);
        $booking = new \App\Models\Booking(['status' => 'confirmed', 'payment_snapshot' => ['totalAmount' => 100, 'currency' => 'UGX']]);
        $rows = collect();
        $booking->setRelation('transactions', $rows);
        $this->assertSame(0.0, $service->outstanding(collect([$booking])));
        $booking->status = 'completed';
        $this->assertSame(100.0, $service->outstanding(collect([$booking])));
        foreach ([['payment', 30, 70], ['payment', 70, 0], ['refund', 25, 25], ['refund', -5, 30]] as [$type, $amount, $due]) {
            $rows->push(new \App\Models\Transaction(['type' => $type, 'gross_amount' => $amount, 'currency' => 'UGX', 'status' => 'completed', 'paid_at' => now()]));
            $this->assertSame((float) $due, $service->outstanding(collect([$booking])));
        }
        $booking->status = 'cancelled';
        $this->assertSame(0.0, $service->outstanding(collect([$booking])));
        $booking->status = 'confirmed';
        $booking->payment_snapshot = null;
        $this->assertNull($service->outstanding(collect([$booking])));
    }

    public function test_public_service_details_resolve_active_service_only(): void
    {
        [, , $provider] = $this->createOrgWithProvider();
        $provider->update(['active' => true]);
        $service = \App\Models\Service::factory()->create(['provider_id' => $provider->id]);
        $url = '/api/v1/public/services/'.$service->id;
        $this->getJson($url)->assertOk()->assertJsonPath('id', $service->id)
            ->assertJsonPath('provider.id', $provider->id)->assertJsonPath('reviews', []);
        $service->update(['active' => false]);
        $this->getJson($url)->assertNotFound();
        $service->update(['active' => true]);
        $provider->update(['active' => false]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_public_provider_website_resolves_active_slug_and_published_sections(): void
    {
        [, , $provider] = $this->createOrgWithProvider();
        $provider->update(['active' => true]);
        $url = '/api/v1/providers/'.$provider->slug.'/website';
        $this->getJson($url)->assertOk()->assertJsonPath('provider.id', $provider->id)
            ->assertJsonPath('provider.slug', $provider->slug)
            ->assertJsonStructure(['brand', 'theme', 'colors' => ['primary','secondary','accent'], 'sections', 'navigation']);
        $config = \App\Models\WebsiteConfiguration::create([
            'configurable_type' => \App\Models\Provider::class, 'configurable_id' => $provider->id,
            'enabled_sections' => ['contact','hero'], 'section_order' => ['contact','team','hero'],
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('sections.order', ['contact','hero']);
        $config->forceFill(['status'=>'DRAFT'])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('sections.order.0', 'hero');
        $provider->update(['active'=>false]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_payment_workspace_scope_period_and_management(): void
    {
        [$owner, $org, $provider, $location] = $this->createOrgWithProvider();
        $location->update(['timezone' => 'Africa/Kampala']);
        Sanctum::actingAs($owner);
        $headers = ['X-Organization-Id'=>$org->id, 'X-Provider-Id'=>$provider->id, 'X-Location-Id'=>$location->id];
        $method = \App\Models\PaymentMethod::create([
            'provider_id'=>$provider->id, 'type'=>'cash', 'provider'=>'cash', 'display_name'=>'Cash',
        ]);
        foreach ([['2026-12-17 21:00:00',true],['2026-12-18 21:00:00',true],['2026-12-18 10:00:00',false]] as [$paid,$local]) {
            \App\Models\Transaction::create([
                'provider_id'=>$provider->id, 'payment_method_id'=>$method->id, 'internal_reference'=>Str::uuid(),
                'gross_amount'=>'12.34', 'net_amount'=>'12.00', 'currency'=>'USD', 'type'=>'payment',
                'status'=>'completed', 'paid_at'=>$paid, 'metadata'=>$local ? ['location_id'=>$location->id] : null,
            ]);
        }
        $url = '/api/v1/transactions?workspace=1&from=2026-12-18&to=2026-12-18';
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonCount(1,'rows')
            ->assertJsonPath('rows.0.gross_amount','12.34')->assertJsonPath('rows.0.payment_method.display_name','Cash');
        $this->getJson('/api/v1/transactions?workspace=1&from=2026-12-18&to=2026-12-17')->assertUnprocessable();
        $this->putJson('/api/v1/payment-methods/'.$method->id,['display_name'=>'Till'])->assertOk()->assertJsonPath('display_name','Till');
        $this->withHeaders(['X-Location-Id'=>(string) Str::uuid()])->getJson($url)->assertForbidden();
        $this->withHeaders(['X-Provider-Id'=>(string) Str::uuid()])->putJson('/api/v1/payment-methods/'.$method->id,['display_name'=>'Wrong'])->assertForbidden();
        $this->assertSame('Till',$method->fresh()->display_name);
    }

    public function test_fi3_currency_scope_dates_and_posted_revenue(): void
    {
        [$source,$provider,$scope] = $this->historicalFixture();
        $provider->update(['timezone'=>'Africa/Kampala']);
        $location = Location::findOrFail($scope['--location']);
        $second = Location::create(['provider_id'=>$provider->id,'name'=>'Branch','slug'=>Str::uuid(),'address'=>'Street','is_active'=>true]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 08:00:00','UTC'));
        $source->update(['paid_at'=>'2026-12-17 21:00:00']);
        $finance = app(\App\Services\Finance\FinanceAnalyticsService::class);
        $this->assertSame('unreconciled',$finance->report($provider,$location)['availability']);
        $this->assertNull($finance->report($provider,$location)['total_gross_revenue']);
        $this->assertSame('missing_account',$finance->report($provider,$second)['availability']);
        $posting = app(JournalPostingService::class);
        $posting->reconcile($source,'walk_in_sale',['event'=>'walk_in_sale']);
        $this->assertEquals(0,$finance->report($provider,$second)['total_gross_revenue']);
        foreach ([['USD',$second->id,'3.11'],['EUR',$second->id,'2.25']] as [$currency,$branch,$value]) {
            $copy = $source->replicate();
            $copy->internal_reference = (string) Str::uuid();
            $copy->currency=$currency;
            $copy->metadata=['location_id'=>$branch,'manual_event'=>'walk_in_sale'];
            $copy->gross_amount=$copy->net_amount=$value;
            $copy->save();
            $posting->postForTransaction($copy);
        }
        $this->asRuntimeRole($provider);
        $all = $finance->report($provider);
        $this->assertNull($all['total_gross_revenue']);
        $this->assertEquals(21.86,$all['by_currency']['USD']['total_gross_revenue']);
        $groups = $finance->report($provider,attribution:true)['by_currency'];
        $this->assertEquals(21.86,$groups['USD']['attribution']['services']['unattributed']);
        $this->assertEquals(2.25,$groups['EUR']['attribution']['services']['unattributed']);
        $this->assertEquals(18.75,$finance->report($provider,$location,attribution:true)['attribution']['services']['unattributed']);
        $this->assertEquals(2.25,$all['by_currency']['EUR']['total_gross_revenue']);
        $local = $finance->report($provider,$location);
        $this->assertEquals(18.75,$local['today_gross_revenue']);
        $projection = app(\App\Services\AnalyticsProjectionService::class)->compose($provider,$location);
        $this->assertEquals(18.75,$projection['today_gross_revenue']);
        $this->assertEquals(18.75,$local['revenue_trend'][29]['net_revenue']);
        $this->assertSame('2026-12-18',$local['revenue_trend'][29]['date']);
        $home = app(\App\Services\OperationalDashboardService::class)->summarize($provider,$location);
        $this->assertEquals(18.75,$home['financials']['recognized_revenue']);
        $this->assertEquals(18.75,$home['financials']['received']);
        $this->getJson('/api/v1/transactions/summary?date=2026-12-18')->assertOk()
            ->assertJsonPath('total_received',18.75)->assertJsonPath('average_sale',18.75);
        DB::table('journal_entries')->where('reference_id',(string)$source->id)->update(['status'=>'draft']);
        $check = $finance->report($provider,$location);
        $this->assertSame('unreconciled',$check['availability']);
        $this->assertNotEquals(18.75,$check['total_gross_revenue']);
    }

    public function test_fi3_foreign_finances_excluded(): void
    {
        [$other,$foreign] = $this->historicalFixture();
        app(JournalPostingService::class)->reconcile($other,'walk_in_sale',['event'=>'walk_in_sale']);
        [$provider] = $this->manualSaleFixture();
        $this->asRuntimeRole($provider);
        $this->assertSame([],app(\App\Services\Finance\FinanceAnalyticsService::class)->report($provider)['by_currency']);
        $this->withHeaders(['X-Provider-Id'=>$foreign->id])->getJson('/api/v1/transactions/summary')->assertForbidden();
        $this->getJson('/api/v1/analytics')->assertForbidden();
    }

    public function test_fi3_partial_refund_limits_release(): void
    {
        [$booking,$payment,$provider] = $this->advanceFixture();
        $refund = $payment->replicate();
        $refund->type = 'refund';
        $refund->gross_amount = $refund->net_amount = '4.03';
        $refund->internal_reference = (string) Str::uuid();
        $refund->save();
        $this->asRuntimeRole($provider);
        app(\App\Services\BookingService::class)->transitionStatus($booking,'completed');
        $this->assertEquals('14.72',JournalEntry::posted()->forReference(JournalPostingService::ADVANCE_RELEASE,$booking->id)->sole()->total_credit);
    }

    private function advanceFixture(): array
    {
        [$payment,$provider,$scope] = $this->historicalFixture();
        $booking = \App\Models\Booking::factory()->create([
            'provider_id'=>$provider->id,'location_id'=>$scope['--location'],'status'=>'in_progress',
            'payment_snapshot'=>['currency'=>'USD','totalAmount'=>'30.00'],
        ]);
        $payment->update(['booking_id'=>$booking->id,'metadata'=>['manual_event'=>'advance']]);
        app(JournalPostingService::class)->postForTransaction($payment);
        return [$booking,$payment,$provider];
    }

    public function test_sequential_advance_cannot_release_before_last_service(): void
    {
        [$booking,$payment,$provider] = $this->advanceFixture();
        $service = \App\Models\Service::factory()->create(['provider_id'=>$provider->id]);
        $booking->update(['service_id'=>$service->id]);
        foreach (['completed','scheduled'] as $i=>$status) {
            $row = $booking->bookingServices()->create(['service_id'=>$service->id,'session_status'=>$status,
                'start_time'=>now()->addHours($i),'end_time'=>now()->addHours($i+1)]);
        }
        $this->asRuntimeRole($provider);
        $lifecycle = app(\App\Services\BookingService::class);
        try {
            $lifecycle->transitionStatus($booking,'completed');
            $this->fail('Premature completion');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertFalse(JournalEntry::forReference(JournalPostingService::ADVANCE_RELEASE,$booking->id)->exists());
        }
        $row->update(['session_status'=>'completed']);
        $lifecycle->transitionStatus($booking,'completed');
        app(JournalPostingService::class)->releaseAdvances($booking);
        $this->assertEquals('18.75',JournalEntry::posted()->forReference(JournalPostingService::ADVANCE_RELEASE,$booking->id)->sole()->total_credit);
    }

    public function test_fi3_partial_advance_released_once_on_delivery(): void
    {
        [$booking,$payment,$provider] = $this->advanceFixture();
        $this->asRuntimeRole($provider);
        $service = app(\App\Services\BookingService::class);
        $service->transitionStatus($booking,'completed');
        app(JournalPostingService::class)->releaseAdvances($booking);
        $journal = JournalEntry::posted()->forReference(JournalPostingService::ADVANCE_RELEASE,$booking->id)->sole();
        $this->assertEquals('18.75',$journal->total_credit);
        $this->assertEquals($journal->total_credit,$journal->total_debit);
        $this->assertSame('customer_advances',$journal->ledgerEntries->where('type','debit')->sole()->ledgerAccount->account_type);
        $this->assertEquals(18.75,app(\App\Services\Finance\FinanceAnalyticsService::class)->report($provider,$booking->location)['today_gross_revenue']);
    }

    public function test_fi3_cancelled_and_refunded_advances_are_excluded(): void
    {
        [$booking,$payment] = $this->advanceFixture();
        $booking->update(['status'=>'cancelled']);
        app(JournalPostingService::class)->releaseAdvances($booking);
        $this->assertFalse(JournalEntry::forReference(JournalPostingService::ADVANCE_RELEASE,$booking->id)->exists());
        [$other,$paid] = $this->advanceFixture();
        $refund = $paid->replicate();
        $refund->type='refund';
        $refund->internal_reference=(string) Str::uuid();
        $refund->save();
        app(\App\Services\BookingService::class)->transitionStatus($other,'completed');
        $this->assertFalse(JournalEntry::forReference(JournalPostingService::ADVANCE_RELEASE,$other->id)->exists());
    }

    public function test_fi3_posting_failure_rolls_back_completion(): void
    {
        [$booking] = $this->advanceFixture();
        $this->mock(JournalPostingService::class)->shouldReceive('releaseAdvances')->once()->andThrow(new \RuntimeException('Failed release'));
        try {
            app(\App\Services\BookingService::class)->transitionStatus($booking,'completed');
            $this->fail('Expected failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed release',$e->getMessage());
        }
        $this->assertSame('in_progress',$booking->fresh()->status);
    }

    public function test_fi4_collection_scope_allocation_and_locked_retries(): void
    {
        [$foreign,$outside] = $this->manualSaleFixture();
        [$provider,$location,$sale] = $this->manualSaleFixture();
        $make = fn ($provider,$location) => \App\Models\Booking::factory()->create([
            'provider_id'=>$provider->id,'location_id'=>$location->id,'status'=>'completed',
            'payment_status'=>'not_required','amount_paid'=>0,'amount_due'=>0,'deposit_required'=>false,
            'payment_snapshot'=>['currency'=>'USD','totalAmount'=>'18.75'],
        ]);
        $other = $make($foreign,$outside);
        $branch = Location::create(['provider_id'=>$provider->id,'name'=>'Branch','slug'=>Str::uuid(),'address'=>'Street','is_active'=>true]);
        $elsewhere = $make($provider,$branch);
        $booking = $make($provider,$location);
        $this->asRuntimeRole($provider);
        $url = '/api/v1/transactions';
        $payload = ['booking_id'=>$booking->id,'payment_method_id'=>$sale['payment_method_id'],'type'=>'payment',
            'amount'=>'8.25','currency'=>'USD','collection'=>true,'idempotency_key'=>(string) Str::uuid()];
        $this->getJson($url.'/obligations')->assertOk()->assertJsonCount(1,'rows')->assertJsonPath('totals.USD',18.75);
        $this->getJson('/api/v1/dashboard/operations')->assertOk()->assertJsonPath('financials.outstanding',18.75);
        foreach ([$other,$elsewhere] as $target) {
            $this->postJson($url,['booking_id'=>$target->id]+$payload)->assertNotFound();
        }
        $this->postJson($url,['currency'=>'EUR']+$payload)->assertUnprocessable();
        config(['database.connections.fi4_peer'=>DB::connection()->getConfig()]);
        $peer = DB::connection('fi4_peer');
        $peer->beginTransaction();
        try {
            $peer->statement('SET LOCAL ROLE tybuel_app');
            $peer->selectOne('select pg_advisory_xact_lock(hashtextextended(?,0))',['collect:'.$provider->id.':'.$booking->id]);
            $this->postJson($url,$payload)->assertConflict();
            $this->assertSame(0,$booking->transactions()->count());
        } finally {
            $peer->rollBack();
            DB::purge('fi4_peer');
        }
        $this->postJson('/api/v1/payment-requests',$payload)->assertCreated();
        $this->postJson('/api/v1/payment-requests',$payload)->assertOk();
        $this->assertSame(0,$booking->transactions()->count());
        $id = $this->postJson($url,$payload)->assertCreated()->assertJsonPath('booking_id',$booking->id)
            ->assertJsonPath('metadata.manual_event','completed_service')->json('id');
        $this->assertSame('paid',$booking->paymentRequests()->sole()->status);
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('id',$id);
        $this->getJson($url.'/obligations')->assertJsonPath('rows.0.remaining',10.5)->assertJsonPath('rows.0.payment','partially_paid');
        $this->getJson('/api/v1/dashboard/operations')->assertJsonPath('financials.outstanding',10.5);
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->postJson($url,['amount'=>'10.51']+$payload)->assertUnprocessable();
        $this->postJson($url,['amount'=>'10.50']+$payload)->assertCreated();
        $this->postJson($url,['idempotency_key'=>(string) Str::uuid()]+$payload)->assertUnprocessable();
        $this->getJson($url.'/obligations')->assertJsonCount(0,'rows');
        $this->assertSame('paid',$booking->fresh()->payment_status);
    }

    public function test_fi4_due_status_refunds_and_deposit_cap(): void
    {
        [$provider,$location,$sale] = $this->manualSaleFixture();
        $snapshot = ['currency'=>'USD','totalAmount'=>'50.00','amountDueNow'=>'12.50','customerAction'=>'pay_now'];
        $booking = \App\Models\Booking::factory()->create([
            'provider_id'=>$provider->id,'location_id'=>$location->id,'status'=>'confirmed','deposit_required'=>true,
            'payment_status'=>'pending','amount_paid'=>0,'amount_due'=>null,'payment_snapshot'=>$snapshot,
        ]);
        $this->asRuntimeRole($provider);
        $service = app(\App\Services\Finance\BookingObligations::class);
        $this->assertEquals(12.5,$service->classify($booking)['due']);
        $this->assertEquals(37.5,$service->classify($booking)['not_due']);
        $booking->payment_snapshot = $snapshot + ['advanceDueAt'=>now()->addDay()->toIso8601String()];
        $this->assertEquals(0,$service->classify($booking)['due']);
        $booking->payment_snapshot = $snapshot + ['advanceDueAt'=>now()->subDay()->toIso8601String()];
        $this->assertSame('overdue',$service->classify($booking)['status']);
        unset($sale['sale_event']);
        $payload = ['booking_id'=>$booking->id,'collection'=>true]+$sale;
        $this->postJson('/api/v1/transactions',$payload)->assertUnprocessable();
        $this->postJson('/api/v1/transactions',['amount'=>'12.50']+$payload)->assertCreated()->assertJsonPath('metadata.manual_event','advance');
        $this->assertEquals(0,$service->classify($booking->fresh())['due']);
        $booking->refresh()->load('transactions');
        foreach (['refund','reversal'] as $type) {
            $row = $booking->transactions->first()->replicate();
            $row->type = $type;
            $row->gross_amount = '-1.25';
            $booking->transactions->push($row);
        }
        $this->assertEquals(2.5,$service->classify($booking)['due']);
        $booking->status='cancelled';
        $this->assertSame('void',$service->classify($booking)['status']);
    }

    public function test_fi5_walk_in_snapshots_performers_refund_and_replay(): void
    {
        [$provider,$location,$payload] = $this->manualSaleFixture();
        $a = \App\Models\Service::factory()->create(['provider_id'=>$provider->id,'price'=>5,'active'=>true,'name'=>'Cut']);
        $b = \App\Models\Service::factory()->create(['provider_id'=>$provider->id,'price'=>10,'active'=>true,'name'=>'Wash']);
        $staff = \App\Models\Staff::factory()->create(['provider_id'=>$provider->id,'location_id'=>$location->id,'active'=>true]);
        $person = \App\Models\Specialist::factory()->create();
        \App\Models\SpecialistAssignment::create(['provider_id'=>$provider->id,'location_id'=>$location->id,
            'specialist_id'=>$person->id,'status'=>'ACTIVE','is_primary'=>true]);
        $payload['service_lines'] = [
            ['service_id'=>$a->id,'quantity'=>2,'discount'=>'1.25','staff_id'=>$staff->id],
            ['service_id'=>$b->id,'quantity'=>1,'specialist_id'=>$person->id],
        ];
        $this->asRuntimeRole($provider);
        $url = '/api/v1/transactions';
        $receipt = $this->postJson($url,$payload)->assertCreated()
            ->assertJsonPath('metadata.service_lines.0.amount',875)
            ->assertJsonPath('metadata.service_lines.1.performer.kind','specialist')
            ->assertJsonPath('metadata.recorded_by_user_id',auth()->id());
        $a->update(['price'=>100,'name'=>'New price']);
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('id',$receipt->json('id'));
        $finance = app(\App\Services\Finance\FinanceAnalyticsService::class);
        $read = fn () => $finance->report($provider,$location,attribution:true)['attribution'];
        $initial = $read();
        $this->assertSame('Cut',$initial['services']['items'][0]['name']);
        $this->assertEquals(8.75,$initial['services']['items'][0]['revenue']);
        $this->assertEquals(18.75,$initial['performers']['attributed']);
        $this->assertSame([$staff->id,$person->id],array_column($initial['performers']['items'],'id'));
        foreach (['-2.01','-16.74'] as $index=>$amount) {
            $refund = Transaction::findOrFail($receipt->json('id'))->replicate();
            $refund->type='refund';
            $refund->gross_amount=$refund->net_amount=$amount;
            $refund->internal_reference=(string) Str::uuid();
            $refund->metadata=['original_transaction_id'=>$receipt->json('id'),'location_id'=>$location->id];
            $refund->save();
            app(JournalPostingService::class)->postForTransaction($refund);
            $this->assertEquals($index ? 0 : 16.74,$read()['services']['attributed']);
        }
    }

    public function test_fi5_rejects_foreign_service_and_unassigned_performer(): void
    {
        [$foreign] = $this->manualSaleFixture();
        [$provider,$location,$payload] = $this->manualSaleFixture();
        $make = fn ($p) => \App\Models\Service::factory()->create(['provider_id'=>$p->id,'price'=>20,'active'=>true]);
        $other = $make($foreign);
        $service = $make($provider);
        $this->asRuntimeRole($provider);
        $url = '/api/v1/transactions';
        $line = ['service_id'=>$service->id,'quantity'=>1,'discount'=>'1.25'];
        foreach ([['service_id'=>$other->id],['specialist_id'=>(string) Str::uuid()],['discount'=>'0']] as $override) {
            $this->postJson($url,$payload+['service_lines'=>[$override+$line]])->assertUnprocessable();
        }
        $this->postJson($url,$payload+['service_lines'=>[$line]])->assertCreated();
        $data = app(\App\Services\AnalyticsProjectionService::class)->compose($provider,$location);
        $this->assertEquals(18.75,$data['service_stats'][0]['revenue']);
        $this->assertEquals(18.75,$data['finance']['attribution']['performers']['unattributed']);
        $this->assertEmpty($data['staff_stats']);
    }

    public function test_fi5_precision_and_released_partial_advance(): void
    {
        $allocator = app(\App\Services\Finance\RevenueAttribution::class);
        $this->assertSame([34,33,33],$allocator->split(100,[1,1,1]));
        $this->assertSame([-1,-1,0],$allocator->split(-2,[1,1,1]));
        [$booking,$payment,$provider] = $this->advanceFixture();
        $service = \App\Models\Service::factory()->create(['provider_id'=>$provider->id,'price'=>30,'active'=>true]);
        $booking->update(['service_id'=>$service->id]);
        $this->asRuntimeRole($provider);
        $finance = app(\App\Services\Finance\FinanceAnalyticsService::class);
        $read = fn () => $finance->report($provider,$booking->location,attribution:true);
        $this->assertEmpty($read()['attribution']['services']['items'] ?? []);
        app(\App\Services\BookingService::class)->transitionStatus($booking,'completed');
        $this->assertEquals(18.75,$read()['attribution']['services']['attributed']);
        $this->assertEquals(18.75,$read()['attribution']['performers']['unattributed']);
    }

    private function manualSaleFixture(): array
    {
        [$owner, $org, $provider, $location] = $this->createOrgWithProvider();
        Sanctum::actingAs($owner);
        $this->withHeaders(['X-Organization-Id' => $org->id, 'X-Provider-Id' => $provider->id, 'X-Location-Id' => $location->id]);
        $method = \App\Models\PaymentMethod::create([
            'provider_id' => $provider->id, 'type' => 'cash', 'provider' => 'cash', 'display_name' => 'Till', 'currency' => 'USD',
        ]);
        return [$provider, $location, [
            'payment_method_id' => $method->id, 'type' => 'payment', 'sale_event' => 'walk_in_sale',
            'amount' => '18.75', 'currency' => 'USD', 'idempotency_key' => (string) Str::uuid(),
        ]];
    }

    private function asRuntimeRole(Provider $provider): void
    {
        // Mirror database/scripts/tybuel_db_setup.sql only inside the rolled-back test transaction.
        $this->assertSame('yo_salon_test', DB::selectOne('select current_database() as db')->db);
        $this->assertGreaterThan(0, DB::transactionLevel());
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO tybuel_app');
        DB::statement('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO tybuel_app');
        DB::statement('SET LOCAL ROLE tybuel_app');
        DB::selectOne("select set_config('app.current_organization_id', ?, true)", [$provider->organization_id]);
        $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');
        $this->assertFalse($role->rolsuper || $role->rolbypassrls);
    }

    private function historicalFixture(array $changes = []): array
    {
        [$provider, $location, $payload] = $this->manualSaleFixture();
        $source = Transaction::create($changes + [
            'provider_id'=>$provider->id, 'payment_method_id'=>$payload['payment_method_id'],
            'internal_reference'=>(string) Str::uuid(), 'currency'=>'USD', 'type'=>'payment',
            'gross_amount'=>'18.75', 'net_amount'=>'18.75', 'gateway_fee'=>0, 'platform_fee'=>0, 'tax_amount'=>0,
            'metadata'=>['location_id'=>$location->id], 'status'=>'completed', 'paid_at'=>'2024-01-15 10:30:00',
        ]);
        $scope = ['--organization'=>$provider->organization_id, '--provider'=>$provider->id, '--location'=>$location->id];
        $approval = ['--execute'=>true, '--transaction'=>(string) $source->id, '--approve-reference'=>$source->internal_reference,
            '--classification'=>'walk_in_sale','--evidence'=>'Reviewed signed till receipt'];
        return [$source, $provider, $scope, $approval];
    }

    private function reconcileReport(array $options, int $expected = 0): array
    {
        $status = Artisan::call('finance:reconcile-payments', $options);
        $output = Artisan::output();
        $this->assertSame($expected, $status, $output);
        return $status ? [] : json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_historical_sale_dry_run_approval_dates_and_replay(): void
    {
        [$source,$provider,$scope,$approval] = $this->historicalFixture(['notes'=>'Walk-in sale: 1x Cut']);
        $this->asRuntimeRole($provider);
        $before = $source->refresh()->getRawOriginal();
        $this->assertSame(1, $this->reconcileReport($scope)['counts']['ambiguous']);
        $this->assertSame(0, $this->reconcileReport($scope + ['--from'=>'2024-01-16'])['examined']);
        $this->reconcileReport($scope + ['--execute'=>true], 1);
        $this->reconcileReport(['--approve-reference'=>'wrong'] + $scope + $approval, 1);
        $preview = $this->reconcileReport(['--execute'=>false] + $scope + $approval);
        $this->assertSame('18.75', $preview['amounts']['USD']['eligible/payment']);
        $this->assertSame(['cash','revenue'], array_column($preview['records'][0]['postings'],'account'));
        $this->assertDatabaseMissing('ledger_accounts',['owner_id'=>$provider->id]);
        $this->assertDatabaseMissing('journal_entries',['reference_id'=>(string) $source->id]);
        $this->assertSame(1, $this->reconcileReport($scope + $approval)['counts']['posted']);
        $this->assertSame(1, $this->reconcileReport($scope + $approval)['counts']['reconciled']);
        $journal = JournalEntry::forReference(Transaction::class, (string)$source->id)->sole();
        $this->assertTrue($source->paid_at->equalTo($journal->posted_at));
        $this->assertTrue($source->paid_at->equalTo($journal->financialTransaction->posted_at));
        $this->assertTrue($journal->created_at->greaterThan($journal->posted_at));
        $this->assertSame($approval['--evidence'], $journal->metadata['reconciliation']['evidence']);
        foreach ($journal->ledgerEntries as $entry) {
            $this->assertTrue($entry->created_at->equalTo($source->paid_at));
            $this->assertSame('USD', $entry->ledgerAccount->currency);
            $this->assertSame($scope['--location'], $entry->metadata['location_id']);
        }
        $this->assertSame($before, $source->refresh()->getRawOriginal());
    }

    public function test_historical_booking_payment_and_advance_use_documented_events(): void
    {
        [$source,$provider,$scope,$approval] = $this->historicalFixture();
        $booking = \App\Models\Booking::factory()->create([
            'provider_id'=>$provider->id, 'location_id'=>$scope['--location'], 'status'=>'completed',
            'payment_snapshot'=>['currency'=>'USD','totalAmount'=>50],
        ]);
        $source->update(['booking_id'=>$booking->id, 'metadata'=>['manual_event'=>'completed_service']]);
        $advance = $source->replicate();
        $advance->internal_reference = (string) Str::uuid();
        $advance->metadata = ['manual_event'=>'advance'];
        $advance->save();
        $this->asRuntimeRole($provider);
        $this->assertSame(2, $this->reconcileReport($scope)['counts']['eligible']);
        foreach ([[$source,'revenue'],[$advance,'customer_advances']] as [$payment,$expected]) {
            $this->reconcileReport(['--transaction'=>(string)$payment->id,'--approve-reference'=>$payment->internal_reference,
                '--classification'=>$payment->metadata['manual_event'], '--evidence'=>'Documented booking event'] + $scope + $approval);
            $journal = JournalEntry::forReference(Transaction::class,(string)$payment->id)->sole();
            $this->assertSame($expected,$journal->ledgerEntries->where('type','credit')->sole()->ledgerAccount->account_type);
            $this->assertSame($scope['--location'], $journal->ledgerEntries->first()->metadata['location_id']);
        }
    }

    public function test_historical_dry_run_separates_currencies_and_unallocated_receipts(): void
    {
        [$source,$provider,$scope] = $this->historicalFixture();
        $source->update(['metadata'=>['location_id'=>$scope['--location'],'manual_event'=>'unallocated']]);
        $method = \App\Models\PaymentMethod::create([
            'provider_id'=>$provider->id, 'type'=>'card', 'provider'=>'visa', 'display_name'=>'Terminal', 'currency'=>'EUR',
        ]);
        $copy = $source->replicate();
        $copy->internal_reference = (string) Str::uuid();
        $copy->currency = 'EUR';
        $copy->payment_method_id = $method->id;
        $copy->gross_amount = $copy->net_amount = '28.20';
        $copy->save();
        $this->asRuntimeRole($provider);
        $report = $this->reconcileReport($scope);
        $this->assertSame('18.75', $report['amounts']['USD']['eligible/payment']);
        $this->assertSame('28.20', $report['amounts']['EUR']['eligible/payment']);
        foreach ($report['records'] as $row) {
            $this->assertSame('customer_advances', $row['postings'][1]['account']);
        }
        $this->assertDatabaseMissing('ledger_accounts',['owner_id'=>$provider->id]);
    }

    public function test_historical_partial_pending_failed_refund_and_foreign_scope(): void
    {
        [, $foreign, $other, $branch] = $this->createOrgWithProvider();
        [$source,$provider,$scope,$approval] = $this->historicalFixture();
        foreach (['pending','failed','refund'] as $kind) {
            $copy = $source->replicate();
            $copy->internal_reference = (string) Str::uuid();
            if ($kind === 'refund') $copy->type = 'refund';
            else $copy->status = $kind;
            $copy->save();
        }
        \App\Domain\Finance\FinancialTransaction::create([
            'transaction_number'=>Str::random(12),'type'=>'payment','description'=>'Partial fixture',
            'reference_type'=>Transaction::class,'reference_id'=>(string)$source->id,'currency'=>'USD',
            'status'=>'posted','total_amount'=>18.75,'posted_at'=>now(),
        ]);
        $this->asRuntimeRole($provider);
        $report = $this->reconcileReport($scope);
        $this->assertSame(2,$report['counts']['skipped']);
        $this->assertSame(1,$report['counts']['ambiguous']);
        $this->assertSame(1,$report['counts']['inconsistent']);
        $this->reconcileReport($scope + $approval, 1);
        foreach (['--organization'=>$foreign->id,'--provider'=>$other->id,'--location'=>$branch->id] as $key=>$value) {
            $this->reconcileReport([$key=>$value] + $scope + $approval, 1);
        }
        $this->assertDatabaseMissing('journal_entries',['reference_id'=>(string)$source->id]);
    }

    public function test_historical_concurrent_lock_and_posting_rollback(): void
    {
        [$source,$provider,$scope,$approval] = $this->historicalFixture();
        $this->asRuntimeRole($provider);
        config(['database.connections.fi2_peer'=>DB::connection()->getConfig()]);
        $peer = DB::connection('fi2_peer');
        $peer->beginTransaction();
        try {
            $peer->statement('SET LOCAL ROLE tybuel_app');
            $peer->selectOne('select pg_advisory_xact_lock(hashtextextended(?,0))',['reconcile:'.$provider->id.':'.$source->id]);
            $this->reconcileReport($scope + $approval, 1);
        } finally {
            $peer->rollBack();
            DB::purge('fi2_peer');
        }
        $this->assertDatabaseMissing('ledger_accounts',['owner_id'=>$provider->id]);
        $original = app(JournalPostingService::class);
        $this->partialMock(JournalPostingService::class, function ($mock) use ($original) {
            $mock->shouldReceive('preview')->andReturnUsing([$original,'preview']);
            $mock->shouldReceive('reconcile')->once()->andReturnUsing(function (...$args) use ($original) {
                $original->reconcile(...$args);
                throw new \RuntimeException('Simulated failure after journal creation');
            });
        });
        $this->reconcileReport($scope + $approval, 1);
        $this->assertDatabaseMissing('ledger_accounts',['owner_id'=>$provider->id]);
        $this->assertDatabaseMissing('journal_entries',['reference_id'=>(string)$source->id]);
    }

    public function test_manual_sale_posts_once_under_runtime_role(): void
    {
        [, , $otherProvider, $otherLocation] = $this->createOrgWithProvider();
        [$provider, $location, $payload] = $this->manualSaleFixture();
        $this->asRuntimeRole($provider);
        $this->withHeaders(['X-Provider-Id' => $otherProvider->id, 'X-Location-Id' => $otherLocation->id])
            ->postJson('/api/v1/transactions', $payload)->assertForbidden();
        $this->withHeaders(['X-Provider-Id' => $provider->id, 'X-Location-Id' => $location->id]);
        $url = '/api/v1/transactions';
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('booking_id', null)
            ->assertJsonPath('metadata.location_id', $location->id)->json('id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($url, ['amount' => '12.00'] + $payload)->assertConflict();
        app(JournalPostingService::class)->postForTransaction(Transaction::findOrFail($id));
        $journal = JournalEntry::posted()->forReference(Transaction::class, (string) $id)->sole();
        $this->assertSame('USD', $journal->financialTransaction->currency);
        $rows = $journal->ledgerEntries;
        $this->assertCount(2, $rows);
        foreach (['debit' => 'cash', 'credit' => 'revenue'] as $side => $account) {
            $row = $rows->where('type', $side)->sole();
            $this->assertEquals('18.75', $row->amount);
            $this->assertSame($provider->id, $row->ledgerAccount->owner_id);
            $this->assertSame($account, $row->ledgerAccount->account_type);
            $this->assertSame('USD', $row->ledgerAccount->currency);
            $this->assertSame($location->id, $row->metadata['location_id']);
        }
    }

    public function test_manual_sale_rejects_foreign_method_wrong_currency_and_failed_posting(): void
    {
        [, , $other] = $this->createOrgWithProvider();
        $foreign = \App\Models\PaymentMethod::create([
            'provider_id' => $other->id, 'type' => 'cash', 'provider' => 'cash', 'display_name' => 'Other', 'currency' => 'USD',
        ]);
        [$provider, , $payload] = $this->manualSaleFixture();
        $url = '/api/v1/transactions';
        $this->postJson($url, ['payment_method_id' => $foreign->id] + $payload)->assertNotFound();
        $this->postJson($url, ['currency' => 'EUR'] + $payload)->assertUnprocessable();
        $this->mock(JournalPostingService::class)->shouldReceive('postForTransaction')->once()->andThrow(new \RuntimeException('Posting failed'));
        $this->postJson($url, $payload)->assertStatus(500);
        $this->assertDatabaseMissing('transactions', ['provider_id' => $provider->id]);
        $this->assertDatabaseMissing('ledger_accounts', ['owner_id' => $provider->id]);
    }

    public function test_manual_sale_non_completed_sources_never_post(): void
    {
        [$provider, , $payload] = $this->manualSaleFixture();
        foreach (['pending','failed'] as $status) {
            $source = Transaction::create([
                'provider_id'=>$provider->id, 'payment_method_id'=>$payload['payment_method_id'],
                'status'=>$status, 'internal_reference'=>Str::uuid(), 'currency'=>'USD',
                'gross_amount'=>18, 'net_amount'=>18, 'type'=>'payment',
            ]);
            app(JournalPostingService::class)->postForTransaction($source);
            $this->assertFalse(JournalEntry::forReference(Transaction::class, (string) $source->id)->exists());
        }
    }

    public function test_posted_revenue_and_receipts_remain_separate_across_locations(): void
    {
        [$owner, $org, $provider, $first] = $this->createOrgWithProvider();
        Sanctum::actingAs($owner);
        $second = Location::create([
            'provider_id' => $provider->id, 'name' => 'Second', 'slug' => 'second-' . Str::random(6),
            'address' => 'Second Street', 'is_active' => true, 'accepting_online_bookings' => true,
        ]);
        $first->update(['accepting_online_bookings' => false]);
        $headers = ['X-Organization-Id' => $org->id, 'X-Provider-Id' => $provider->id];
        $method = \App\Models\PaymentMethod::create([
            'provider_id' => $provider->id, 'type' => 'cash', 'provider' => 'cash', 'display_name' => 'Cash',
        ]);
        $this->withHeaders($headers + ['X-Location-Id' => $first->id])
            ->getJson('/api/v1/dashboard/operations')->assertOk()
            ->assertJsonPath('financials.recognized_revenue', null)
            ->assertJsonPath('revenue_notice', fn ($notice) => str_contains($notice, 'No revenue ledger account'));
        $posting = app(\App\Domain\Finance\Journal\JournalPostingService::class);
        // A counter sale, its reversal, a second branch, and an unattributed historical receipt.
        foreach ([[$first->id, 100], [$first->id, -20], [$second->id, 40], [null, 60]] as [$branch, $amount]) {
            $tx = \App\Models\Transaction::create([
                'provider_id' => $provider->id, 'payment_method_id' => $method->id,
                'gross_amount' => $amount, 'net_amount' => $amount, 'currency' => 'UGX',
                'type' => $amount < 0 ? 'refund' : 'payment', 'status' => 'completed',
                'paid_at' => now(), 'internal_reference' => Str::uuid(),
                'metadata' => $branch ? ['location_id' => $branch] : null,
            ]);
            $posting->postForTransaction($tx);
            $posting->postForTransaction($tx);
            $this->assertSame(1, \App\Domain\Finance\Journal\JournalEntry::forReference(
                \App\Models\Transaction::class, (string) $tx->id
            )->posted()->count());
        }

        // An unallocated receipt is a liability, not recognized revenue.
        $this->withHeaders($headers + ['X-Location-Id' => $first->id])
            ->postJson('/api/v1/transactions', [
                'idempotency_key' => (string) Str::uuid(),
                'payment_method_id' => $method->id, 'type' => 'payment', 'amount' => 15, 'currency' => 'UGX',
            ])->assertCreated()->assertJsonPath('metadata.location_id', $first->id);

        foreach ([[$first->id, 115, 20, 80, false], [$second->id, 40, 0, 40, true],
                  ['all', 215, 20, 180, null], [$first->id, 115, 20, 80, false]] as [$scope, $received, $refund, $revenue, $online]) {
            $this->withHeaders($headers + ['X-Location-Id' => $scope])
                ->getJson('/api/v1/dashboard/operations')->assertOk()
                ->assertJsonPath('financials.received', $received)
                ->assertJsonPath('financials.refunds', $refund)
                ->assertJsonPath('financials.recognized_revenue', $revenue)
                ->assertJsonPath('revenue_notice', null)
                ->assertJsonPath('payment_activity', fn ($days) => array_sum(array_column($days, 'amount')) == $received)
                ->assertJsonPath('status.public_booking_enabled', $online);
            $this->getJson('/api/v1/transactions/summary')->assertOk()
                ->assertJsonPath('total_received', $received)->assertJsonPath('total_refunds', $refund);
        }
        $this->getJson('/api/v1/organization/locations')->assertOk()->assertJsonCount(2, 'locations');
        $this->getJson('/api/v1/organization/providers')->assertOk()->assertJsonCount(1, 'providers');
        $this->getJson('/api/v1/organization/people/workforce')->assertOk()->assertJsonStructure(['people']);
        $this->getJson('/api/v1/organization/members')->assertOk()->assertJsonStructure(['members']);
    }

    public function test_walk_in_uses_the_active_location_even_when_public_booking_is_paused(): void
    {
        [$owner, $org, $provider, $location] = $this->createOrgWithProvider();
        Sanctum::actingAs($owner);
        $location->update(['accepting_online_bookings' => false]);
        $other = Location::create([
            'provider_id' => $provider->id, 'name' => 'Other', 'slug' => 'other-' . Str::random(6),
            'address' => 'Other Street', 'is_active' => true,
        ]);
        $service = \App\Models\Service::factory()->create(['provider_id' => $provider->id, 'price' => 5000]);
        $this->withHeaders(['X-Organization-Id' => $org->id, 'X-Provider-Id' => $provider->id, 'X-Location-Id' => $location->id]);
        $payload = [
            'provider_id' => $provider->id, 'service_id' => [$service->id], 'customer_name' => 'Walk-in Guest',
            'date' => now('Africa/Kampala')->toDateString(), 'time' => now('Africa/Kampala')->format('H:i'),
            'internal_booking' => true, 'status' => 'pending',
        ];
        $this->postJson('/api/v1/bookings', $payload + ['location_id' => $other->id])->assertForbidden();
        $response = $this->postJson('/api/v1/bookings', $payload + ['location_id' => $location->id]);
        $this->assertTrue($response->isSuccessful(), $response->json('message') ?? 'Walk-in failed');
        $this->assertDatabaseHas('bookings', ['location_id' => $location->id, 'provider_id' => $provider->id]);
        $this->assertDatabaseMissing('bookings', ['location_id' => $other->id]);
        $booking = \App\Models\Booking::where('location_id', $location->id)->sole();
        $this->getJson('/api/v1/dashboard/operations')->assertOk()
            ->assertJsonPath('financials.booking_value_today', 5000)
            ->assertJsonPath('financials.received', 0)->assertJsonPath('financials.outstanding', 0);
        $method = \App\Models\PaymentMethod::create([
            'provider_id' => $provider->id, 'type' => 'cash', 'provider' => 'cash', 'display_name' => 'Cash',
        ]);
        foreach ([[2000, 3000, 'partially_paid'], [3000, 0, 'paid']] as [$amount, $due, $status]) {
            if ($due === 0) $booking->update(['status' => 'completed']);
            $receipt = $this->postJson('/api/v1/transactions', [
                'idempotency_key' => (string) Str::uuid(),
                'payment_method_id' => $method->id, 'booking_id' => $booking->id,
                'type' => 'payment', 'amount' => $amount, 'currency' => 'UGX',
            ])->assertCreated();
            $journal = JournalEntry::posted()->forReference(Transaction::class, (string) $receipt->json('id'))->sole();
            $credit = $journal->ledgerEntries->where('type', 'credit')->sole();
            $this->assertSame($due === 0 ? 'revenue' : 'customer_advances', $credit->ledgerAccount->account_type);
            $this->assertEquals($amount, $credit->amount);
            $this->assertSame($status, $booking->refresh()->payment_status);
            $this->getJson('/api/v1/dashboard/operations')->assertOk()
                ->assertJsonPath('financials.received', 5000 - $due)
                ->assertJsonPath('financials.outstanding', 0);
        }
    }

    public function test_workspace_calendar_keeps_late_bookings_on_their_business_day(): void
    {
        [$owner, $org, $provider, $location] = $this->createOrgWithProvider();
        Sanctum::actingAs($owner);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 21:10:00', 'UTC'));
        $location->update(['timezone' => 'Africa/Kampala']);
        $this->withHeaders(['X-Organization-Id' => $org->id, 'X-Provider-Id' => $provider->id, 'X-Location-Id' => $location->id]);
        $service = \App\Models\Service::factory()->create(['provider_id' => $provider->id, 'duration' => 45, 'price' => 5000]);
        \App\Models\ProviderSchedule::forceCreate([
            'provider_id' => $provider->id, 'day_of_week' => 4, 'effective_date' => '2026-01-01',
            'open_time' => '09:00:00', 'close_time' => '18:00:00', 'is_closed' => false, 'status' => 'ACTIVE',
        ]);
        $this->getJson('/api/v1/bookings/schedule-hours?date=2026-12-17')->assertOk()
            ->assertJsonPath('is_closed', false)->assertJsonPath('open_time', '09:00:00');
        $this->getJson('/api/v1/bookings/available-slots?date=2026-12-17&service_id='.$service->id)
            ->assertOk()->assertJsonStructure(['slots', 'operating_hours']);
        foreach (['2026-12-14', '2026-12-17'] as $date) {
            $this->postJson('/api/v1/bookings', [
                'provider_id' => $provider->id, 'location_id' => $location->id,
                'service_id' => [$service->id], 'customer_name' => 'Guest',
                'date' => $date, 'time' => '23:29', 'internal_booking' => true,
            ])->assertSuccessful();
        }
        $this->getJson('/api/v1/bookings?date=today')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.scheduled.date', '2026-12-17')
            ->assertJsonPath('0.scheduled.timezone', 'Africa/Kampala')
            ->assertJsonPath('0.scheduled.end_time', '00:14');
        $this->getJson('/api/v1/bookings?date=2026-12-14')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.scheduled.date', '2026-12-14');
    }

    public function test_schedule_identity_and_price_are_scoped_to_the_linked_client_and_snapshot(): void
    {
        [$owner, $org, $provider, $location] = $this->createOrgWithProvider();
        Sanctum::actingAs($owner);
        $this->withHeaders(['X-Organization-Id' => $org->id, 'X-Provider-Id' => $provider->id, 'X-Location-Id' => $location->id]);
        $service = \App\Models\Service::factory()->create(['provider_id' => $provider->id, 'price' => 5000]);
        $this->postJson('/api/v1/bookings', [
            'provider_id' => $provider->id, 'location_id' => $location->id, 'service_id' => [$service->id],
            'customer_name' => 'Named Guest', 'date' => now('Africa/Kampala')->toDateString(),
            'time' => '10:00', 'internal_booking' => true,
        ])->assertSuccessful();
        $booking = \App\Models\Booking::where('provider_id', $provider->id)->sole();
        $member = \App\Models\Staff::create(['provider_id' => $provider->id, 'location_id' => $location->id,
            'name' => 'Directory test', 'active' => true]);
        $this->getJson('/api/v1/staff?directory=1')->assertOk()->assertJsonFragment(['name' => $member->name])
            ->assertJsonMissingPath('0.user')->assertJsonMissingPath('0.commission_rate');
        $this->getJson('/api/v1/services?activity=1')->assertOk()
            ->assertJsonPath('0.bookings_count', 1)->assertJsonCount(7, '0.activity');
        $service->update(['price' => 9000]);
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonPath('0.customer.identity', 'guest')
            ->assertJsonPath('0.booked_price', 5000)->assertJsonPath('0.booked_currency', 'UGX');
        \App\Models\PortalAccount::create([
            'customer_id' => $booking->customer_id, 'email' => 'private@example.test', 'password' => bcrypt(Str::random()),
        ]);
        $booking->update(['payment_snapshot' => null]);
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonPath('0.customer.identity', 'registered')
            ->assertJsonPath('0.booked_price', null)->assertJsonMissingPath('0.customer.portal_account')
            ->assertDontSee('private@example.test');
        $this->getJson('/api/v1/customers/'.$booking->customer_id.'/bookings')->assertOk()->assertJsonCount(1);
        $this->getJson('/api/v1/client-directory')->assertOk()->assertJsonCount(1, 'clients')
            ->assertJsonPath('clients.0.portal', 'Connected')->assertDontSee('private@example.test')->assertJsonMissingPath('clients.0.guest_token');
        $listedId = $this->getJson('/api/v1/client-directory')->json('clients.0.id');
        $this->assertSame($booking->customer_id, $listedId);
        $profile = '/api/v1/client-directory/'.$listedId;
        $this->getJson($profile)->assertOk()->assertJsonCount(1, 'history')->assertJsonPath('finance.balance', null);
        $this->withHeader('X-Location-Id', 'all')->postJson('/api/v1/customers', [
            'name' => 'No history', 'phone' => '0771234567',
        ])->assertCreated();
        $this->getJson('/api/v1/client-directory')->assertOk()->assertJsonCount(2, 'clients');
        $this->getJson('/api/v1/client-directory?scope=unassigned')->assertOk()->assertJsonCount(0, 'clients');
        $other = Location::create([
            'provider_id' => $provider->id, 'name' => 'Second', 'slug' => 'second-' . Str::random(6),
            'address' => 'Second Street', 'is_active' => true,
        ]);
        $this->withHeader('X-Location-Id', $other->id)
            ->getJson('/api/v1/customers/'.$booking->customer_id.'/bookings')->assertOk()->assertJsonCount(0);
        $this->withHeader('X-Location-Id', $location->id);
        $this->withHeader('X-Location-Id', $other->id)->getJson($profile)->assertNotFound();
        $this->getJson('/api/v1/client-directory')->assertOk()->assertJsonCount(0, 'clients');
        $this->withHeader('X-Location-Id', $location->id);
        $booking->customer->providers()->detach($provider->id);
        $this->getJson($profile)->assertForbidden();
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonMissingPath('0.customer.identity')
            ->assertJsonPath('0.customer.id', null);
    }
}
