<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SpecialistClaimService;
use App\Services\SpecialistRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Phase 4 — Specialist Global Identity integration.
 *
 * Exercises the end-to-end identity lifecycle through the REAL application
 * services, controllers and routes against the RefreshDatabase test database:
 *
 *   A. New specialist registration (atomic identity + account, uniform
 *      duplicate handling, no silent claiming of an existing profile).
 *   B. Existing-profile claiming (CSPRNG tokens, hash-only storage, binding to
 *      the stored e-mail, single-use/expiring redemption, enumeration safety).
 *   C. Specialist portal security (no arbitrary specialist_id claiming, no
 *      alternative random-password account creation on this endpoint).
 *   D. Authentication + account uniqueness (normalized login, cross-table
 *      collision rejection, all registration paths on the shared mechanism).
 *
 * These tests run against the configured test database (phpunit.xml), not the
 * live application database.
 */
class SpecialistIdentityPhase4Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The functional flows are under test, not the HTTP throttle. Removing
        // it keeps the suite deterministic across repeated runs.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function seedSpecialist(string $email, string $name = 'P4 Seeded'): string
    {
        $id = (string) Str::uuid();

        DB::table('specialists')->insert([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'provider_id' => null,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function issueToken(string $email, string $rawToken, int $ttlMinutes = 30, int $maxAttempts = 5): object
    {
        return DB::selectOne(
            'SELECT * FROM issue_specialist_claim_token(?, ?, ?, ?, ?)',
            [$email, hash('sha256', $rawToken), $ttlMinutes, $maxAttempts, 0]
        );
    }

    private function registerPayload(string $email, array $overrides = []): array
    {
        return array_merge([
            'name' => 'P4 Registrant',
            'email' => $email,
            'password' => 'supersecret1',
            'password_confirmation' => 'supersecret1',
        ], $overrides);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // A. NEW SPECIALIST REGISTRATION
    // ═════════════════════════════════════════════════════════════════════════

    #[Test]
    public function portal_registration_creates_specialist_and_account_atomically(): void
    {
        $response = $this->postJson(
            '/api/v1/specialist-portal/register',
            $this->registerPayload('P4.New.Alpha@Example.COM', ['name' => 'P4 New Alpha'])
        );

        $response->assertStatus(201);

        $specialist = DB::table('specialists')->where('email', 'p4.new.alpha@example.com')->first();
        $this->assertNotNull($specialist, 'Specialist must be created with the normalized e-mail');

        $account = DB::table('specialist_accounts')->where('specialist_id', $specialist->id)->first();
        $this->assertNotNull($account, 'SpecialistAccount must be created atomically');
        $this->assertSame('p4.new.alpha@example.com', $account->email);
        $this->assertNotSame('supersecret1', $account->password, 'password must be hashed in the application layer');
    }

    #[Test]
    public function auth_register_specialist_journey_uses_the_sanctioned_procedure(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'P4 Journey',
            'email' => 'p4.journey@example.com',
            'password' => 'journey1pass',
            'journey' => 'specialist',
        ]);

        $response->assertStatus(201)->assertJsonPath('journey', 'specialist');

        $specialist = DB::table('specialists')->where('email', 'p4.journey@example.com')->first();
        $this->assertNotNull($specialist);
        $this->assertNotNull(
            DB::table('specialist_accounts')->where('specialist_id', $specialist->id)->first()
        );
    }

    #[Test]
    public function duplicate_registration_is_rejected_uniformly_and_creates_no_second_identity(): void
    {
        User::factory()->create(['email' => 'p4.dup@example.com']);

        $response = $this->postJson(
            '/api/v1/specialist-portal/register',
            $this->registerPayload('P4.Dup@example.com')
        );

        $response->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame(0, DB::table('specialists')->where('email', 'p4.dup@example.com')->count());

        // Registering the SAME new specialist twice never yields two identities.
        $this->postJson('/api/v1/specialist-portal/register', $this->registerPayload('p4.dup2@example.com'))
            ->assertStatus(201);
        $this->postJson('/api/v1/specialist-portal/register', $this->registerPayload('p4.dup2@example.com'))
            ->assertStatus(422);

        $this->assertSame(1, DB::table('specialists')->where('email', 'p4.dup2@example.com')->count());
        $this->assertSame(1, DB::table('specialist_accounts')->where('email', 'p4.dup2@example.com')->count());
    }

    #[Test]
    public function an_existing_unclaimed_profile_is_never_silently_claimed_by_registration(): void
    {
        $existingId = $this->seedSpecialist('p4-preexisting@example.com', 'P4 Pre-existing');

        $response = $this->postJson(
            '/api/v1/specialist-portal/register',
            $this->registerPayload('p4-preexisting@example.com')
        );

        $response->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(1, DB::table('specialists')->where('email', 'p4-preexisting@example.com')->count());
        $this->assertSame(
            0,
            DB::table('specialist_accounts')->where('specialist_id', $existingId)->count(),
            'registration must never auto-claim an existing profile'
        );
    }

    // ═════════════════════════════════════════════════════════════════════════
    // B. EXISTING-PROFILE CLAIMING
    // ═════════════════════════════════════════════════════════════════════════

    #[Test]
    public function claim_request_is_enumeration_safe_bound_to_stored_email_and_rate_limited(): void
    {
        $specialistId = $this->seedSpecialist('p4-request@example.com');

        /** @var SpecialistClaimService $service */
        $service = app(SpecialistClaimService::class);

        // Mixed-case request must resolve to the stored (normalized) identity.
        $service->requestClaim('P4-REQUEST@example.com');

        $tokens = DB::table('specialist_claim_tokens')->where('specialist_id', $specialistId)->get();
        $this->assertCount(1, $tokens, 'a token must be issued for the existing unclaimed profile');
        $this->assertSame('p4-request@example.com', $tokens[0]->email, 'token bound to the STORED e-mail');
        $this->assertNull($tokens[0]->consumed_at);
        $this->assertNull($tokens[0]->invalidated_at);
        $this->assertSame(0, (int) $tokens[0]->attempts);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{64}$/',
            $tokens[0]->token_hash,
            'only the SHA-256 digest of the CSPRNG token is ever persisted'
        );
        $this->assertNotSame($tokens[0]->email, $tokens[0]->token_hash);

        // Cooldown: an immediate re-request issues nothing new.
        $service->requestClaim('p4-request@example.com');
        $this->assertSame(1, DB::table('specialist_claim_tokens')->where('specialist_id', $specialistId)->count());

        // Enumeration safety: an unknown address changes nothing and never throws.
        $before = DB::table('specialist_claim_tokens')->count();
        $service->requestClaim('p4-nobody@example.com');
        $this->assertSame($before, DB::table('specialist_claim_tokens')->count());
    }

    #[Test]
    public function claim_redemption_creates_the_account_and_consumes_the_token_once(): void
    {
        $specialistId = $this->seedSpecialist('p4-claim@example.com');
        $raw = bin2hex(random_bytes(32));

        $issued = $this->issueToken('p4-claim@example.com', $raw);
        $this->assertTrue((bool) $issued->o_issued);

        $response = $this->postJson('/api/v1/specialist-portal/claim/verify', [
            'token' => $raw,
            'password' => 'claimpass1',
            'password_confirmation' => 'claimpass1',
        ]);

        $response->assertStatus(201)->assertJsonPath('specialist.id', $specialistId);

        $this->assertNotNull(
            DB::table('specialist_accounts')->where('specialist_id', $specialistId)->first(),
            'account created only on redemption (proof of e-mail possession)'
        );

        $token = DB::table('specialist_claim_tokens')->where('token_hash', hash('sha256', $raw))->first();
        $this->assertNotNull($token->consumed_at, 'token must be consumed');
        $this->assertSame(1, (int) $token->attempts, 'every presentation is counted');

        // Single-use: the same token can never be redeemed again.
        $this->postJson('/api/v1/specialist-portal/claim/verify', [
            'token' => $raw,
            'password' => 'claimpass2',
            'password_confirmation' => 'claimpass2',
        ])->assertStatus(422);
    }

    #[Test]
    public function invalid_expired_and_unknown_claim_tokens_fail_safely(): void
    {
        // Expired token → rejected, no account.
        $expiredId = $this->seedSpecialist('p4-expired@example.com');
        $rawExpired = bin2hex(random_bytes(32));
        $this->issueToken('p4-expired@example.com', $rawExpired, -5);

        $this->postJson('/api/v1/specialist-portal/claim/verify', [
            'token' => $rawExpired,
            'password' => 'claimpass1',
            'password_confirmation' => 'claimpass1',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('specialist_accounts')->where('specialist_id', $expiredId)->count());

        // Completely unknown token → rejected.
        $this->postJson('/api/v1/specialist-portal/claim/verify', [
            'token' => bin2hex(random_bytes(32)),
            'password' => 'claimpass1',
            'password_confirmation' => 'claimpass1',
        ])->assertStatus(422);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // C. SPECIALIST PORTAL SECURITY
    // ═════════════════════════════════════════════════════════════════════════

    #[Test]
    public function portal_registration_cannot_claim_an_arbitrary_specialist_id(): void
    {
        $victimId = $this->seedSpecialist('p4-victim@example.com', 'P4 Victim');

        // Submitting a specialist_id with a NEW e-mail must be ignored entirely:
        // a brand-new identity is created, the referenced profile is untouched.
        $response = $this->postJson(
            '/api/v1/specialist-portal/register',
            $this->registerPayload('p4-attacker@example.com', ['specialist_id' => $victimId])
        );

        $response->assertStatus(201);

        $this->assertSame(
            0,
            DB::table('specialist_accounts')->where('specialist_id', $victimId)->count(),
            'the referenced profile must not be claimed'
        );

        $attacker = DB::table('specialists')->where('email', 'p4-attacker@example.com')->first();
        $this->assertNotNull($attacker);
        $this->assertNotSame($victimId, $attacker->id, 'a distinct new identity is created instead');
    }

    #[Test]
    public function registration_with_an_existing_email_is_rejected_regardless_of_submitted_fields(): void
    {
        $victimId = $this->seedSpecialist('p4-takeover@example.com', 'P4 Takeover');

        // Submitting the victim's e-mail (plus arbitrary id/name/phone) must be
        // rejected; ownership requires the verification-gated claim flow.
        $this->postJson('/api/v1/specialist-portal/register', $this->registerPayload(
            'p4-takeover@example.com',
            ['specialist_id' => $victimId, 'name' => 'Attacker', 'phone' => '+10000000000']
        ))->assertStatus(422);

        $this->assertSame(0, DB::table('specialist_accounts')->where('specialist_id', $victimId)->count());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // D. AUTHENTICATION + ACCOUNT UNIQUENESS
    // ═════════════════════════════════════════════════════════════════════════

    #[Test]
    public function portal_login_is_case_insensitive_over_the_normalized_email(): void
    {
        app(SpecialistRegistrationService::class)->register(
            'P4 Login',
            'P4.Login.Mixed@Example.com',
            'loginpass1'
        );

        $this->postJson('/api/v1/specialist-portal/login', [
            'email' => 'P4.LOGIN.MIXED@example.COM',
            'password' => 'loginpass1',
        ])->assertStatus(200)->assertJsonStructure(['token']);
    }

    #[Test]
    public function cross_table_email_collisions_are_rejected_across_all_identity_tables(): void
    {
        User::factory()->create(['email' => 'p4.cross-users@example.com']);

        $customerId = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $customerId,
            'name' => 'P4 Cross Customer',
            'visits' => 0,
            'is_guest' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('portal_accounts')->insert([
            'id' => (string) Str::uuid(),
            'customer_id' => $customerId,
            'email' => 'p4.cross-portal@example.com',
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/specialist-portal/register', $this->registerPayload('p4.cross-users@example.com'))
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/specialist-portal/register', $this->registerPayload('p4.cross-portal@example.com'))
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, DB::table('specialists')->whereIn('email', [
            'p4.cross-users@example.com', 'p4.cross-portal@example.com',
        ])->count());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // DATABASE LOCKDOWN (guards the stale-test-DB regression)
    // ═════════════════════════════════════════════════════════════════════════

    #[Test]
    public function test_database_carries_the_same_privilege_lockdown_as_production(): void
    {
        $this->assertFalse(
            (bool) DB::selectOne("SELECT has_table_privilege('tybuel_app', 'specialist_accounts', 'INSERT') AS ok")->ok,
            'tybuel_app must not be able to INSERT specialist_accounts'
        );
        $this->assertFalse(
            (bool) DB::selectOne("SELECT has_table_privilege('tybuel_app', 'specialist_claim_tokens', 'SELECT') AS ok")->ok,
            'tybuel_app must not be able to read specialist_claim_tokens'
        );
        $this->assertFalse(
            (bool) DB::selectOne("SELECT has_function_privilege('public', 'register_specialist(text,text,text,text)', 'EXECUTE') AS ok")->ok,
            'PUBLIC must not execute register_specialist'
        );
        $this->assertTrue(
            (bool) DB::selectOne("SELECT has_function_privilege('tybuel_app', 'register_specialist(text,text,text,text)', 'EXECUTE') AS ok")->ok
        );
    }
}
