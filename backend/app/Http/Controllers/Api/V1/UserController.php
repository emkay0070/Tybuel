<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    protected MediaService $mediaService;

    public function __construct(MediaService $mediaService)
    {
        $this->mediaService = $mediaService;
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

    /**
     * Update the current authenticated user's profile
     */
    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:users,email,' . $user->id,
            'photo_url' => 'sometimes|nullable|string',
        ]);

        // Explicitly invalidate email verification state if email address is updated
        if (isset($validated['email']) && strtolower(trim($validated['email'])) !== strtolower(trim($user->email))) {
            $user->email = strtolower(trim($validated['email']));
            $user->email_verified_at = null;
            if ($user->status === 'email_verified') {
                $user->status = 'registered';
            }
            unset($validated['email']);
        }

        $user->update($validated);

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
            'visibility' => Media::VISIBILITY_PUBLIC,
            'alt_text' => 'profile photo',
        ]);
        $user->forceFill(['profile_media_id'=>$media->id])->saveOrFail();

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

        $user->forceFill(['profile_media_id'=>null])->saveOrFail();

        // Load providers relationship with logo media, cover image media, and business category
        $user->load(['providers.logoMedia', 'providers.coverImageMedia', 'providers.businessCategory']);
        $user->loadProfilePhoto();
        
        return response()->json($user);
    }
}
