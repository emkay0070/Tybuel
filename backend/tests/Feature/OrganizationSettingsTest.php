<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\ProviderUser;
use App\Models\Specialist;
use App\Models\SpecialistAccount;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M4 — Essential Organization Settings.
 */
class OrganizationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private OrganizationService $orgService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgService = app(OrganizationService::class);
    }

    private function createSpecialistAccount(string $name = 'Specialist Owner'): SpecialistAccount
    {
        $email = 'spec-' . Str::random(8) . '@example.com';

        $specialist = Specialist::create([
            'name'   => $name,
            'email'  => $email,
            'phone'  => '+2567' . rand(10000000, 99999999),
            'active' => true,
        ]);

        return SpecialistAccount::create([
            'id'            => (string) Str::uuid(),
            'specialist_id' => $specialist->id,
            'email'         => $email,
            'password'      => Hash::make('password123'),
            'is_active'     => true,
        ]);
    }

    private function createProviderForOrg(Organization $org, string $name = 'Org Salon'): Provider
    {
        $type = ProviderType::firstOrCreate(
            ['key' => 'salon'],
            ['display_name' => 'Salon', 'is_active' => true]
        );

        return Provider::create([
            'organization_id'  => $org->id,
            'provider_type_id' => $type->id,
            'display_name'     => $name,
            'slug'             => Str::slug($name) . '-' . Str::random(5),
            'status'           => 'active',
        ]);
    }

    public function test_organization_owner_and_admin_can_update_profile_and_preserve_omitted_fields(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, [
            'name'        => 'Initial Org',
            'email'       => 'initial@example.com',
            'phone'       => '+1-555-0100',
            'description' => 'Initial description',
        ]);
        $this->orgService->addMember($org, $admin, OrganizationMembership::ROLE_ADMIN);

        // Owner updates name and email; phone and description must remain unchanged
        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization', [
                'name'  => '  Updated Org Name  ',
                'email' => 'owner-updated@example.com',
            ])
            ->assertStatus(200)
            ->assertJsonPath('organization.name', 'Updated Org Name')
            ->assertJsonPath('organization.email', 'owner-updated@example.com')
            ->assertJsonPath('organization.phone', '+1-555-0100')
            ->assertJsonPath('organization.description', 'Initial description');

        // Admin updates phone and clears description
        Auth::forgetGuards();
        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/v1/organization', [
                'phone'       => '+1-555-0199',
                'description' => '',
            ])
            ->assertStatus(200)
            ->assertJsonPath('organization.name', 'Updated Org Name')
            ->assertJsonPath('organization.email', 'owner-updated@example.com')
            ->assertJsonPath('organization.phone', '+1-555-0199')
            ->assertJsonPath('organization.description', null);

        $this->assertDatabaseHas('organizations', [
            'id'          => $org->id,
            'name'        => 'Updated Org Name',
            'email'       => 'owner-updated@example.com',
            'phone'       => '+1-555-0199',
            'description' => null,
        ]);
    }

    public function test_specialist_principal_owner_and_admin_can_update_profile(): void
    {
        $specialistOwner = $this->createSpecialistAccount('Spec Owner');
        $specialistAdmin = $this->createSpecialistAccount('Spec Admin');
        $org = $this->orgService->createPersonalForSpecialistPrincipal($specialistOwner, [
            'name' => 'Solo Practice',
        ]);
        $this->orgService->addMember($org, $specialistAdmin, OrganizationMembership::ROLE_ADMIN);

        $this->actingAs($specialistOwner, 'specialist')
            ->patchJson('/api/v1/organization', [
                'name'  => 'Solo Practice Updated',
                'email' => 'solo@example.com',
            ])
            ->assertStatus(200)
            ->assertJsonPath('organization.name', 'Solo Practice Updated')
            ->assertJsonPath('organization.email', 'solo@example.com');

        Auth::forgetGuards();
        $this->actingAs($specialistAdmin, 'specialist')
            ->patchJson('/api/v1/organization', [
                'phone'       => '+1-555-0202',
                'description' => 'Specialist practice bio',
            ])
            ->assertStatus(200)
            ->assertJsonPath('organization.phone', '+1-555-0202')
            ->assertJsonPath('organization.description', 'Specialist practice bio');
    }

    public function test_member_and_provider_only_user_receive_403(): void
    {
        $owner = User::factory()->create();
        $orgMember = User::factory()->create();
        $providerOnlyUser = User::factory()->create();

        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Protected Org']);
        $this->orgService->addMember($org, $orgMember, OrganizationMembership::ROLE_MEMBER);
        $provider = $this->createProviderForOrg($org, 'Protected Salon');

        // Provider owner who is NOT an Organization member
        DB::table('provider_users')->insert([
            'id'              => (string) Str::uuid(),
            'provider_id'     => $provider->id,
            'user_id'         => $providerOnlyUser->id,
            'role'            => 'owner',
            'authority_scope' => 'provider_wide',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $this->actingAs($orgMember, 'sanctum')
            ->patchJson('/api/v1/organization', ['name' => 'Hacked By Member'])
            ->assertStatus(403);

        Auth::forgetGuards();
        $this->actingAs($providerOnlyUser, 'sanctum')
            ->patchJson('/api/v1/organization', ['name' => 'Hacked By Provider User'])
            ->assertStatus(403);

        $this->assertSame('Protected Org', $org->fresh()->name);
    }

    public function test_validation_rejects_empty_name_invalid_email_and_empty_payload(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, [
            'name'  => 'Valid Org',
            'email' => 'valid@example.com',
        ]);

        // Empty name
        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization', ['name' => '   '])
            ->assertStatus(422);

        // Invalid email
        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization', ['email' => 'not-an-email'])
            ->assertStatus(422);

        // Empty payload
        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization', [])
            ->assertStatus(422);

        $this->assertSame('Valid Org', $org->fresh()->name);
        $this->assertSame('valid@example.com', $org->fresh()->email);
    }

    public function test_immutable_fields_cannot_be_modified(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Immutable Guard Org']);
        $originalSlug = $org->slug;

        // Payload containing ONLY immutable fields is rejected as empty
        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization', [
                'slug'          => 'hijacked-slug',
                'type'          => 'personal',
                'status'        => 'suspended',
                'owner_user_id' => $otherUser->id,
            ])
            ->assertStatus(422);

        // Payload mixing valid + immutable fields updates only allowed fields
        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/organization', [
                'name'          => 'Renamed Safely',
                'slug'          => 'hijacked-slug',
                'type'          => 'personal',
                'status'        => 'suspended',
                'owner_user_id' => $otherUser->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('organization.name', 'Renamed Safely')
            ->assertJsonPath('organization.slug', $originalSlug)
            ->assertJsonPath('organization.type', 'business')
            ->assertJsonPath('organization.status', 'active')
            ->assertJsonPath('organization.owner_user_id', $owner->id);
    }

    public function test_organization_a_cannot_update_organization_b(): void
    {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();
        $orgA = $this->orgService->createForBusinessOwner($ownerA, ['name' => 'Org A']);
        $orgB = $this->orgService->createForBusinessOwner($ownerB, ['name' => 'Org B']);

        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgB->id)
            ->patchJson('/api/v1/organization', ['name' => 'Tampered Org B'])
            ->assertStatus(403);

        $this->assertSame('Org A', $orgA->fresh()->name);
        $this->assertSame('Org B', $orgB->fresh()->name);
    }

    public function test_update_profile_respects_real_postgresql_rls_under_tybuel_app(): void
    {
        $rlsConn = DB::connection('pgsql_tybuel');
        $adminConn = DB::connection('pgsql_tybuel_admin');

        try {
            $rlsConn->getPdo();
            $adminConn->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Real PostgreSQL RLS connection unavailable: ' . $e->getMessage());
        }

        $roleInfo = $rlsConn->selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = CURRENT_USER');
        $this->assertFalse((bool) $roleInfo->rolsuper);
        $this->assertFalse((bool) $roleInfo->rolbypassrls);

        $orgAId = (string) Str::uuid();
        $orgBId = (string) Str::uuid();
        $ownerAId = null;
        $ownerBId = null;

        try {
            $ownerAId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Settings Owner A',
                'email'      => 'rls-settings-a-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $ownerBId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Settings Owner B',
                'email'      => 'rls-settings-b-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $adminConn->table('organizations')->insert([
                [
                    'id'            => $orgAId,
                    'name'          => 'RLS Org A',
                    'slug'          => 'rls-org-a-' . Str::random(6),
                    'type'          => 'business',
                    'status'        => 'active',
                    'owner_user_id' => $ownerAId,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ],
                [
                    'id'            => $orgBId,
                    'name'          => 'RLS Org B',
                    'slug'          => 'rls-org-b-' . Str::random(6),
                    'type'          => 'business',
                    'status'        => 'active',
                    'owner_user_id' => $ownerBId,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ],
            ]);

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();
            $rlsConn->statement("SELECT set_config('app.current_organization_id', ?, true)", [$orgAId]);

            try {
                $orgA = Organization::findOrFail($orgAId);
                $updated = $this->orgService->updateProfile($orgA, [
                    'name'  => 'RLS Org A Updated',
                    'email' => 'rls-a-updated@example.com',
                ]);

                $this->assertSame('RLS Org A Updated', $updated->name);
                $this->assertSame('rls-a-updated@example.com', $updated->email);

                // Under Org A RLS context, Org B is invisible and cannot be updated
                $this->assertNull(Organization::find($orgBId));
                $affectedB = $rlsConn->table('organizations')
                    ->where('id', $orgBId)
                    ->update(['name' => 'Cross Tenant Tamper']);
                $this->assertSame(0, $affectedB);
            } finally {
                if ($rlsConn->transactionLevel() > 0) {
                    $rlsConn->rollBack();
                }
                DB::setDefaultConnection($previousDefault);
            }
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('organizations')->whereIn('id', [$orgAId, $orgBId])->delete();
            if ($ownerAId) {
                $adminConn->table('users')->where('id', $ownerAId)->delete();
            }
            if ($ownerBId) {
                $adminConn->table('users')->where('id', $ownerBId)->delete();
            }
        }
    }
}
