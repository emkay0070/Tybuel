<?php

namespace App\Models;

use Database\Factories\MediaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Media extends Model
{
    use HasUuids, SoftDeletes, HasFactory;

    // --- Visibility constants ---
    /** Served publicly — profile photos, service images, branding, portfolios */
    public const VISIBILITY_PUBLIC = 'public';

    /** Readable by any authenticated actor — shared non-sensitive assets */
    public const VISIBILITY_AUTHENTICATED = 'authenticated';

    /** Readable only by owner/uploader — IDs, verification docs, private photos */
    public const VISIBILITY_PRIVATE = 'private';

    protected $fillable = [
        // Storage
        'disk',
        'path',
        'filename',
        'mime_type',
        'size',
        'width',
        'height',
        'alt_text',
        'metadata',

        // Operational attribution. Ownership is set only by the server.
        'provider_id',
        
        // Optional location context (for physical-location scoped media)
        'location_id',

        // Legacy uploader (bigint → users table). Kept for backward compatibility.
        // New code should use uploader_type/uploader_id instead.
        'uploaded_by',

        // Who uploaded this? (polymorphic — User, SpecialistAccount, PortalAccount)
        'uploader_type',
        'uploader_id',

        // What entity does this media belong to? (polymorphic — Specialist, Location, Service, Customer, etc.)
        'attachable_type',
        'attachable_id',

        // Visibility level
        'visibility',
    ];

    protected $hidden = ['path','disk','filename','uploader_id','uploader_type','uploaded_by','attachable_id','attachable_type','owner_user_id'];

    protected $casts = [
        'metadata' => 'array',
        'size'     => 'integer',
        'width'    => 'integer',
        'height'   => 'integer',
    ];

    protected $appends = ['url'];

    // --- Attribute accessors ---

    public function getUrlAttribute(): ?string
    {
        if (!$this->isPublic() || $this->trashed() || !$this->published_at) {
            return null;
        }

        return $this->disk === 'public' ? Storage::disk('public')->url($this->path)
            : ($this->disk === 'local' ? \App\Support\PublicFrontendUrl::to('/backend/api/v1/public/media/' . $this->id) : null);
    }

    public static function publishedUrl(?string $id): ?string
    {
        if (!\Illuminate\Support\Str::isUuid($id)) {
            return null;
        }
        $row = \Illuminate\Support\Facades\DB::table('published_images')->where('id',$id)->first(['id','legacy_path']);
        return $row ? self::projectionUrl($row) : null;
    }

    public static function personalProfileUrl(int|string $userId, ?string $mediaId): ?string
    {
        if (!\Illuminate\Support\Str::isUuid($mediaId)) return null;
        $relative = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'media.profile-photo', now()->addDays(7), ['user'=>$userId, 'media'=>$mediaId], false,
        );
        return \App\Support\PublicFrontendUrl::to('/backend' . $relative);
    }

    public static function projectionUrl(object $row): string
    {
        if ($row->legacy_path && !\Illuminate\Support\Str::isUuid((string) $row->legacy_path)) {
            $url = static::legacyImageUrl((string) $row->legacy_path);
            if ($url !== null) {
                return $url;
            }
        }

        return \App\Support\PublicFrontendUrl::to('/backend/api/v1/public/media/' . $row->id);
    }

    /** Historical references may contain a media key, disk path or full URL. */
    public static function legacyImageUrl(?string $value): ?string
    {
        $value = trim($value ?? '');
        if ($value === '') {
            return null;
        }
        if (\Illuminate\Support\Str::isUuid($value)) {
            return static::publishedUrl($value);
        }
        if (preg_match('~^https?://~i', $value)) {
            return filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
        }
        if (str_contains($value, ':') || str_contains($value, '..') || str_starts_with($value, '//')) {
            return null;
        }
        $path = preg_replace('~^storage/~', '', ltrim($value, '/'));
        return Storage::disk('public')->url($path);
    }

    // --- Relations ---

    /**
     * The authenticated actor that uploaded this file.
     * Polymorphic: resolves to User, SpecialistAccount, or PortalAccount.
     */
    public function uploader(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'uploader_type', 'uploader_id');
    }

    /**
     * The domain entity this media is attached to / belongs to.
     * Polymorphic: Specialist, Location, Service, Customer, CustomerTimeline, Provider, etc.
     *
     * This is the authoritative ownership anchor used by MediaAuthorizationService.
     */
    public function attachable(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'attachable_type', 'attachable_id');
    }

    /**
     * Legacy: direct relation to User (salon/admin) who uploaded.
     * Only populated for media uploaded before the morph columns were added.
     *
     * @deprecated Use uploader() instead.
     */
    public function legacyUploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    // --- Convenience helpers ---

    public function isPublic(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLIC;
    }

    public function isPrivate(): bool
    {
        return $this->visibility === self::VISIBILITY_PRIVATE;
    }

    /**
     * Determine if the given actor is the morph-tracked uploader of this media.
     * Falls back to the legacy uploaded_by for old User-uploaded records.
     */
    public function isUploadedBy(mixed $actor): bool
    {
        // New morph-based check
        if ($this->uploader_type && $this->uploader_id) {
            return $this->uploader_type === get_class($actor)
                && (string) $this->uploader_id === (string) $actor->getKey();
        }

        // Legacy fallback: uploaded_by is a bigint → users.id
        if ($actor instanceof User && $this->uploaded_by) {
            return (int) $this->uploaded_by === (int) $actor->getKey();
        }

        return false;
    }

    // --- Scopes ---

    public function scopeForProvider($query, $providerId)
    {
        return $query->where('provider_id', $providerId);
    }

    public function scopeForLocation($query, $locationId)
    {
        return $query->where('location_id', $locationId);
    }

    public function scopeProviderLevel($query)
    {
        return $query->whereNull('location_id');
    }

    public function scopeLocationScoped($query)
    {
        return $query->whereNotNull('location_id');
    }

    public function scopeImages($query)
    {
        return $query->where('mime_type', 'like', 'image/%');
    }

    public function scopePublic($query)
    {
        return $query->where('visibility', self::VISIBILITY_PUBLIC);
    }
}
