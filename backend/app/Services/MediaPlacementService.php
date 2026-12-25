<?php

namespace App\Services;

use App\Models\Media;
use Illuminate\Support\Facades\DB;

final class MediaPlacementService
{
    // All identifiers are server-defined. Callers must establish MediaScope first.
    private const TARGETS = [
        'logo'=>['providers','logo'],
        'cover'=>['providers','cover_image'],
        'background'=>['brand_experiences','background_image'],
        'service'=>['services','image_media_id'],
        'staff'=>['staff','photo'],
        'testimonial'=>['testimonials','media_id'],
    ];

    public function __construct(private MediaAuthorizationService $access) {}

    public function consumer(array $scope,string $target,string $id)
    {
        abort_unless(isset(self::TARGETS[$target]) && \Illuminate\Support\Str::isUuid($id),422);
        [$table]=self::TARGETS[$target];
        $query = DB::table($table)->where('id',$id)
            ->where($table==='providers'?'id':'provider_id',$scope['provider_id']);
        if (in_array($table,['providers','testimonials'],true)) {
            $query->whereNull('deleted_at');
        }
        if (!$scope['wide']) {
            abort_unless(in_array($table,['staff','testimonials'],true),403);
            $query->where('location_id',$scope['location_id']);
        }
        return $query;
    }

    public function replace(mixed $actor, string $target, string $id, ?string $asset, ?string $expected=null): void
    {
        $scope = $this->access->scope($actor);
        abort_unless($scope['owner_kind']==='organization' && isset(self::TARGETS[$target]),403);
        [$table,$column] = self::TARGETS[$target];
        $this->access->within($scope,function () use ($actor,$scope,$table,$id,$column,$asset,$expected,$target) {
            $query = $this->consumer($scope,$target,$id);
            $row = $query->lockForUpdate()->first();
            abort_unless($row,404);
            abort_if($expected && $row->{$column}!==$expected,409,'The placement changed. Refresh and try again.');
            if ($asset !== null) {
                abort_if($table==='testimonials' && !$row->consent_given,403);
                $this->assignable($actor,$asset,$scope,$row->location_id ?? null);
            }
            $query->update([$column=>$asset,'updated_at'=>now()]);
        });
    }

    public function assignable(mixed $actor,string $id,array $scope,?string $location): Media
    {
        $media = Media::whereKey($id)->firstOrFail();
        abort_unless($this->access->canAssign($media,$actor) && $media->published_at && $media->isPublic()
            && !in_array($media->purpose,['timeline','verification','profile'],true)
            && $media->owner_kind!=='customer',403);
        if ($this->access->canManage($media,$actor)) {
            abort_if($media->location_id && $media->location_id!==$location,403);
        } else {
            $grants = DB::table('media_grants')->where('media_id',$id)->where('permission','assign');
            $providerGrant = $scope['wide'] && (clone $grants)->where('recipient_kind','provider')
                ->where('recipient_id',$scope['provider_id'])->exists();
            abort_unless($providerGrant || ($location && $location===$scope['location_id']
                && $grants->where('recipient_kind','location')->where('recipient_id',$location)->exists()),403);
        }
        return $media;
    }
}
