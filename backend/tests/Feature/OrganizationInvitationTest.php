<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\Location;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Provider;
use App\Models\ProviderType;
use App\Models\ProviderUser;
use App\Models\ProviderUserLocation;
use App\Models\Staff;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3-E1 — Unified Organization Invitations: Backend Foundation.
 */
class OrganizationInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected OrganizationService $orgService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orgService = app(OrganizationService::class);
    }

    protected function createProviderForOrg(Organization $org, string $name = 'Salon'): Provider
    {
        $type = ProviderType::byKey('salon')->first();

        return Provider::create([
            'organization_id'  => $org->id,
            'display_name'     => $name,
            'slug'             => Str::slug($name) . '-' . Str::random(6),
            'provider_type_id' => $type?->id,
            'status'           => 'active',
            'active'           => true,
        ]);
    }

    public function test_authorization_and_validation_for_organization_invitations(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Invite Org']);
        $providerA = $this->createProviderForOrg($org, 'Salon A');
        $providerB = $this->createProviderForOrg($org, 'Salon B');
        $locA = Location::factory()->create(['provider_id' => $providerA->id, 'name' => 'Loc A']);
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Loc B']);

        $otherOwner = User::factory()->create();
        $otherOrg = $this->orgService->createForBusinessOwner($otherOwner, ['name' => 'Other Org']);
        $otherProvider = $this->createProviderForOrg($otherOrg, 'Other Salon');

        $member = User::factory()->create();
        $this->orgService->addMember($org, $member, OrganizationMembership::ROLE_MEMBER);

        // Unauthenticated -> 401
        $this->postJson('/api/v1/organization/invitations', [
            'email'             => 'new@example.com',
            'organization_role' => 'org_member',
        ])->assertStatus(401);

        // org_member -> 403
        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'new@example.com',
                'organization_role' => 'org_member',
            ])->assertStatus(403);

        // Invalid organization_role (org_owner) -> 422
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'new@example.com',
                'organization_role' => 'org_owner',
            ])->assertStatus(422);

        // Invalid authority_scope -> 422
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'new@example.com',
                'organization_role' => 'org_member',
                'provider_id'       => $providerA->id,
                'provider_role'     => 'staff',
                'authority_scope'   => 'invalid_scope',
            ])->assertStatus(422);

        // Cross-Organization provider -> 422
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'new@example.com',
                'organization_role' => 'org_member',
                'provider_id'       => $otherProvider->id,
                'provider_role'     => 'staff',
                'authority_scope'   => 'provider_wide',
            ])->assertStatus(422);

        // location_scoped with zero locations -> 422
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'new@example.com',
                'organization_role' => 'org_member',
                'provider_id'       => $providerA->id,
                'provider_role'     => 'staff',
                'authority_scope'   => 'location_scoped',
                'location_ids'      => [],
            ])->assertStatus(422);

        // Cross-Provider location -> 422
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'new@example.com',
                'organization_role' => 'org_member',
                'provider_id'       => $providerA->id,
                'provider_role'     => 'staff',
                'authority_scope'   => 'location_scoped',
                'location_ids'      => [$locA->id, $locB->id],
            ])->assertStatus(422);
    }

    public function test_organization_only_invitation_creates_membership_without_provider_or_staff(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Org Only']);

        $staffCountBefore = Staff::count();
        $puCountBefore = ProviderUser::count();

        $createRes = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'Admin.Invitee@Example.com',
                'organization_role' => 'org_admin',
            ])->assertStatus(201)
            ->assertJsonMissingPath('invitation.token');

        $rawToken = $createRes->json('raw_token');
        $this->assertNotEmpty($rawToken);
        Auth::forgetGuards();

        // Public preview shows org context
        $this->getJson("/api/v1/invitations/{$rawToken}")
            ->assertStatus(200)
            ->assertJsonPath('organization_name', 'Org Only')
            ->assertJsonPath('organization_role', 'org_admin')
            ->assertJsonPath('is_organization_invitation', true);

        // Mismatched email rejected
        $this->postJson("/api/v1/invitations/{$rawToken}/accept", [
            'name'     => 'Wrong Person',
            'email'    => 'wrong@example.com',
            'password' => 'password123',
        ])->assertStatus(422);

        // New user accepts
        $this->postJson("/api/v1/invitations/{$rawToken}/accept", [
            'name'     => 'New Admin',
            'email'    => 'admin.invitee@example.com',
            'password' => 'password123',
        ])->assertStatus(200)
            ->assertJsonPath('membership.role', 'org_admin');

        $newUser = User::where('email', 'admin.invitee@example.com')->firstOrFail();
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $org->id,
            'user_id'         => $newUser->id,
            'role'            => 'org_admin',
            'status'          => 'active',
        ]);
        $this->assertSame($staffCountBefore, Staff::count());
        $this->assertSame($puCountBefore, ProviderUser::count());

        // Accepted token cannot be reused
        $this->getJson("/api/v1/invitations/{$rawToken}")->assertStatus(400);
        $this->postJson("/api/v1/invitations/{$rawToken}/accept", [
            'name'     => 'New Admin',
            'email'    => 'admin.invitee@example.com',
            'password' => 'password123',
        ])->assertStatus(400);
    }

    public function test_organization_invitation_with_provider_wide_and_multi_location_access(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Multi Org']);
        $provider = $this->createProviderForOrg($org, 'Multi Salon');
        $loc1 = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Branch 1']);
        $loc2 = Location::factory()->create(['provider_id' => $provider->id, 'name' => 'Branch 2']);

        $staffCountBefore = Staff::count();

        // 1. Provider-wide invitation
        $wideRes = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'wide@example.com',
                'organization_role' => 'org_member',
                'provider_id'       => $provider->id,
                'provider_role'     => 'manager',
                'authority_scope'   => 'provider_wide',
            ])->assertStatus(201);

        Auth::forgetGuards();
        $this->postJson('/api/v1/invitations/' . $wideRes->json('raw_token') . '/accept', [
            'name'     => 'Wide Manager',
            'email'    => 'wide@example.com',
            'password' => 'password123',
        ])->assertStatus(200);

        $wideUser = User::where('email', 'wide@example.com')->firstOrFail();
        $this->assertDatabaseHas('provider_users', [
            'user_id'         => $wideUser->id,
            'provider_id'     => $provider->id,
            'role'            => 'manager',
            'authority_scope' => 'provider_wide',
        ]);

        // 2. Multi-location invitation
        $locRes = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'multi@example.com',
                'organization_role' => 'org_member',
                'provider_id'       => $provider->id,
                'provider_role'     => 'receptionist',
                'authority_scope'   => 'location_scoped',
                'location_ids'      => [$loc1->id, $loc2->id],
            ])->assertStatus(201);

        Auth::forgetGuards();
        $this->postJson('/api/v1/invitations/' . $locRes->json('raw_token') . '/accept', [
            'name'     => 'Multi Receptionist',
            'email'    => 'multi@example.com',
            'password' => 'password123',
        ])->assertStatus(200);

        $multiUser = User::where('email', 'multi@example.com')->firstOrFail();
        $pu = ProviderUser::where('user_id', $multiUser->id)->where('provider_id', $provider->id)->firstOrFail();
        $this->assertSame('receptionist', $pu->role);
        $this->assertSame('location_scoped', $pu->authority_scope);
        $this->assertSame(2, ProviderUserLocation::where('provider_user_id', $pu->id)->count());

        // No Staff profiles automatically created
        $this->assertSame($staffCountBefore, Staff::count());
    }

    public function test_duplicate_pending_resend_revoke_and_expiry_lifecycle(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Lifecycle Org']);

        $res = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'person@example.com',
                'organization_role' => 'org_member',
            ])->assertStatus(201);

        $invId = $res->json('invitation.id');
        $firstToken = $res->json('raw_token');

        // Duplicate pending invitation -> 422
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'PERSON@example.com',
                'organization_role' => 'org_admin',
            ])->assertStatus(422);

        // Resend rotates token
        $resendRes = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/organization/invitations/{$invId}/resend")
            ->assertStatus(200);
        $secondToken = $resendRes->json('raw_token');
        $this->assertNotSame($firstToken, $secondToken);

        $this->getJson("/api/v1/invitations/{$firstToken}")->assertStatus(404);
        $this->getJson("/api/v1/invitations/{$secondToken}")->assertStatus(200);

        // Revoke soft-cancels
        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/organization/invitations/{$invId}")
            ->assertStatus(200)
            ->assertJsonPath('invitation.status', 'revoked');

        $this->assertDatabaseHas('invitations', ['id' => $invId, 'status' => 'revoked']);
        $this->getJson("/api/v1/invitations/{$secondToken}")->assertStatus(400);
        $this->postJson("/api/v1/invitations/{$secondToken}/accept", [
            'name'     => 'Person',
            'email'    => 'person@example.com',
            'password' => 'password123',
        ])->assertStatus(400);

        // Re-inviting after revoke is allowed; expired token is rejected
        $res2 = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'person@example.com',
                'organization_role' => 'org_member',
            ])->assertStatus(201);

        Invitation::whereKey($res2->json('invitation.id'))->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/invitations/' . $res2->json('raw_token'))->assertStatus(400);
    }

    public function test_authenticated_and_unauthenticated_existing_user_acceptance(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgService->createForBusinessOwner($owner, ['name' => 'Existing User Org']);

        $existing = User::factory()->create([
            'email'    => 'existing@example.com',
            'password' => Hash::make('correct-password'),
        ]);
        $otherUser = User::factory()->create(['email' => 'someone-else@example.com']);

        // Unauthenticated wrong password -> 422
        $inv1 = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'existing@example.com',
                'organization_role' => 'org_admin',
            ])->assertStatus(201);
        $token1 = $inv1->json('raw_token');

        Auth::forgetGuards();
        $this->postJson("/api/v1/invitations/{$token1}/accept", [
            'name'     => $existing->name,
            'email'    => 'existing@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(422);

        // Authenticated mismatched email -> 403
        $this->actingAs($otherUser, 'sanctum')
            ->postJson("/api/v1/invitations/{$token1}/accept", [])
            ->assertStatus(403);

        // Authenticated matching email -> 200 without password
        $this->actingAs($existing, 'sanctum')
            ->postJson("/api/v1/invitations/{$token1}/accept", [])
            ->assertStatus(200)
            ->assertJsonPath('membership.role', 'org_admin');
    }

    public function test_provider_invitation_policy_and_cross_org_isolation(): void
    {
        $ownerA = User::factory()->create();
        $orgA = $this->orgService->createForBusinessOwner($ownerA, ['name' => 'Org A']);
        $providerA = $this->createProviderForOrg($orgA, 'Salon A');
        $staffUser = User::factory()->create(['status' => 'active']);
        $this->orgService->addMember($orgA, $staffUser, OrganizationMembership::ROLE_MEMBER);
        ProviderUser::factory()->create([
            'user_id'     => $staffUser->id,
            'provider_id' => $providerA->id,
            'role'        => 'staff',
        ]);

        $ownerB = User::factory()->create();
        $orgB = $this->orgService->createForBusinessOwner($ownerB, ['name' => 'Org B']);
        $providerB = $this->createProviderForOrg($orgB, 'Salon B');
        $locB = Location::factory()->create(['provider_id' => $providerB->id, 'name' => 'Loc B']);

        // Staff role cannot issue Provider invitations (403)
        $this->actingAs($staffUser, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->withHeader('X-Provider-Id', $providerA->id)
            ->postJson('/api/v1/invitations', [
                'role'  => 'staff',
                'email' => 'x@example.com',
            ])->assertStatus(403);

        // Cross-org invitation management -> 404
        $invB = $this->actingAs($ownerB, 'sanctum')
            ->withHeader('X-Organization-Id', $orgB->id)
            ->postJson('/api/v1/organization/invitations', [
                'email'             => 'b@example.com',
                'organization_role' => 'org_member',
            ])->assertStatus(201);
        $invBId = $invB->json('invitation.id');

        $this->actingAs($ownerA, 'sanctum')
            ->withHeader('X-Organization-Id', $orgA->id)
            ->deleteJson("/api/v1/organization/invitations/{$invBId}")
            ->assertStatus(404);
    }

    public function test_invitations_rls_isolation_under_tybuel_app(): void
    {
        try {
            DB::connection('pgsql_tybuel')->getPdo();
            DB::connection('pgsql_tybuel_admin')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('pgsql_tybuel connection unavailable: ' . $e->getMessage());
        }

        $adminConn = DB::connection('pgsql_tybuel_admin');
        $rlsConn = DB::connection('pgsql_tybuel');
        $adminConn->statement('SET row_security = off');

        $hasOrgCol = !empty($adminConn->select(
            "SELECT 1 FROM information_schema.columns WHERE table_name = 'invitations' AND column_name = 'organization_id'"
        ));
        if (!$hasOrgCol) {
            $this->markTestSkipped('invitations extension migration not applied to live tybuel DB.');
        }

        $typeId = $adminConn->table('provider_types')->value('id');
        if (!$typeId) {
            $this->markTestSkipped('No provider_types available in tybuel database.');
        }

        // Verify runtime role is tybuel_app with NOBYPASSRLS
        $roleInfo = $rlsConn->selectOne(
            "SELECT rolname, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user"
        );
        $this->assertSame('tybuel_app', $roleInfo->rolname);
        $this->assertFalse((bool) $roleInfo->rolsuper);
        $this->assertFalse((bool) $roleInfo->rolbypassrls);

        $orgAId = (string) Str::uuid();
        $orgBId = (string) Str::uuid();
        $provAId = (string) Str::uuid();
        $provBId = (string) Str::uuid();
        $invOrgAId = (string) Str::uuid();
        $invProvAId = (string) Str::uuid();
        $invOrgBId = (string) Str::uuid();
        $invRevokedId = (string) Str::uuid();
        $invExpiredId = (string) Str::uuid();
        $invAcceptedId = (string) Str::uuid();
        $ownerAId = null;
        $ownerBId = null;

        $rawValidToken = Str::random(64);
        $rawRevokedToken = Str::random(64);
        $rawExpiredToken = Str::random(64);
        $rawAcceptedToken = Str::random(64);

        try {
            $ownerAId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Inv Owner A',
                'email'      => 'rls-inv-owner-a-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $ownerBId = $adminConn->table('users')->insertGetId([
                'name'       => 'RLS Inv Owner B',
                'email'      => 'rls-inv-owner-b-' . Str::random(6) . '@example.com',
                'password'   => bcrypt('secret'),
                'status'     => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $adminConn->table('organizations')->insert([
                ['id' => $orgAId, 'name' => 'RLS Inv A', 'slug' => 'rls-inv-a-' . Str::random(5), 'type' => 'business', 'status' => 'active', 'owner_user_id' => $ownerAId, 'created_at' => now(), 'updated_at' => now()],
                ['id' => $orgBId, 'name' => 'RLS Inv B', 'slug' => 'rls-inv-b-' . Str::random(5), 'type' => 'business', 'status' => 'active', 'owner_user_id' => $ownerBId, 'created_at' => now(), 'updated_at' => now()],
            ]);
            $adminConn->table('providers')->insert([
                ['id' => $provAId, 'organization_id' => $orgAId, 'display_name' => 'Prov A', 'slug' => 'rls-prov-a-' . Str::random(5), 'provider_type_id' => $typeId, 'status' => 'active', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
                ['id' => $provBId, 'organization_id' => $orgBId, 'display_name' => 'Prov B', 'slug' => 'rls-prov-b-' . Str::random(5), 'provider_type_id' => $typeId, 'status' => 'active', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ]);
            $adminConn->table('invitations')->insert([
                [
                    'id'                => $invOrgAId,
                    'organization_id'   => $orgAId,
                    'provider_id'       => null,
                    'email'             => 'a@rls.test',
                    'role'              => 'org_member',
                    'organization_role' => 'org_member',
                    'token'             => hash('sha256', $rawValidToken),
                    'status'            => 'pending',
                    'expires_at'        => now()->addDays(7),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],
                [
                    'id'                => $invProvAId,
                    'organization_id'   => null,
                    'provider_id'       => $provAId,
                    'email'             => 'pa@rls.test',
                    'role'              => 'staff',
                    'organization_role' => null,
                    'token'             => hash('sha256', Str::random(64)),
                    'status'            => 'pending',
                    'expires_at'        => now()->addDays(7),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],
                [
                    'id'                => $invOrgBId,
                    'organization_id'   => $orgBId,
                    'provider_id'       => null,
                    'email'             => 'b@rls.test',
                    'role'              => 'org_member',
                    'organization_role' => 'org_member',
                    'token'             => hash('sha256', Str::random(64)),
                    'status'            => 'pending',
                    'expires_at'        => now()->addDays(7),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],
                [
                    'id'                => $invRevokedId,
                    'organization_id'   => $orgAId,
                    'provider_id'       => null,
                    'email'             => 'revoked@rls.test',
                    'role'              => 'org_member',
                    'organization_role' => 'org_member',
                    'token'             => hash('sha256', $rawRevokedToken),
                    'status'            => 'revoked',
                    'expires_at'        => now()->addDays(7),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],
                [
                    'id'                => $invExpiredId,
                    'organization_id'   => $orgAId,
                    'provider_id'       => null,
                    'email'             => 'expired@rls.test',
                    'role'              => 'org_member',
                    'organization_role' => 'org_member',
                    'token'             => hash('sha256', $rawExpiredToken),
                    'status'            => 'pending',
                    'expires_at'        => now()->subDay(),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],
                [
                    'id'                => $invAcceptedId,
                    'organization_id'   => $orgAId,
                    'provider_id'       => null,
                    'email'             => 'accepted@rls.test',
                    'role'              => 'org_member',
                    'organization_role' => 'org_member',
                    'token'             => hash('sha256', $rawAcceptedToken),
                    'status'            => 'accepted',
                    'expires_at'        => now()->addDays(7),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],
            ]);

            $allIds = [$invOrgAId, $invProvAId, $invOrgBId, $invRevokedId, $invExpiredId, $invAcceptedId];

            $previousDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('pgsql_tybuel');
            $rlsConn->beginTransaction();

            try {
                // 1. Without org context: zero rows visible (no broad public SELECT)
                $rlsConn->statement("SELECT set_config('app.current_organization_id', '', true)");
                $this->assertSame(0, Invitation::whereIn('id', $allIds)->count());

                // 2. With Org A context: Org A org-scoped + Provider-scoped visible; Org B invisible
                $rlsConn->statement("SELECT set_config('app.current_organization_id', ?, true)", [$orgAId]);
                $visibleIds = Invitation::whereIn('id', $allIds)->pluck('id')->all();
                $this->assertContains($invOrgAId, $visibleIds);
                $this->assertContains($invProvAId, $visibleIds);
                $this->assertNotContains($invOrgBId, $visibleIds);

                // Token hash is hidden from serialization
                $loadedA = Invitation::findOrFail($invOrgAId);
                $this->assertArrayNotHasKey('token', $loadedA->toArray());

                // 3. Cannot update or revoke Org B's invitation under Org A context
                $affected = Invitation::whereKey($invOrgBId)->update(['status' => 'revoked']);
                $this->assertSame(0, $affected);

                // 4. Cannot insert an invitation for Org B under Org A context (RLS WITH CHECK)
                $insertBlocked = false;
                try {
                    $rlsConn->transaction(function () use ($orgBId) {
                        Invitation::create([
                            'organization_id'   => $orgBId,
                            'email'             => 'spoof@rls.test',
                            'role'              => 'org_member',
                            'organization_role' => 'org_member',
                            'token'             => hash('sha256', Str::random(64)),
                            'status'            => 'pending',
                            'expires_at'        => now()->addDays(7),
                        ]);
                    });
                } catch (\Illuminate\Database\QueryException $e) {
                    $insertBlocked = true;
                }
                $this->assertTrue($insertBlocked, 'RLS WITH CHECK must block cross-org invitation insert under tybuel_app');
            } finally {
                if ($rlsConn->transactionLevel() > 0) {
                    $rlsConn->rollBack();
                }
                DB::setDefaultConnection($previousDefault);
            }

            // 5. Public token lookup & validity checks against tybuel DB
            DB::setDefaultConnection('pgsql_tybuel_admin');
            try {
                $foundValid = Invitation::findByToken($rawValidToken);
                $this->assertNotNull($foundValid);
                $this->assertSame($invOrgAId, $foundValid->id);
                $this->assertTrue($foundValid->isValid());

                $this->assertNull(Invitation::findByToken('non-existent-token'));
                $this->assertFalse(Invitation::findByToken($rawRevokedToken)?->isValid() ?? false);
                $this->assertFalse(Invitation::findByToken($rawExpiredToken)?->isValid() ?? false);
                $this->assertFalse(Invitation::findByToken($rawAcceptedToken)?->isValid() ?? false);
            } finally {
                DB::setDefaultConnection($previousDefault);
            }
        } finally {
            $adminConn->statement('SET row_security = off');
            $adminConn->table('invitations')->whereIn('id', [$invOrgAId, $invProvAId, $invOrgBId, $invRevokedId, $invExpiredId, $invAcceptedId])->delete();
            $adminConn->table('providers')->whereIn('id', [$provAId, $provBId])->delete();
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
