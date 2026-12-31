<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Models\User;
use App\Services\MediaAuthorizationService;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    protected MediaService $mediaService;
    protected MediaAuthorizationService $mediaAuthorization;

    public function __construct(MediaService $mediaService, MediaAuthorizationService $mediaAuthorization)
    {
        $this->mediaService = $mediaService;
        $this->mediaAuthorization = $mediaAuthorization;
    }

    private function savePersonalUser(User $user, array $attributes): void
    {
        $this->mediaAuthorization->within($this->mediaAuthorization->personalScope($user), function () use ($user, $attributes): void {
            $user->setConnection(\Illuminate\Support\Facades\DB::getDefaultConnection())
                ->forceFill($attributes)->saveOrFail();
        });
    }

    /**
     * Get the current authenticated user's profile
     */
    public function me(Request $request): JsonResponse
    {
        \Log::info('UserController::me called');
        
        $user = $request->user();
        // Load providers relationship with logo media, cover image media, and business category
        $user->load(['providers.logoMedia', 'providers.coverImageMedia', 'providers.businessCategory']);
        $user->loadProfilePhoto();
        
        // Debug logging
        \Log::info('UserController::me response', [
            'user_id' => $user->id,
            'providers_count' => $user->providers->count(),
            'first_provider' => $user->providers->first() ? [
                'id' => $user->providers->first()->id,
                'provider_id' => $user->providers->first()->provider_id,
                'provider' => $user->providers->first()->provider,
                'logo_url' => $user->providers->first()->logo_url,
            ] : null,
            'profile_photo' => $user->profile_photo ? [
                'id' => $user->profile_photo->id,
                'url' => $user->profile_photo->url,
            ] : null,
        ]);
        
        return response()->json($user);
    }

    public function personalPreferences(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'preferences' => $user->personal_preferences ?? [
                'theme_mode' => 'system', 'atmosphere' => 'expressive', 'workspace_material' => 'adaptive', 'reduced_motion' => false,
            ],
            'notification_preferences' => array_merge(
                ['in_app_bookings' => true, 'in_app_service_updates' => true],
                $user->notification_preferences ?? [],
            ),
        ]);
    }

    public function updatePersonalPreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'theme_mode' => 'sometimes|in:system,light,dark',
            'atmosphere' => 'sometimes|in:expressive,quiet',
            'workspace_material' => 'sometimes|in:adaptive,quiet,soft-atmosphere,luminous-iris,ocean-silk,frosted-light,titanium,satin-bloom,solid-indigo,solid-teal',
            'reduced_motion' => 'sometimes|boolean',
        ]);
        $user = $request->user();
        $preferences = array_merge(
            $user->personal_preferences ?? ['theme_mode'=>'system','atmosphere'=>'expressive','workspace_material'=>'adaptive','reduced_motion'=>false],
            $validated,
        );
        $this->savePersonalUser($user, ['personal_preferences'=>$preferences]);
        return response()->json(['preferences'=>$preferences]);
    }

    /**
     * Update the current authenticated user's profile
     */
    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            // Email changes require the signed verification flow; this general
            // profile endpoint must never move a verified identity directly.
            'email' => 'prohibited',
            'photo_url' => 'sometimes|nullable|string',
            'phone' => 'sometimes|nullable|string|max:40',
        ]);

        $this->savePersonalUser($user, $validated);

        // Load providers relationship with logo media, cover image media, and business category
        $user->load(['providers.logoMedia', 'providers.coverImageMedia', 'providers.businessCategory']);
        $user->loadProfilePhoto();
        
        return response()->json($user);
    }

    /**
     * Upload profile photo for the current user
     * Uses legacy uploaded_by column since users have integer IDs but media.attachable_id is UUID
     */
    public function uploadProfilePhoto(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'file' => 'required|file|mimes:jpeg,png,jpg,gif,webp|max:5120', // Max 5MB
        ]);

        // Keep the previous assignment until the replacement is stored.
        $media = $this->mediaService->upload($request->file('file'), [
            'directory' => 'profile-photos',
            'uploaded_by' => $user->id, // Use legacy integer column
            'visibility' => Media::VISIBILITY_PRIVATE,
            'alt_text' => 'profile photo',
            'personal_profile' => true,
        ]);
        $this->savePersonalUser($user, ['profile_media_id'=>$media->id]);

        // Load providers relationship with logo media, cover image media, and business category
        $user->load(['providers.logoMedia', 'providers.coverImageMedia', 'providers.businessCategory']);
        $user->loadProfilePhoto();
        
        return response()->json($user);
    }

    /**
     * Remove profile photo from the current user
     * Uses legacy uploaded_by column since users have integer IDs but media.attachable_id is UUID
     */
    public function removeProfilePhoto(Request $request): JsonResponse
    {
        $user = $request->user();

        $this->savePersonalUser($user, ['profile_media_id'=>null]);

        // Load providers relationship with logo media, cover image media, and business category
        $user->load(['providers.logoMedia', 'providers.coverImageMedia', 'providers.businessCategory']);
        $user->loadProfilePhoto();
        
        return response()->json($user);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        $user = $request->user();
        if (!Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }

        $this->savePersonalUser($user, ['password' => Hash::make($validated['password'])]);
        $currentToken = $user->currentAccessToken();
        if ($currentToken && method_exists($currentToken, 'getKey')) {
            $user->tokens()->where('id', '<>', $currentToken->getKey())->delete();
        }

        return response()->json(['message' => 'Password changed. Other active API sessions were signed out.']);
    }

    public function resendEmailVerification(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email address is already verified.']);
        }

        $user->sendEmailVerificationNotification();
        return response()->json(['message' => 'A verification link has been sent to your email address.']);
    }

    public function verifyEmail(Request $request, int $id, string $hash)
    {
        abort_unless($request->hasValidSignature(), 403);
        $user = User::on(\App\Support\RlsContext::connectionName())->findOrFail($id);
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);
        if (!$user->hasVerifiedEmail()) {
            $user->setConnection(\App\Support\RlsContext::connectionName());
            $this->savePersonalUser($user, ['email_verified_at'=>now()]);
        }
        return redirect(\App\Support\PublicFrontendUrl::to('/personal-settings?email_verified=1'));
    }
}
