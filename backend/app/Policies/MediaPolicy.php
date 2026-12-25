<?php

namespace App\Policies;

use App\Models\Media;
use App\Models\User;
use App\Models\SpecialistAccount;
use App\Models\PortalAccount;
use App\Services\MediaAuthorizationService;
use Illuminate\Auth\Access\HandlesAuthorization;

class MediaPolicy
{
    use HandlesAuthorization;

    protected MediaAuthorizationService $authService;

    public function __construct(MediaAuthorizationService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Determine if the user can view the media.
     */
    public function view(mixed $user, Media $media): bool
    {
        return $this->authService->canRead($media, $user);
    }

    /**
     * Determine if the user can create media.
     */
    public function create(mixed $user): bool
    {
        // Any authenticated user can upload media
        // The attachable relationship is validated during upload
        return $user instanceof User 
            || $user instanceof SpecialistAccount 
            || $user instanceof PortalAccount;
    }

    /**
     * Determine if the user can update the media metadata.
     */
    public function update(mixed $user, Media $media): bool
    {
        return $this->authService->canManage($media, $user);
    }

    /**
     * Determine if the user can delete the media.
     */
    public function delete(mixed $user, Media $media): bool
    {
        return $this->authService->canDelete($media, $user);
    }

    /**
     * Determine if the user can upload media for a specific attachable.
     */
    public function uploadFor(mixed $user, mixed $attachable): bool
    {
        return $this->authService->canUploadFor($user, $attachable);
    }

    public function assign(mixed $actor, Media $media): bool { return $this->authService->canAssign($media,$actor); }
    public function share(mixed $actor, Media $media): bool { return $this->authService->canShare($media,$actor); }
    public function publish(mixed $actor, Media $media): bool { return $this->authService->canPublish($media,$actor); }
    public function retrieve(mixed $actor, Media $media): bool { return $this->authService->canRead($media,$actor); }
}
