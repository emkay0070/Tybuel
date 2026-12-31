<?php

namespace App\Services;

use App\Models\{Media, User, SpecialistAccount, PortalAccount, ProviderUser, Provider, Location, Specialist, Customer, Service, CustomerTimeline};
use App\Support\RlsContext;
use Illuminate\Support\Facades\DB;

class MediaAuthorizationService
{
    public function personalScope(User $actor): array
    {
        abort_unless($actor->isActive(), 403);
        return ['owner_kind'=>'user', 'owner_user_id'=>(string)$actor->id];
    }

    /** Only authenticated identities and verified provider membership can establish a scope. */
    public function scope(mixed $actor, ?string $provider = null, ?string $location = null): array
    {
        if ($actor instanceof SpecialistAccount && $actor->specialist_id && $actor->is_active) {
            return ['owner_kind'=>'specialist', 'specialist_id'=>$actor->specialist_id];
        }
        if ($actor instanceof PortalAccount && $actor->customer_id) {
            return ['owner_kind'=>'customer', 'customer_id'=>$actor->customer_id];
        }
        abort_unless($actor instanceof User && $actor->isActive(), 403);
        $provider ??= request()->attributes->get('provider_id') ?? request()->header('X-Provider-Id');
        if (!$provider && ($actor->isPlatformOwner() || $actor->isPlatformSuperAdmin())) {
            return ['owner_kind'=>'platform'];
        }
        if (!$provider) {
            $ids = $actor->providers()->limit(2)->pluck('providers.id');
            abort_unless($ids->count() === 1, 403);
            $provider = $ids->first();
        }
        $membership = ProviderUser::where('user_id', $actor->id)->where('provider_id', $provider)->first();
        abort_unless($membership && in_array($membership->role, ['owner','admin','manager'], true), 403);
        $org = $membership->provider?->organization_id;
        abort_unless($org && (!RlsContext::current() || RlsContext::current() === $org), 403);
        $location ??= request()->attributes->get('location_id') ?? request()->header('X-Location-Id');
        if ($location === 'all') {
            $location = null;
        }
        abort_unless($membership->isProviderWide() || $location, 403);
        if ($location) {
            abort_unless($membership->canAccessLocation($location)
                && Location::whereKey($location)->where('provider_id',$provider)->exists(), 403);
        }
        return ['owner_kind'=>'organization','organization_id'=>$org,'provider_id'=>$provider,
            'location_id'=>$location,'wide'=>$membership->isProviderWide()];
    }

    public function within(array $scope, callable $action): mixed
    {
        $db = DB::connection(RlsContext::connectionName());
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($db->getName());
        try {
            return $db->transaction(function () use ($db,$scope,$action) {
                $actor = auth()->user();
                $settings = [
                    'app.media_user'=>$scope['owner_user_id'] ?? ($actor instanceof User ? (string)$actor->id : ''),
                    'app.media_actor'=>$actor ? get_class($actor).':'.$actor->getKey() : '',
                    'app.current_organization_id'=>$scope['organization_id'] ?? '',
                    'app.current_specialist_id'=>$scope['specialist_id'] ?? '',
                    'app.current_customer_id'=>$scope['customer_id'] ?? '',
                    'app.media_provider'=>$scope['provider_id'] ?? '',
                    'app.media_location'=>$scope['location_id'] ?? '',
                    'app.media_wide'=>!empty($scope['wide']) ? '1' : '',
                    'app.media_platform'=>$scope['owner_kind']==='platform' ? '1' : '',
                ];
                foreach ($settings as $key=>$value) {
                    $old[$key] = $db->selectOne('select current_setting(?,true) as prior',[$key])->prior ?? '';
                    $db->selectOne('select set_config(?,?,true)',[$key,$value]);
                }
                $result = $action();
                foreach ($old as $key=>$value) {
                    $db->selectOne('select set_config(?,?,true)',[$key,$value]);
                }
                return $result;
            });
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    public function canManage(Media $media, mixed $actor): bool
    {
        if (!$actor || $media->trashed() || $media->owner_kind === 'unresolved') {
            return false;
        }
        $scope = $media->owner_kind === 'user' && $actor instanceof User
            ? $this->personalScope($actor)
            : $this->scope($actor);
        return $scope['owner_kind'] === $media->owner_kind && match ($media->owner_kind) {
            'user' => $actor instanceof User && ($scope['owner_user_id'] ?? null) === (string)$media->owner_user_id,
            'organization' => $scope['organization_id'] === $media->organization_id
                && $scope['provider_id'] === $media->provider_id
                && ($scope['wide'] || $scope['location_id'] === $media->location_id),
            'customer' => $scope['customer_id'] === $media->customer_id,
            'specialist' => $scope['specialist_id'] === $media->specialist_id,
            'platform' => true,
            default => false,
        };
    }

    private function granted(Media $media, mixed $actor, bool $assign): bool
    {
        if (!$actor || $media->trashed() || $media->owner_kind === 'unresolved') {
            return false;
        }
        $s = $this->scope($actor);
        foreach (['customer','specialist','provider','location'] as $kind) {
            if (empty($s[$kind.'_id']) || ($kind==='provider' && !$s['wide'])) {
                continue;
            }
            if (DB::table('media_grants')->where(['media_id'=>$media->id,'recipient_kind'=>$kind,
                'recipient_id'=>$s[$kind.'_id']])->when($assign,fn($q)=>$q->where('permission','assign'))->exists()) {
                return true;
            }
        }
        return false;
    }

    public function canRead(Media $m, mixed $a): bool
    {
        return $this->canManage($m,$a) || $this->granted($m,$a,false);
    }

    public function canAssign(Media $m, mixed $a): bool
    {
        return $this->canManage($m,$a) || $this->granted($m,$a,true);
    }

    public function requirePublishedAssignment(string $id, string $purpose): void
    {
        $media = Media::findOrFail($id);
        abort_unless(($media->purpose === $purpose || ($media->purpose==='image' && $media->owner_kind!=='customer')) && $media->published_at && $media->isPublic()
            && $this->canAssign($media,auth()->user()),403);
    }

    public function canPublish(Media $m, mixed $a): bool
    {
        return $this->canManage($m,$a) && !in_array($m->purpose,['timeline','verification','legacy'],true)
            && ($m->owner_kind !== 'customer' || $m->consent_at !== null);
    }

    public function canShare(Media $m, mixed $a): bool
    {
        return $this->canManage($m,$a) && $m->purpose !== 'verification';
    }

    public function canDelete(Media $m, mixed $a): bool { return $this->canManage($m,$a); }
    public function canReplace(Media $m, mixed $a): bool { return $this->canManage($m,$a); }

    public function canUploadFor(mixed $actor, mixed $target): bool
    {
        $s = $this->scope($actor);
        return match (true) {
            $target instanceof Specialist => ($s['specialist_id'] ?? null) === $target->id,
            $target instanceof Customer => ($s['customer_id'] ?? null) === $target->id,
            $target instanceof CustomerTimeline => isset($s['customer_id']) && $s['customer_id'] === $target->customer_id,
            $target instanceof Provider => !empty($s['wide']) && $s['provider_id'] === $target->id,
            $target instanceof Location => ($s['provider_id'] ?? null) === $target->provider_id
                && (!empty($s['wide']) || ($s['location_id'] ?? null) === $target->id),
            $target instanceof \App\Models\BrandExperience, $target instanceof Service => !empty($s['wide']) && $s['provider_id'] === $target->provider_id,
            default => false,
        };
    }
}
