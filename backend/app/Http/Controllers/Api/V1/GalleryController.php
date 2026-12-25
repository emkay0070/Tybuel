<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Models\Provider;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GalleryController extends Controller
{
    protected MediaService $mediaService;

    public function __construct(MediaService $mediaService)
    {
        $this->mediaService = $mediaService;
    }

    /**
     * Get gallery images for a provider
     */
    public function published(Request $request, string $provider): JsonResponse
    {
        $location = $request->validate(['location_id'=>'nullable|uuid'])['location_id'] ?? null;
        Provider::whereKey($provider)->where('active',true)->firstOrFail();
        if ($location) {
            \App\Models\Location::whereKey($location)->where('provider_id',$provider)->where('is_active',true)->firstOrFail();
        }
        $items = \Illuminate\Support\Facades\DB::table('published_gallery')
            ->where('provider_id',$provider)
            ->where(function ($q) use ($location) {
                $q->whereNull('location_id');
                if ($location) {
                    $q->orWhere('location_id',$location);
                }
            })->orderByDesc('created_at')->orderBy('id')->get()
            ->unique('id')->values()->map(fn($row)=>['id'=>$row->id,'url'=>Media::projectionUrl($row),
                'alt'=>$row->alt_text,'caption'=>$row->caption]);
        return response()->json($items)->header('Cache-Control','no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');

        if (!$providerId) {
            return response()->json(['error' => 'Provider context not found'], 400);
        }

        $location = app(\App\Services\MediaAuthorizationService::class)->scope($request->user())['location_id'];
        $media = Media::whereIn('id',\Illuminate\Support\Facades\DB::table('media_gallery_items')
            ->where('provider_id',$providerId)->where('location_id',$location)->select('media_id'))
            ->orderByDesc('created_at')->orderBy('id')->paginate(20);

        return response()->json($media);
    }

    /**
     * Upload a gallery image
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file'     => 'required_without:media_id|prohibits:media_id|image|max:10240',
            'media_id'=>'required_without:file|uuid',
            'alt_text' => 'nullable|string',
            'caption'  => 'nullable|string',
        ]);

        $providerId = $request->attributes->get('provider_id');

        if (!$providerId) {
            return response()->json(['error' => 'Provider context not found'], 400);
        }

        $provider = Provider::find($providerId);
        if (!$provider) {
            return response()->json(['error' => 'Provider not found'], 404);
        }

        $scope = app(\App\Services\MediaAuthorizationService::class)->scope($request->user());
        $location = $scope['location_id'];
        if (isset($validated['media_id'])) {
            $media = app(\App\Services\MediaPlacementService::class)
                ->assignable($request->user(),$validated['media_id'],$scope,$location);
        } else {
            $media = $this->mediaService->upload($request->file('file'), [
                'directory'=>'gallery','provider_id'=>$providerId,'location_id'=>$location,
                'alt_text'=>$validated['alt_text'] ?? 'Gallery image',
                'metadata'=>['caption'=>$validated['caption'] ?? null],
            ]);
        }
        $placement = \Illuminate\Support\Facades\DB::table('media_gallery_items')->insertOrIgnore([
            'provider_id'=>$providerId,'location_id'=>$location,'media_id'=>$media->id,
        ]);
        abort_unless($placement,409,'This image is already in the gallery.');
        return response()->json($media, 201);
    }

    /**
     * Unlink this gallery placement only
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $providerId = $request->attributes->get('provider_id');

        if (!$providerId) {
            return response()->json(['error' => 'Provider context not found'], 400);
        }

        $location = app(\App\Services\MediaAuthorizationService::class)->scope($request->user())['location_id'];
        abort_unless(\Illuminate\Support\Facades\DB::table('media_gallery_items')->where('provider_id',$providerId)
            ->where('location_id',$location)->where('media_id',$id)->delete(),404);

        return response()->json(null, 204);
    }

    /**
     * Update gallery image metadata
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'alt_text' => 'nullable|string',
            'caption'  => 'nullable|string',
        ]);

        $providerId = $request->attributes->get('provider_id');

        if (!$providerId) {
            return response()->json(['error' => 'Provider context not found'], 400);
        }

        $location = app(\App\Services\MediaAuthorizationService::class)->scope($request->user())['location_id'];
        abort_unless(\Illuminate\Support\Facades\DB::table('media_gallery_items')->where('provider_id',$providerId)
            ->where('location_id',$location)->where('media_id',$id)->exists(),404);
        $media = Media::where('id', $id)->where('purpose','gallery')->where('owner_kind','organization')
            ->where('provider_id', $providerId)
            ->firstOrFail();

        abort_unless(app(\App\Services\MediaAuthorizationService::class)->canManage($media,$request->user()),403);
        $media->update([
            'alt_text' => $validated['alt_text'] ?? $media->alt_text,
            'metadata' => array_merge($media->metadata ?? [], [
                'caption' => $validated['caption'] ?? null,
            ]),
        ]);

        return response()->json($media);
    }
}
