<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Notification;
use App\Models\User;
use App\Services\MediaAuthorizationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PersonalSettingsTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['pgsql'];

    public function test_receptionist_can_update_personal_workspace_preferences_without_a_provider_scope(): void
    {
        $user = User::factory()->create(['status'=>'active']);
        $response = $this->actingAs($user)->patchJson('/api/v1/me/preferences', [
            'theme_mode'=>'system', 'atmosphere'=>'expressive', 'workspace_material'=>'ocean-silk', 'reduced_motion'=>true,
        ]);

        $response->assertOk()->assertJsonPath('preferences.theme_mode','system')
            ->assertJsonPath('preferences.workspace_material','ocean-silk')
            ->assertJsonPath('preferences.reduced_motion',true);
        $this->assertDatabaseHas('users', ['id'=>$user->id]);
        $this->assertSame('system', $user->fresh()->personal_preferences['theme_mode']);
    }

    public function test_password_change_requires_current_password_and_updates_account(): void
    {
        $user = User::factory()->create(['status'=>'active', 'password'=>'old-password-123']);
        $response = $this->actingAs($user)->postJson('/api/v1/me/password', [
            'current_password'=>'old-password-123',
            'password'=>'new-password-456',
            'password_confirmation'=>'new-password-456',
        ]);

        $response->assertOk();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('new-password-456', $user->fresh()->password));

        $this->postJson('/api/v1/me/password', [
            'current_password'=>'wrong-password',
            'password'=>'another-password-789',
            'password_confirmation'=>'another-password-789',
        ])->assertUnprocessable();
    }

    public function test_general_profile_update_cannot_change_email_without_verification(): void
    {
        $user = User::factory()->create(['status'=>'active']);
        $this->actingAs($user)->patchJson('/api/v1/me', ['email'=>'changed@example.test'])->assertUnprocessable();
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_personal_notification_preferences_filter_supported_in_app_categories(): void
    {
        $user = User::factory()->create(['status'=>'active']);
        Notification::factory()->forUser($user)->create(['category'=>'booking', 'title'=>'Booking alert']);
        Notification::factory()->forUser($user)->create(['category'=>'flow_delay', 'title'=>'Service alert']);

        $this->actingAs($user)->putJson('/api/v1/notification-preferences', [
            'in_app_bookings'=>false,
            'in_app_service_updates'=>true,
        ])->assertOk();

        $response = $this->getJson('/api/v1/notifications')->assertOk();
        $titles = collect($response->json('notifications.data'))->pluck('title')->all();
        $this->assertNotContains('Booking alert', $titles);
        $this->assertContains('Service alert', $titles);
    }

    public function test_personal_media_scope_only_manages_the_authenticated_users_assets(): void
    {
        $first = User::factory()->create(['status'=>'active']);
        $second = User::factory()->create(['status'=>'active']);
        $service = app(MediaAuthorizationService::class);
        $asset = (new Media())->forceFill(['owner_kind'=>'user','owner_user_id'=>$first->id]);

        $this->assertSame(['owner_kind'=>'user','owner_user_id'=>(string)$first->id], $service->personalScope($first));
        $this->assertTrue($service->canManage($asset, $first));
        $this->assertFalse($service->canManage($asset, $second));
    }

    public function test_signed_personal_profile_url_streams_only_the_owned_private_photo(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['status'=>'active']);
        $mediaId = (string) \Illuminate\Support\Str::uuid();
        $path = 'media/'.$mediaId.'.jpg';
        Storage::disk('local')->put($path, 'profile-image');

        (new Media())->forceFill([
            'id'=>$mediaId, 'owner_kind'=>'user', 'owner_user_id'=>$user->id,
            'purpose'=>'profile', 'disk'=>'local', 'path'=>$path, 'filename'=>$mediaId.'.jpg',
            'mime_type'=>'image/jpeg', 'size'=>13, 'visibility'=>Media::VISIBILITY_PRIVATE,
            'published_at'=>null, 'uploaded_by'=>$user->id,
        ])->saveOrFail();
        $user->forceFill(['profile_media_id'=>$mediaId])->saveOrFail();

        $profileUrl = Media::personalProfileUrl($user->id, $mediaId);
        $parts = parse_url($profileUrl);
        $this->assertIsArray($parts);
        $this->get(substr($parts['path'], strlen('/backend')).'?'.$parts['query'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_profile_photo_upload_creates_personally_owned_media_without_provider_selection(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD is required by the existing image validation pipeline.');
        }
        Storage::fake('local');
        $user = User::factory()->create(['status'=>'active']);

        $response = $this->actingAs($user)->post('/api/v1/me/profile-photo', [
            'file'=>UploadedFile::fake()->image('profile.jpg', 32, 32),
        ]);

        $response->assertOk();
        $mediaId = $user->fresh()->profile_media_id;
        $this->assertNotNull($mediaId);
        $this->assertDatabaseHas('media', [
            'id'=>$mediaId, 'owner_kind'=>'user', 'owner_user_id'=>$user->id,
            'purpose'=>'profile', 'uploaded_by'=>$user->id, 'visibility'=>'private', 'published_at'=>null,
        ]);
        $profileUrl = $response->json('profile_photo.url');
        $this->assertStringContainsString('/backend/api/v1/personal-profile/'.$user->id.'/'.$mediaId.'?', $profileUrl);

        // The frontend proxy removes /backend before forwarding to Laravel.
        // Exercise the signed relative route exactly as the backend receives it.
        $parts = parse_url($profileUrl);
        $this->assertIsArray($parts);
        $backendPath = substr($parts['path'], strlen('/backend'));
        $this->get($backendPath.'?'.$parts['query'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $replacement = $this->actingAs($user)->post('/api/v1/me/profile-photo', [
            'file'=>UploadedFile::fake()->image('replacement.jpg', 32, 32),
        ])->assertOk();
        $this->assertNotSame($mediaId, $user->fresh()->profile_media_id);
        $this->assertNotNull($replacement->json('profile_photo.url'));
    }
}
