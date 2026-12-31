<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\{Media,Provider,Location,Specialist,Customer,Service};
use App\Services\{MediaAuthorizationService,MediaService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage};

class MediaController extends Controller
{
    public function __construct(private MediaService $service, private MediaAuthorizationService $auth) {}

    public function choices(Request $request)
    {
        $scope=$this->auth->scope($request->user());
        return $this->auth->within($scope,fn()=>response()->json(
            app(\App\Services\MediaBrowser::class)->browse($request,$scope)
        )->header('Cache-Control','private, no-store'));
    }

    public function rename(Request $request,string $media)
    {
        $name=$request->validate(['alt_text'=>'required|string|max:150'])['alt_text'];
        return $this->authorized($request,$media,'update',function ($m) use ($name) {
            $m->update(['alt_text'=>$name]);
            return response()->noContent();
        });
    }

    public function recipients(Request $request,string $media)
    {
        $data=$request->validate(['kind'=>'required|in:provider,specialist','q'=>'required|string|min:2|max:80']);
        return $this->authorized($request,$media,'share',function () use ($data) {
            $business=$data['kind']==='provider';
            $column=$business?'display_name':'name';
            return response()->json(DB::table($business?'providers':'specialists')
                ->where('active',true)->when($business,fn($q)=>$q->whereNull('deleted_at'))
                ->where($column,'ilike','%'.$data['q'].'%')->orderBy($column)->limit(12)
                ->get(['id',"$column as name",$business?'slug':'handle']));
        });
    }

    public function professional(Request $request,string $target)
    {
        $data=$request->validate(['ids'=>'required|array|min:1|max:20','ids.*'=>'required|distinct|uuid','unlink'=>'sometimes|boolean']);
        $scope=$this->auth->scope($request->user('specialist'));
        abort_unless($scope['owner_kind']==='specialist',403);
        return $this->auth->within($scope,function () use ($scope,$data,$target) {
            $person=Specialist::whereKey($scope['specialist_id'])->lockForUpdate()->firstOrFail();
            $unlink=!empty($data['unlink']);
            if (!$unlink) {
                foreach ($data['ids'] as $id) $this->auth->requirePublishedAssignment($id,$target);
            }
            if ($target==='portrait') {
                abort_unless(count($data['ids'])===1,422);
                abort_if($unlink && $person->photo_media_id!==$data['ids'][0],409);
                $person->photo_media_id=$unlink?null:$data['ids'][0];
            } else {
                $current=$person->portfolio??[];
                abort_if(collect($current)->contains(fn($v)=>!is_string($v)),409,'This portfolio contains legacy entries.');
                $person->portfolio=array_values($unlink?array_diff($current,$data['ids']):array_unique(array_merge($current,$data['ids'])));
            }
            $person->saveOrFail();
            return response()->noContent();
        });
    }

    public function targets(Request $request)
    {
        $s=$this->auth->scope($request->user());
        abort_unless($s['owner_kind']==='organization',403);
        $data=$request->validate(['kind'=>'required|in:service,staff,testimonial,background','q'=>'nullable|string|max:100']);
        [$table,$column]=match($data['kind']){
            'service'=>['services','name'],'staff'=>['staff','name'],
            'testimonial'=>['testimonials','customer_name'],'background'=>['brand_experiences',null],
        };
        $q=DB::table($table)->where('provider_id',$s['provider_id']);
        if ($table==='testimonials') $q->where('consent_given',true)->whereNull('deleted_at');
        if (!$s['wide']) {
            abort_unless(in_array($table,['staff','testimonials']),403);
            $q->where('location_id',$s['location_id']);
        }
        if (!$column) return response()->json($q->get(['id'])->map(fn($r)=>['id'=>$r->id,'name'=>'Business background']));
        return response()->json($q->where($column,'ilike','%'.($data['q']??'').'%')
            ->orderBy($column)->limit(30)->get(['id',"$column as name"]));
    }

    public function placement(Request $request, string $target, string $id)
    {
        $data = $request->validate(['media_id'=>'present|nullable|uuid','expected'=>'sometimes|uuid']);
        app(\App\Services\MediaPlacementService::class)->replace($request->user(),$target,$id,$data['media_id'],$data['expected']??null);
        return response()->noContent();
    }

    public function upload(Request $request)
    {
        return $this->store($request,false);
    }

    public function uploadBase64(Request $request)
    {
        return $this->store($request,true);
    }

    private function store(Request $request, bool $base64)
    {
        $data = $request->validate([
            ($base64?'data':'file') => $base64?'required|string|max:13981100':'required|file|max:10240',
            'directory'=>'sometimes|in:uploads,specialists/photos,services,portfolio,brand-experience',
            'visibility'=>'sometimes|in:private,authenticated,public',
            'alt_text'=>'nullable|string|max:255','location_id'=>'nullable|uuid',
            'attachable_type'=>'required_with:attachable_id|string|in:provider,location,specialist,service,customer',
            'attachable_id'=>'required_with:attachable_type|uuid',
            'owner_kind'=>'prohibited','owner_id'=>'prohibited','provider_id'=>'prohibited',
            'organization_id'=>'prohibited','specialist_id'=>'prohibited','customer_id'=>'prohibited',
            'disk'=>'prohibited','path'=>'prohibited','uploader'=>'prohibited',
        ]);
        if (isset($data['attachable_type'])) {
            $class = ['specialist'=>Specialist::class,'service'=>Service::class,'customer'=>Customer::class,
                'provider'=>Provider::class,'location'=>Location::class][$data['attachable_type']];
            $data['attachable'] = $class::findOrFail($data['attachable_id']);
        }
        $media = $base64 ? $this->service->uploadFromBase64($data['data'],$data)
            : $this->service->upload($request->file('file'),$data);
        return response()->json($media,201);
    }

    private function authorized(Request $request, string $id, string $ability, callable $use)
    {
        $actor = $request->user();
        return $this->auth->within($this->auth->scope($actor),function () use ($id,$actor,$ability,$use) {
            $media = Media::whereKey($id)->when(!in_array($ability,['view','retrieve'],true),fn($q)=>$q->lockForUpdate())->firstOrFail();
            abort_unless(app(\App\Policies\MediaPolicy::class)->$ability($actor,$media),403);
            return $use($media);
        });
    }

    public function show(Request $request, string $media)
    {
        return $this->authorized($request,$media,'view',fn($m)=>response()->json(
            app(\App\Services\MediaBrowser::class)->details($m,$request)
        )->header('Cache-Control','private, no-store'));
    }

    public function destroy(Request $request, string $media)
    {
        return $this->authorized($request,$media,'delete',function ($m) {
            $this->service->delete($m);
            return response()->noContent();
        });
    }

    public function file(Request $request, string $media)
    {
        return $this->authorized($request,$media,'retrieve',function ($m) {
            abort_unless($m->disk==='local' && $m->purpose!=='verification',404);
            return $this->stream($m->path,$m->mime_type);
        });
    }

    public function published(string $media)
    {
        $row = DB::table('published_images')->where('id',$media)->whereNull('legacy_path')->first();
        abort_unless($row,404);
        $ext = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'][$row->mime_type];
        return $this->stream('media/'.$row->id.'.'.$ext,$row->mime_type);
    }

    public function personalProfile(string $user, string $media)
    {
        $scope = ['owner_kind'=>'user', 'owner_user_id'=>$user];
        return $this->auth->within($scope, function () use ($user, $media) {
            $account = \App\Models\User::on(DB::getDefaultConnection())->findOrFail($user);
            abort_unless((string)$account->profile_media_id === $media, 404);
            $asset = Media::whereKey($media)->where('owner_kind','user')
                ->where('owner_user_id',$user)->where('purpose','profile')->firstOrFail();
            abort_unless($asset->disk === 'local' && $asset->visibility === Media::VISIBILITY_PRIVATE, 404);
            return $this->stream($asset->path, $asset->mime_type);
        });
    }

    private function stream(string $path,string $mime)
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path),404);
        return $disk->response($path,'image',[
            'Content-Type'=>$mime,'X-Content-Type-Options'=>'nosniff',
            'Cache-Control'=>'private, no-store','Content-Security-Policy'=>"default-src 'none'",
        ]);
    }

    public function share(Request $request,string $media)
    {
        $data = $request->validate([
            'recipient_kind'=>'required|in:provider,location,specialist,customer',
            'recipient_id'=>'required|uuid','permission'=>'sometimes|in:read,assign',
            'revoke'=>'sometimes|boolean',
        ]);
        return $this->authorized($request,$media,'share',function ($m) use ($data) {
            $key = ['media_id'=>$m->id,'recipient_kind'=>$data['recipient_kind'],'recipient_id'=>$data['recipient_id']];
            if (empty($data['revoke']) && isset($data['permission']) && DB::table('media_grants')->where($key)->where('permission',$data['permission'])->exists()) {
                return response()->noContent();
            }
            DB::table('media_grants')->where($key)->delete();
            if (!($data['revoke'] ?? false)) {
                abort_unless(isset($data['permission']),422);
                abort_if($data['permission']==='assign' && (!$m->published_at || $m->owner_kind==='customer'),403);
                DB::table('media_grants')->insert($key+['permission'=>$data['permission']]);
            }
            return response()->noContent();
        });
    }

    public function publication(Request $request,string $media)
    {
        $data = $request->validate(['publish'=>'required|boolean','consent'=>'sometimes|accepted']);
        return $this->authorized($request,$media,'update',function ($m) use ($data,$request) {
            abort_unless($m->disk==='local',409);
            if (!$data['publish']) {
                DB::table('media_grants')->where('media_id',$m->id)->where('permission','assign')->delete();
            }
            if ($m->owner_kind==='customer') {
                abort_if($data['publish'] && empty($data['consent']),403);
                $m->consent_at = $data['publish'] ? now() : null;
            }
            if ($data['publish']) {
                abort_unless($this->auth->canPublish($m,$request->user()),403);
            }
            $m->published_at = $data['publish'] ? now() : null;
            $m->visibility = $data['publish'] ? 'public' : 'private';
            $m->save();
            return response()->json($m->only(['id','visibility','url']));
        });
    }
}
