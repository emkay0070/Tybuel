<?php

// Run explicitly with php tests/Integration/MediaLifecycle.php. No test DB bootstrap.
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;

require dirname(__DIR__,2).'/vendor/autoload.php';
$app = require dirname(__DIR__,2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = DB::connection('pgsql_tybuel_admin');
if (!$app->environment('local') || $db->getConfig('host')!=='127.0.0.1'
    || $db->getConfig('database')!=='tybuel' || (int)$db->getConfig('port')!==5433) {
    throw new RuntimeException('Local development only');
}
$check = static function ($ok,$name) {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
};
$deny = static function ($fn,$state,$name) use ($db,$check) {
    try {
        $db->transaction($fn);
    } catch (QueryException $e) {
        if ((string)$e->getCode()!==$state) throw $e;
        $check(true,$name);
        return;
    }
    throw new RuntimeException("Accepted $name");
};
$db->beginTransaction();
try {
    $check($db->selectOne("select current_database()='tybuel' and inet_server_port()=5433 and current_user='tybuel_admin' as ok")->ok,'development target');
    $a = $db->table('providers')->whereNotNull('organization_id')->whereNull('deleted_at')->first();
    $b = $db->table('providers')->where('organization_id','<>',$a->organization_id)->whereNull('deleted_at')->first();
    $uuid = fn()=>(string)Str::uuid();
    $make = function ($owner) use ($db,$uuid) {
        $id=$uuid();
        $db->table('media')->insert($owner+['id'=>$id,'disk'=>'local','path'=>"media/$id.png",'filename'=>"$id.png",
            'mime_type'=>'image/png','size'=>1,'purpose'=>'service','visibility'=>'public','published_at'=>now()]);
        return $id;
    };
    $org=['owner_kind'=>'organization','provider_id'=>$a->id,'organization_id'=>$a->organization_id];
    $asset=$make($org);
    $second=$make($org);
    $spec=$make(['owner_kind'=>'specialist','specialist_id'=>$db->table('specialists')->value('id')]);
    $customer=$db->table('customers')->value('id');
    $deny(fn()=>$make(['owner_kind'=>'customer','customer_id'=>$customer]),'23514','customer publication without consent');
    $deny(fn()=>$make($org+['location_id'=>$db->table('locations')->where('provider_id','<>',$a->id)->value('id')]),'P0001','wrong location');
    $service=function ($provider,$media) use($db,$uuid) {
        $id=$uuid();
        $db->table('services')->insert(['id'=>$id,'name'=>"Probe $id",'provider_id'=>$provider,'price'=>1,'duration'=>10,'image_media_id'=>$media]);
        return $id;
    };
    $s1=$service($a->id,$asset);
    $s2=$service($a->id,$asset);
    $uses=fn()=>$db->table('media_usages')->where('media_id',$asset)->count();
    $check($uses()===2,'one stored identity, two placements');
    $deny(fn()=>$service($b->id,$asset),'42501','cross-organization use');
    $deny(fn()=>$service($a->id,$spec),'42501','unshared specialist use');
    $current=$db->table('services')->where('id',$s1);
    $deny(fn()=>$current->update(['image_media_id'=>$spec]),'42501','failed replacement');
    $check($current->value('image_media_id')===$asset && $uses()===2,'original preserved');
    $current->update(['image_media_id'=>null]);
    $check($uses()===1,'independent unlink');
    $media=$db->table('media')->where('id',$asset);
    $deny(fn()=>$media->update(['deleted_at'=>now()]),'23503','referenced deletion');
    $grant=['media_id'=>$asset,'recipient_kind'=>'provider','recipient_id'=>$b->id,'permission'=>'assign'];
    $db->table('media_grants')->insert($grant);
    $shared=$service($b->id,$asset);
    $check($uses()===2,'explicit sharing');
    $gallery=['provider_id'=>$b->id,'media_id'=>$asset];
    $db->table('media_gallery_items')->insert($gallery);
    $check($uses()===3 && $db->table('published_gallery')->where('id',$asset)->exists(),'gallery reuse');
    $deny(fn()=>$db->table('media_gallery_items')->insert($gallery),'23505','duplicate placement');
    $db->table('media_grants')->where($grant)->delete();
    $check(!$db->table('published_gallery')->where('id',$asset)->exists(),'revoked gallery no longer published');
    $check($uses()===1 && $db->table('services')->where('id',$shared)->whereNull('image_media_id')->exists(),'revoke only dependent use');
    $db->table('services')->where('id',$s2)->update(['image_media_id'=>$second]);
    $check(!$uses() && $media->update(['deleted_at'=>now()])===1,'replace and soft delete unused media');
    $logo=$db->table('media')->where('purpose','branding')->whereNotNull('published_at')->firstOrFail();
    $a=$db->table('providers')->find($logo->provider_id);
    $second=$logo->id;
} finally {
    $db->rollBack();
}
$db=DB::connection('pgsql_tybuel');
if ($db->getConfig('host')!=='127.0.0.1' || $db->getConfig('database')!=='tybuel' || (int)$db->getConfig('port')!==5433) {
    throw new RuntimeException('Local runtime only');
}
$db->beginTransaction();
try {
    $check($db->selectOne("select current_user='tybuel_app' and not rolsuper and not rolbypassrls as ok from pg_roles where rolname=current_user")->ok,'restricted runtime');
    $check(!$db->table('media_usages')->exists(),'unscoped RLS');
    foreach (['current_organization_id'=>$a->organization_id,'media_provider'=>$a->id,'media_wide'=>'1'] as $k=>$v) {
        $db->selectOne('select set_config(?,?,true)',['app.'.$k,$v]);
    }
    $check($db->selectOne('select media_in_use(?) as used',[$second])->used,'runtime deletion guard');
    $check($db->table('media_usages')->where('media_id',$second)->count()===1,'runtime usage visibility');
    $owner = $db->table('provider_users')->where('provider_id',$a->id)->where('role','owner')->value('user_id');
    DB::setDefaultConnection('pgsql_tybuel');
    $actor = App\Models\User::findOrFail($owner);
    auth()->setUser($actor);
    request()->attributes->set('provider_id',$a->id);
    $service = app(App\Services\MediaService::class);
    $access = app(App\Services\MediaAuthorizationService::class);
    $probe = Illuminate\Http\UploadedFile::fake()->image('probe.png',12,12);
    $temp = sys_get_temp_dir().'/media-check-'.$uuid();
    $disk = Illuminate\Support\Facades\Storage::build(['driver'=>'local','root'=>$temp,'throw'=>true]);
    Illuminate\Support\Facades\Storage::set('local',$disk);
    try {
        $db->transaction(function () use ($service,$probe,$disk,$check,$access,$actor,$db,$a,$uuid) {
            $item = $service->upload($probe,['directory'=>'services']);
            $check($disk->exists($item->path),'upload writes managed bytes');
            $access->within($access->scope($actor),function () use ($item,$check,$service,$db,$a,$uuid,$actor) {
                $id = $uuid();
                $db->table('services')->insert(['id'=>$id,'name'=>"Probe $id",'provider_id'=>$a->id,'price'=>1,'duration'=>10]);
                $placements=app(App\Services\MediaPlacementService::class);
                $placements->replace($actor,'service',$id,$item->id);
                try {
                    $service->delete($item);
                    throw new RuntimeException('Expected usage conflict');
                } catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
                    $check($e->getResponse()->getStatusCode()===409 && count($e->getResponse()->getData()->usages)===1,'scoped deletion conflict');
                }
                $placements->replace($actor,'service',$id,null);
                $check($service->delete($item),'service soft deletion after unlink');
            });
            throw new RuntimeException('forced rollback');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage()!=='forced rollback') throw $e;
    }
    $check(!$disk->allFiles(),'rolled-back upload leaves no bytes');
    $failed = new class($disk) {
        public function __construct(private $storage) {}
        public function put($path,$bytes) { $this->storage->put($path,$bytes); return false; }
        public function exists($path) { return $this->storage->exists($path); }
        public function delete($path) { return $this->storage->delete($path); }
    };
    Illuminate\Support\Facades\Storage::set('local',$failed);
    try {
        $service->upload($probe,['directory'=>'services']);
        throw new RuntimeException('Expected failed storage');
    } catch (RuntimeException $e) {
        $check($e->getMessage()==='Image storage failed.' && !$disk->allFiles(),'partial storage failure compensated');
    }
    if (is_dir($temp.'/media')) rmdir($temp.'/media');
    rmdir($temp);

} finally {
    $db->rollBack();
}
