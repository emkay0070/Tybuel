<?php

namespace App\Services;

use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MediaBrowser
{
    private const GROUPS = [
        'branding'=>['providers','brand_experiences'],
        'services'=>['services'],
        'gallery'=>['media_gallery_items'],
        'team'=>['staff','specialists','users'],
        'timeline'=>['customer_timelines'],
        'testimonials'=>['testimonials'],
    ];

    public function __construct(private MediaAuthorizationService $access) {}

    public function browse(Request $request, array $scope)
    {
        $params=$request->validate([
            'q'=>'nullable|string|max:100','category'=>'nullable|string|max:32',
            'target'=>'nullable|in:logo,cover,background,staff,service,testimonial,gallery,portrait,portfolio,craft,timeline',
            'entity'=>'nullable|uuid','asset'=>'nullable|uuid','page'=>'integer|min:1','library'=>'boolean',
        ]);
        $q=Media::query()->whereNotIn('purpose',['verification','legacy'])->where('mime_type','like','image/%');
        if (isset($params['asset'])) $q->whereKey($params['asset']);
        $target=$params['target']??null;
        $org=$scope['owner_kind']==='organization';
        if ($org && $scope['location_id']) {
            $q->where(fn($b)=>$b->whereNull('location_id')->orWhere('location_id',$scope['location_id'])->orWhereRaw('not media_controls(media.id)'));
        }
        if ($target==='timeline') {
            abort_unless($scope['owner_kind']==='customer',403);
            $q->where('purpose','timeline')->where('customer_id',$scope['customer_id'])->where('visibility','private');
        } elseif ($target || !$request->boolean('library')) {
            $location=$scope['location_id']??null;
            if (in_array($target,['portrait','portfolio','craft'],true)) {
                abort_unless($scope['owner_kind']==='specialist',403);
                $q->whereIn('purpose',['image',$target==='craft'?'service':$target]);
                if ($target==='craft') $q->where('specialist_id',$scope['specialist_id']);
            } elseif ($target) {
                abort_unless($org,403);
                if ($target!=='gallery') {
                    $row=app(MediaPlacementService::class)->consumer($scope,$target,$params['entity']??'')->firstOrFail();
                    abort_if($target==='testimonial' && !$row->consent_given,403);
                    $location=$row->location_id??null;
                }
            }
            $q->whereNotNull('published_at')->where('visibility','public')->where('owner_kind','<>','customer')
                ->whereNotIn('purpose',['timeline','profile'])
                ->where(function ($b) use ($org,$location,$scope) {
                    $b->where(function ($own) use ($org,$location) {
                        $own->whereRaw('media_controls(media.id)');
                        if ($org) $own->where(fn($l)=>$l->whereNull('location_id')->orWhere('location_id',$location));
                    })->orWhereExists(function ($g) use ($org,$location,$scope) {
                        $g->from('media_grants')->whereColumn('media_grants.media_id','media.id')->where('permission','assign')
                            ->where(function ($grant) use ($org,$location,$scope) {
                                if (!$org) {
                                    $grant->where('recipient_kind','specialist')->where('recipient_id',$scope['specialist_id']??null);
                                    return;
                                }
                                $grant->where(fn($p)=>$p->where('recipient_kind','provider')->where('recipient_id',$scope['wide']?$scope['provider_id']:null));
                                if ($location && $location===$scope['location_id']) {
                                    $grant->orWhere(fn($l)=>$l->where('recipient_kind','location')->where('recipient_id',$location));
                                }
                            });
                    });
                });
        }
        if ($term=trim($params['q']??'')) {
            $q->where(fn($b)=>$b->where('alt_text','ilike',"%$term%")->orWhere('purpose','ilike',"%$term%"));
        }
        $category=$params['category']??'';
        if (isset(self::GROUPS[$category])) {
            $q->whereIn('id',DB::table('media_usages')->select('media_id')->whereIn('consumer',self::GROUPS[$category]));
        } elseif ($category==='unassigned') {
            $q->whereRaw('media_controls(media.id) and not media_in_use(media.id)');
        } elseif ($category==='shared') {
            $q->whereRaw('not media_controls(media.id)');
        } elseif ($category==='private') {
            $q->whereNull('published_at');
        } elseif ($category==='published') {
            $q->whereNotNull('published_at');
        }
        return $q->select('media.*')->selectRaw('media_controls(media.id) as managed')
            ->orderByDesc('created_at')->orderBy('id')->paginate(24)->through(fn($m)=>
                $m->only(['id','url','purpose','alt_text','visibility','managed','created_at','mime_type','size','width','height']));
    }

    public function details(Media $m,Request $request): array
    {
        $actor=$request->user();
        $managed=$this->access->canManage($m,$actor);
        $s=$this->access->scope($actor);
        $usage=DB::table('media_usages')->where('media_id',$m->id)->get()->map(function ($u) use ($s) {
            [$label,$target,$name]=match($u->consumer) {
                'providers'=>['Business profile',$u->slot==='logo'?'logo':'cover','display_name'],
                'services'=>['Service photograph',$u->slot==='image_media_id'?'service':null,'name'],
                'staff'=>['Team photograph',$u->slot==='photo'?'staff':null,'name'],
                'testimonials'=>['Testimonial','testimonial','customer_name'],
                'brand_experiences'=>['Brand background','background',null],
                'media_gallery_items'=>['Business gallery','gallery',null],
                'specialists'=>['Professional profile',in_array($u->slot,['photo_media_id','portfolio'])?($u->slot==='portfolio'?'portfolio':'portrait'):null,'name'],
                'customer_timelines'=>['Personal timeline','timeline','service_name'],
                default=>['Account photograph',null,null],
            };
            $title=$name?DB::table($u->consumer)->where('id',$u->consumer_id)->value($name):null;

            if ($target==='gallery' && ($s['location_id']??null)!==$u->location_id) $target=null;
            if ($s['owner_kind']==='organization' && !$s['wide'] && !in_array($target,['staff','gallery','testimonial'])) $target=null;
            return ['title'=>$title?:$label,'label'=>$label,'target'=>$target,'slot'=>$u->slot,'entity'=>$u->consumer_id];
        });
        $grants=DB::table('media_grants')->where('media_id',$m->id)->get(['recipient_kind','recipient_id','permission'])
            ->map(function ($g) use ($managed) {
                $table=match($g->recipient_kind) {'provider'=>'providers','specialist'=>'specialists','location'=>'locations',default=>null};
                $name=$managed && $table?DB::table($table)->where('id',$g->recipient_id)->value($table==='providers'?'display_name':'name'):null;
                return ['name'=>$name?:ucfirst($g->recipient_kind),'permission'=>$g->permission]+($managed?(array)$g:[]);
            });
        return $m->only(['id','url','purpose','alt_text','visibility','created_at','mime_type','size','width','height','owner_kind'])+[
            'managed'=>$managed,'usages'=>$usage,'grants'=>$grants,
            'uploaded_by_you'=>$m->isUploadedBy($actor),
            'can_share'=>$this->access->canShare($m,$actor),
            'can_publish'=>$managed && $m->disk==='local' && !in_array($m->purpose,['timeline','verification','legacy']),
            'can_delete'=>$managed && $m->disk==='local',
            'in_use'=>$managed && DB::selectOne('select media_in_use(?) as used',[$m->id])->used,
        ];
    }
}
