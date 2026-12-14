<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformRole;
use App\Models\PlatformAdminAssignment;
use App\Models\PlatformAdminAuditLog;
use App\Models\PlatformSetting;
use App\Models\PlatformSystemOperationRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PO-4 — Administrative Delegation & Governance tests.
 *
 * Covers, with isolated test identities only:
 *  1. Protected Platform Owner authority (never delegable, never manageable).
 *  2. Administrator appointment (invite → accept → active) with a verified
 *     identity requirement and no generated password.
 *  3. Role assignment and permission grant/revocation.
 *  4. Immediate enforcement of revoked / suspended access, including the
 *     guarantee that a legacy environment allowlist cannot restore it.
 *  5. Denied privilege escalation (self-management, owner role, non-delegable
 *     capabilities, mass assignment).
 *  6. Registered system operations: unregistered rejected, environment
 *     restricted, confirmation required, duplicate execution blocked.
 *  7. Administrative audit records.
 *  8. Platform settings authorisation and allowlisting.
 *  9. Preserved financial permissions and ordinary business access.
 *
 * The real Platform Owner account is never read, written or asserted on.
 */
class PlatformAdministrationDelegationTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_EMAIL = 'po4.owner@tybuel.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.roles.platform_owner' => [self::OWNER_EMAIL]]);
        config(['platform.roles.' . PlatformRole::PLATFORM_SUPER_ADMIN => []]);
        config(['platform.roles.' . PlatformRole::DEVELOPER => []]);
        config(['platform.roles.' . PlatformRole::SUPPORT => []]);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private ?User $owner = null;

    private function makeOwner(): User
    {
        if ($this->owner === null) {
            $this->owner = User::factory()->create([
                'email'            => self::OWNER_EMAIL,
                'email_verified_at'=> now(),
                'status'           => 'active',
            ]);
        }

        Sanctum::actingAs($this->owner, ['*']);

        return $this->owner;
    }

    private function makeVerifiedUser(): User
    {
        return User::factory()->create([
            'email'             => 'po4-' . Str::lower(Str::random(8)) . '@tybuel.test',
            'email_verified_at' => now(),
            'status'            => 'active',
        ]);
    }

    private function makeDelegatedAdmin(string $role, array $overrides = []): User
    {
        $user = $this->makeVerifiedUser();

        PlatformAdminAssignment::create(array_merge([
            'user_id'     => $user->id,
            'role'        => $role,
            'status'      => PlatformAdminAssignment::STATUS_ACTIVE,
            'activated_at'=> now(),
            'last_reason' => 'Fixture appointment.',
        ], $overrides));

        return $user;
    }

    // -------------------------------------------------------------------------
    // 1. Protected Platform Owner
    // -------------------------------------------------------------------------

    public function test_founding_owner_is_protected_and_cannot_be_managed(): void
    {
        $owner = $this->makeOwner();

        // The Owner appears in the directory as a protected bootstrap identity.
        $list = $this->getJson('/api/v1/admin/platform-administrators')->assertOk();
        $ownerRow = collect($list->json('items'))->firstWhere('email', self::OWNER_EMAIL);

        $this->assertNotNull($ownerRow, 'The bootstrap Owner must be listed.');
        $this->assertTrue($ownerRow['is_protected_owner']);
        $this->assertSame(PlatformRole::PLATFORM_OWNER, $ownerRow['role']);
        $this->assertSame('protected', $ownerRow['access_status']);
        $this->assertNull($ownerRow['assignment_id']);

        // No workspace operation can appoint the Owner to a delegated role.
        $target = $this->makeVerifiedUser();
        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => self::OWNER_EMAIL,
            'role'   => PlatformRole::DEVELOPER,
            'reason' => 'attempted owner demotion',
        ])->assertStatus(403);

        // Nor can any delegated subject be pointed at the Owner's identity.
        $delegate = $this->makeDelegatedAdmin(PlatformRole::PLATFORM_SUPER_ADMIN);
        Sanctum::actingAs($delegate, ['*']);
        $this->patchJson("/api/v1/admin/platform-administrators/{$owner->id}/role", [
            'role'   => PlatformRole::SUPPORT,
            'reason' => 'attempted owner demotion',
        ])->assertStatus(403);

        // The Owner's own resolution is untouched.
        Sanctum::actingAs($owner, ['*']);
        $this->getJson('/api/v1/admin/seeders')->assertOk();
    }

    public function test_platform_owner_role_cannot_be_created_through_the_workspace(): void
    {
        $this->makeOwner();

        $target = $this->makeVerifiedUser();

        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $target->email,
            'role'   => PlatformRole::PLATFORM_OWNER,
            'reason' => 'escalation attempt',
        ])->assertStatus(422);

        $this->assertSame(0, PlatformAdminAssignment::where('user_id', $target->id)->count());
    }

    public function test_only_the_owner_holds_administrator_management_authority(): void
    {
        $this->makeOwner();

        $superAdmin = User::factory()->create([
            'email'             => 'po4.super@tybuel.test',
            'email_verified_at' => now(),
            'status'            => 'active',
        ]);
        config(['platform.roles.' . PlatformRole::PLATFORM_SUPER_ADMIN => ['po4.super@tybuel.test']]);

        Sanctum::actingAs($superAdmin, ['*']);

        // Super Admin may read the directory but never manage it.
        $this->getJson('/api/v1/admin/platform-administrators')->assertOk();

        $target = $this->makeVerifiedUser();
        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $target->email,
            'role'   => PlatformRole::SUPPORT,
            'reason' => 'super admin delegation attempt',
        ])->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // 2. Appointment
    // -------------------------------------------------------------------------

    public function test_appointment_invite_and_accept_activates_delegated_access(): void
    {
        $this->makeOwner();

        $invitee = $this->makeVerifiedUser();

        $created = $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $invitee->email,
            'role'   => PlatformRole::DEVELOPER,
            'reason' => 'Engineering coverage',
        ])->assertStatus(201);

        $token = $created->json('invitation_token');
        $this->assertNotEmpty($token, 'A single-use invitation token must be returned once.');
        $this->assertDatabaseHas('platform_admin_assignments', [
            'user_id' => $invitee->id,
            'status'  => PlatformAdminAssignment::STATUS_INVITED,
        ]);
        // Only a hash is persisted — never a password, never the plain token.
        $stored = PlatformAdminAssignment::where('user_id', $invitee->id)->first();
        $this->assertSame(hash('sha256', $token), $stored->invite_token_hash);

        // An invited identity holds no platform authority yet.
        Sanctum::actingAs($invitee, ['*']);
        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertStatus(403);

        $this->getJson('/api/v1/platform-administrators/invitation')->assertOk()
            ->assertJsonPath('data.role', PlatformRole::DEVELOPER);

        // Acceptance activates it.
        $this->postJson('/api/v1/platform-administrators/accept', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('data.access_status', PlatformAdminAssignment::STATUS_ACTIVE);

        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertOk();

        // The token is single use.
        $this->postJson('/api/v1/platform-administrators/accept', ['token' => $token])->assertStatus(409);

        // And an unrelated identity cannot use it.
        $other = $this->makeVerifiedUser();
        Sanctum::actingAs($other, ['*']);
        $this->postJson('/api/v1/platform-administrators/accept', ['token' => $token])->assertStatus(404);

        // Audit trail exists for both the invitation and the acceptance.
        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_ADMIN_INVITED)
                ->where('subject_id', (string) $invitee->id)->count()
        );
        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_ADMIN_ACCEPTED)
                ->where('subject_id', (string) $invitee->id)->count()
        );
    }

    public function test_activation_requires_a_verified_identity(): void
    {
        $this->makeOwner();

        $invitee = User::factory()->unverified()->create([
            'email'  => 'po4.unverified@tybuel.test',
            'status' => 'registered',
        ]);

        $created = $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $invitee->email,
            'role'   => PlatformRole::SUPPORT,
            'reason' => 'Support coverage',
        ])->assertStatus(201);

        $this->assertTrue($created->json('data.activates_on_verification'));

        Sanctum::actingAs($invitee, ['*']);

        $this->postJson('/api/v1/platform-administrators/accept', [
            'token' => $created->json('invitation_token'),
        ])->assertStatus(422);

        $this->assertSame(
            PlatformAdminAssignment::STATUS_INVITED,
            PlatformAdminAssignment::where('user_id', $invitee->id)->first()->status
        );
    }

    public function test_invitation_rejects_unknown_non_registered_and_duplicate_targets(): void
    {
        $this->makeOwner();

        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => 'nobody@tybuel.test',
            'role'   => PlatformRole::SUPPORT,
            'reason' => 'no such account',
        ])->assertStatus(422);

        $existing = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);

        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $existing->email,
            'role'   => PlatformRole::DEVELOPER,
            'reason' => 'duplicate appointment',
        ])->assertStatus(409);

        $target = $this->makeVerifiedUser();
        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $target->email,
            'role'   => PlatformRole::SUPPORT,
        ])->assertStatus(422);
    }

    // -------------------------------------------------------------------------
    // 3. Role & permission management
    // -------------------------------------------------------------------------

    public function test_role_assignment_is_audited_and_bounds_grants(): void
    {
        $this->makeOwner();

        $delegate = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);

        $this->patchJson("/api/v1/admin/platform-administrators/{$delegate->id}/role", [
            'role'   => PlatformRole::DEVELOPER,
            'reason' => 'Promote to engineering duties',
        ])->assertOk()
            ->assertJsonPath('data.role', PlatformRole::DEVELOPER);

        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_ADMIN_ROLE_CHANGED)
                ->where('subject_id', (string) $delegate->id)->count()
        );

        // Grants outside the approved boundary for the role are rejected.
        $this->patchJson("/api/v1/admin/platform-administrators/{$delegate->id}/permissions", [
            'granted_permissions' => ['administrators_manage'],
            'reason'              => 'escalation attempt',
        ])->assertStatus(422);

        // Unknown permissions are rejected outright.
        $this->patchJson("/api/v1/admin/platform-administrators/{$delegate->id}/permissions", [
            'granted_permissions' => ['not_a_real_permission'],
            'reason'              => 'typo',
        ])->assertStatus(422);
    }

    public function test_permission_grant_and_revocation_are_enforced_on_the_next_request(): void
    {
        $this->makeOwner();

        $delegate = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);

        Sanctum::actingAs($delegate, ['*']);

        // Baseline: support has financial visibility but not settings visibility.
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertOk();
        $this->getJson('/api/v1/admin/platform-settings')->assertStatus(403);

        Sanctum::actingAs($this->makeOwner(), ['*']);
        $this->patchJson("/api/v1/admin/platform-administrators/{$delegate->id}/permissions", [
            'granted_permissions' => ['platform_settings_view'],
            'revoked_permissions' => ['invoices_view'],
            'reason'              => 'Scoped support duties',
        ])->assertOk();

        Sanctum::actingAs($delegate, ['*']);

        // Grant and revocation both take effect immediately — no re-login.
        $this->getJson('/api/v1/admin/platform-settings')->assertOk();
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertStatus(403);
        // Untouched capability still works.
        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertOk();

        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_ADMIN_PERMISSIONS_CHANGED)
                ->where('subject_id', (string) $delegate->id)->count()
        );
    }

    public function test_revoked_authority_cannot_be_restored_by_a_legacy_environment_allowlist(): void
    {
        $this->makeOwner();

        // The delegate is ALSO present in a legacy environment allowlist.
        $delegate = $this->makeVerifiedUser();
        config(['platform.roles.' . PlatformRole::SUPPORT => [$delegate->email]]);

        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertOk();

        // Owner appoints (database becomes authoritative)…
        Sanctum::actingAs($this->makeOwner(), ['*']);
        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => $delegate->email,
            'role'   => PlatformRole::SUPPORT,
            'reason' => 'Formalise appointment',
        ])->assertStatus(201);

        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertOk();

        // …then revokes. The environment allowlist must not restore it.
        Sanctum::actingAs($this->makeOwner(), ['*']);
        $this->postJson("/api/v1/admin/platform-administrators/{$delegate->id}/revoke", [
            'reason' => 'Access no longer required',
        ])->assertOk();

        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertStatus(403);
        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // 4. Suspension / reinstatement
    // -------------------------------------------------------------------------

    public function test_delegated_access_suspension_and_reinstatement(): void
    {
        $this->makeOwner();

        $delegate = $this->makeDelegatedAdmin(PlatformRole::DEVELOPER);

        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertOk();

        Sanctum::actingAs($this->makeOwner(), ['*']);
        $this->postJson("/api/v1/admin/platform-administrators/{$delegate->id}/suspend", [
            'reason' => 'Under review',
        ])->assertOk();

        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertStatus(403);

        // Administrative suspension never touches the underlying user account.
        $this->assertSame('active', $delegate->fresh()->status);

        Sanctum::actingAs($this->makeOwner(), ['*']);
        $this->postJson("/api/v1/admin/platform-administrators/{$delegate->id}/reinstate", [
            'reason' => 'Review complete',
        ])->assertOk();

        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-ecosystem/organizations')->assertOk();
    }

    // -------------------------------------------------------------------------
    // 5. Escalation / spoofing / mass assignment
    // -------------------------------------------------------------------------

    public function test_unauthorised_privilege_escalation_is_denied(): void
    {
        $this->makeOwner();

        $delegate = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);

        // A delegated administrator cannot reach the management surface at all.
        Sanctum::actingAs($delegate, ['*']);
        $this->getJson('/api/v1/admin/platform-administrators')->assertStatus(403);
        $this->postJson('/api/v1/admin/platform-administrators', [
            'email'  => 'x@tybuel.test',
            'role'   => PlatformRole::SUPPORT,
            'reason' => 'self escalation',
        ])->assertStatus(403);

        // Nor can it manage itself.
        $this->postJson("/api/v1/admin/platform-administrators/{$delegate->id}/suspend", [
            'reason' => 'self suspension',
        ])->assertStatus(403);

        // Mass assignment of privileged fields is ignored: the create endpoint
        // only reads email / role / reason / permission lists.
        Sanctum::actingAs($this->makeOwner(), ['*']);
        $target = $this->makeVerifiedUser();
        $created = $this->postJson('/api/v1/admin/platform-administrators', [
            'email'                => $target->email,
            'role'                 => PlatformRole::SUPPORT,
            'reason'               => 'mass assignment probe',
            'status'               => PlatformAdminAssignment::STATUS_ACTIVE,
            'id'                   => 'not-a-uuid',
            'granted_permissions'  => ['administrators_manage'],
        ])->assertStatus(422);

        $this->assertArrayHasKey('granted_permissions', $created->json('errors'));
        $this->assertSame(0, PlatformAdminAssignment::where('user_id', $target->id)->count());
    }

    public function test_role_spoofing_via_platform_role_property_is_still_validated(): void
    {
        $this->makeOwner();

        $user = $this->makeVerifiedUser();

        // An in-memory property on a User model is honoured only when it is an
        // approved role; a fabricated value resolves to nothing.
        $user->platform_role = 'root';
        Sanctum::actingAs($user, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // 6. Registered system operations
    // -------------------------------------------------------------------------

    public function test_unregistered_operations_and_missing_confirmation_are_rejected(): void
    {
        $this->makeOwner();

        $this->getJson('/api/v1/admin/platform-system')->assertOk()
            ->assertJsonPath('meta.environment', 'testing');

        // Unregistered key: no arbitrary seeder, artisan or SQL execution path.
        $this->postJson('/api/v1/admin/platform-system/Database%5CSeeders%5CUserSeeder/execute', [
            'confirmation' => 'Database\\Seeders\\UserSeeder',
            'reason'       => 'probe',
        ])->assertStatus(404);

        // Registered key without exact confirmation.
        $this->postJson('/api/v1/admin/platform-system/application_status/execute', [
            'confirmation' => 'application-status',
            'reason'       => 'probe',
        ])->assertStatus(422);

        // Registered key without a reason.
        $this->postJson('/api/v1/admin/platform-system/application_status/execute', [
            'confirmation' => 'application_status',
            'reason'       => '',
        ])->assertStatus(422);

        $this->assertSame(0, PlatformSystemOperationRun::count());
    }

    public function test_system_operations_are_denied_without_the_required_permission(): void
    {
        $this->makeOwner();

        $support = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);
        Sanctum::actingAs($support, ['*']);

        $this->getJson('/api/v1/admin/platform-system')->assertStatus(403);

        $this->postJson('/api/v1/admin/platform-system/application_status/execute', [
            'confirmation' => 'application_status',
            'reason'       => 'probe',
        ])->assertStatus(403);
    }

    public function test_duplicate_concurrent_execution_is_blocked(): void
    {
        $this->makeOwner();

        PlatformSystemOperationRun::create([
            'operation_key'  => 'application_status',
            'operation_name' => 'Application status report',
            'risk'           => 'low',
            'environment'    => 'testing',
            'status'         => PlatformSystemOperationRun::STATUS_RUNNING,
            'started_at'     => now(),
        ]);

        $this->postJson('/api/v1/admin/platform-system/application_status/execute', [
            'confirmation' => 'application_status',
            'reason'       => 'second run',
        ])->assertStatus(409);

        $this->assertSame(1, PlatformSystemOperationRun::count());
    }

    public function test_registered_operation_executes_and_is_recorded(): void
    {
        $this->makeOwner();

        $response = $this->postJson('/api/v1/admin/platform-system/application_status/execute', [
            'confirmation' => 'application_status',
            'reason'       => 'Health check',
        ])->assertOk();

        $run = PlatformSystemOperationRun::where('operation_key', 'application_status')->first();

        $this->assertNotNull($run);
        $this->assertSame(PlatformSystemOperationRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame('testing', $run->environment);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->completed_at);
        $this->assertSame(self::OWNER_EMAIL, $run->actor_email);
        $this->assertSame(0, $run->exit_code);
        $this->assertNotEmpty($run->output);

        // Output is sanitised: no terminal escapes, no absolute app path.
        $this->assertDoesNotMatchRegularExpression('/\x1B\[/', $run->output);
        $this->assertStringNotContainsString(base_path(), $run->output);

        // Authorisation and completion are both audited.
        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_SYSTEM_OP_AUTHORIZED)
                ->where('subject_label', 'application_status')->count()
        );
        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_SYSTEM_OP_COMPLETED)
                ->where('subject_label', 'application_status')->count()
        );

        // Execution history is exposed read-only.
        $this->getJson('/api/v1/admin/platform-system/history')->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_production_environment_blocks_every_registered_operation(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->makeOwner();

        $this->postJson('/api/v1/admin/platform-system/application_status/execute', [
            'confirmation' => 'application_status',
            'reason'       => 'production probe',
        ])->assertStatus(403);

        $this->assertSame(0, PlatformSystemOperationRun::count());
    }

    // -------------------------------------------------------------------------
    // 7. Centralised audit visibility
    // -------------------------------------------------------------------------

    public function test_audit_logs_are_readable_but_never_mutable(): void
    {
        $this->makeOwner();

        $delegate = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);
        Sanctum::actingAs($this->makeOwner(), ['*']);
        $this->patchJson("/api/v1/admin/platform-administrators/{$delegate->id}/permissions", [
            'revoked_permissions' => ['plans_view'],
            'reason'              => 'Scope reduction',
        ])->assertOk();

        $list = $this->getJson('/api/v1/admin/platform-audit?domain=administrator&per_page=50')->assertOk();
        $this->assertNotEmpty($list->json('items'));

        $first = $list->json('items.0');
        $this->assertArrayHasKey('previous_values', $first);
        $this->assertArrayHasKey('new_values', $first);
        $this->assertArrayHasKey('actor_email', $first);
        $this->assertArrayHasKey('occurred_at', $first);

        $this->getJson('/api/v1/admin/platform-audit?domain=bogus')->assertStatus(422);

        $this->getJson("/api/v1/admin/platform-audit/administrator/{$first['id']}")->assertOk();

        // No mutation surface exists for audit records.
        $this->deleteJson("/api/v1/admin/platform-audit/administrator/{$first['id']}")->assertStatus(405);
        $this->postJson('/api/v1/admin/platform-audit', [])->assertStatus(405);

        // Financial audit records remain reachable through the same surface.
        $this->getJson('/api/v1/admin/platform-audit?domain=financial')->assertOk();
    }

    public function test_support_cannot_view_administrative_audit_logs(): void
    {
        $this->makeOwner();

        $support = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);
        config(['platform.capabilities.audit_logs_view' => [PlatformRole::PLATFORM_OWNER, PlatformRole::PLATFORM_SUPER_ADMIN]]);

        Sanctum::actingAs($support, ['*']);
        $this->getJson('/api/v1/admin/platform-audit')->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // 8. Platform settings
    // -------------------------------------------------------------------------

    public function test_platform_settings_are_authorised_read_separated_and_allowlisted(): void
    {
        $this->makeOwner();

        $support = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);
        Sanctum::actingAs($support, ['*']);
        $this->getJson('/api/v1/admin/platform-settings')->assertStatus(403);
        $this->patchJson('/api/v1/admin/platform-settings/workspace_notice', [
            'value'  => 'nope',
            'reason' => 'unauthorised',
        ])->assertStatus(403);

        Sanctum::actingAs($this->makeOwner(), ['*']);
        $view = $this->getJson('/api/v1/admin/platform-settings')->assertOk();

        $editableKeys = array_column($view->json('data.editable'), 'key');
        $this->assertContains('workspace_notice', $editableKeys);
        $this->assertContains('support_contact_email', $editableKeys);
        $this->assertNotEmpty($view->json('data.environment'));
        $this->assertNotEmpty($view->json('data.operational'));
        $this->assertNotEmpty($view->json('data.server_access.keys'));

        // No secret value is ever returned.
        $raw = $view->getContent();
        $this->assertStringNotContainsString('base64:', $raw);
        $this->assertStringNotContainsString('APP_KEY=', $raw);
        $this->assertStringNotContainsString(config('database.connections.pgsql.password', '___never___'), $raw);

        // Non-allowlisted keys are refused even for the Owner.
        $this->patchJson('/api/v1/admin/platform-settings/app_key', [
            'value'  => 'x',
            'reason' => 'probe',
        ])->assertStatus(422);

        // Type validation and required reason.
        $this->patchJson('/api/v1/admin/platform-settings/support_contact_email', [
            'value'  => 'not-an-email',
            'reason' => 'invalid',
        ])->assertStatus(422);

        $this->patchJson('/api/v1/admin/platform-settings/workspace_notice', [
            'value' => 'Hello',
        ])->assertStatus(422);

        $this->patchJson('/api/v1/admin/platform-settings/workspace_notice', [
            'value'  => 'PO-4 governance notice',
            'reason' => 'Surface the governance rollout',
        ])->assertOk();

        $this->assertSame('PO-4 governance notice', PlatformSetting::where('key', 'workspace_notice')->first()->scalarValue());

        $this->assertSame(
            1,
            PlatformAdminAuditLog::where('action', PlatformAdminAuditLog::ACTION_SETTINGS_UPDATED)
                ->where('subject_label', 'workspace_notice')->count()
        );
    }

    // -------------------------------------------------------------------------
    // 9. Preserved behaviour
    // -------------------------------------------------------------------------

    public function test_existing_financial_permissions_are_preserved(): void
    {
        $this->makeOwner();

        $support = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);

        Sanctum::actingAs($support, ['*']);
        $this->getJson('/api/v1/admin/platform-payments/invoices')->assertOk();
        $this->getJson('/api/v1/admin/platform-payments/pending-invoices')->assertOk();
        $this->postJson('/api/v1/admin/platform-payments/invoices/anything/verify', [])->assertStatus(403);

        $owner = $this->makeOwner();
        $this->assertTrue(
            app(\App\Services\PlatformAuthorizationService::class)->canVerifyOrRejectInvoices($owner)
        );
    }

    public function test_ordinary_business_access_is_unchanged(): void
    {
        $this->makeOwner();

        $business = User::factory()->create([
            'email'             => 'po4.business@tybuel.test',
            'email_verified_at' => now(),
            'status'            => 'active',
        ]);

        Sanctum::actingAs($business, ['*']);

        $me = $this->getJson('/api/v1/me')->assertOk();
        $this->assertNull($me->json('platform_capabilities'));

        $this->getJson('/api/v1/admin/platform-administrators')->assertStatus(403);
        $this->getJson('/api/v1/admin/platform-settings')->assertStatus(403);
        $this->getJson('/api/v1/admin/platform-system')->assertStatus(403);
        $this->getJson('/api/v1/admin/platform-audit')->assertStatus(403);
        $this->getJson('/api/v1/admin/seeders')->assertStatus(403);
    }

    public function test_permission_catalogue_exposes_the_approved_groups_and_boundaries(): void
    {
        $this->makeOwner();

        $catalogue = $this->getJson('/api/v1/admin/platform-administrators/catalogue')->assertOk();
        $groups = array_column($catalogue->json('data.groups'), 'key');

        foreach ([
            'platform_overview', 'ecosystem_management', 'plans_packages',
            'subscription_visibility', 'financial_visibility', 'payment_verification',
            'collection_accounts', 'reconciliation', 'system_operations',
            'audit_visibility',
        ] as $expected) {
            $this->assertContains($expected, $groups, "Missing permission group: {$expected}");
        }

        $flat = collect($catalogue->json('data.groups'))->flatMap->capabilities->keyBy('key');

        // `administrators_manage` is never delegable.
        $this->assertNotContains(
            PlatformRole::PLATFORM_SUPER_ADMIN,
            $flat['administrators_manage']['grantable_roles']
        );
        $this->assertNotContains(
            PlatformRole::DEVELOPER,
            $flat['administrators_manage']['grantable_roles']
        );
        $this->assertNotContains(
            PlatformRole::SUPPORT,
            $flat['administrators_manage']['grantable_roles']
        );

        $this->assertContains(
            PlatformRole::PLATFORM_OWNER,
            $flat['administrators_manage']['baseline_roles']
        );
    }

    public function test_governance_overview_reports_protected_owner_and_assignments(): void
    {
        $this->makeOwner();
        $this->makeDelegatedAdmin(PlatformRole::DEVELOPER);
        $this->makeDelegatedAdmin(PlatformRole::SUPPORT, [
            'status' => PlatformAdminAssignment::STATUS_SUSPENDED,
            'suspended_at' => now(),
        ]);

        $this->getJson('/api/v1/admin/platform-administrators/overview')->assertOk()
            ->assertJsonPath('data.protected_owners', 1)
            ->assertJsonPath('data.assignments.active', 1)
            ->assertJsonPath('data.assignments.suspended', 1);

        // Only executive identities can read the governance overview.
        $support = $this->makeDelegatedAdmin(PlatformRole::SUPPORT);
        Sanctum::actingAs($support, ['*']);
        $this->getJson('/api/v1/admin/platform-administrators/overview')->assertStatus(403);
    }

    public function test_administrator_detail_exposes_effective_permissions_and_history(): void
    {
        $this->makeOwner();

        $delegate = $this->makeDelegatedAdmin(PlatformRole::SUPPORT, [
            'revoked_permissions' => ['invoices_view'],
        ]);

        $detail = $this->getJson("/api/v1/admin/platform-administrators/{$delegate->id}")->assertOk();

        $this->assertSame(PlatformRole::SUPPORT, $detail->json('data.role'));
        $this->assertSame(['invoices_view'], $detail->json('data.revoked_permissions'));
        $this->assertNotContains('invoices_view', $detail->json('data.effective_permissions'));
        $this->assertContains('ecosystem_view', $detail->json('data.effective_permissions'));
        $this->assertIsArray($detail->json('data.history'));

        // The invitation token hash is never serialised.
        $this->assertArrayNotHasKey('invite_token_hash', $detail->json('data'));

        // The invitation token hash is never serialised.
        $this->assertArrayNotHasKey('invite_token_hash', $detail->json('data'));
    }
}
