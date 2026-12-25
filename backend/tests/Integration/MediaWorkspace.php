<?php
// Run from backend with php tests/Integration/MediaWorkspace.php. Local rollback only.
use Illuminate\Support\Facades\{DB,Storage,Auth};
use Illuminate\Http\{Request,UploadedFile};
require dirname(__DIR__,2).'/vendor/autoload.php';
$app=require dirname(__DIR__,2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!$app->environment('local'))throw new RuntimeException('wrong environment');
foreach(['pgsql_tybuel_admin',config('database.default'),'pgsql_tybuel'] as $n){
$d=Illuminate\Support\Facades\DB::connection($n);
if($d->getConfig('host')!=='127.0.0.1'||$d->getConfig('database')!=='tybuel'||(int)$d->getConfig('port')!==5433)exit("wrong target $n");
$r=$d->selectOne("select current_user as role,current_database() as db,inet_server_port() as port,rolsuper,rolbypassrls from pg_roles where rolname=current_user");
if($r->db!=='tybuel'||$r->port!==5433||$r->role!==($n==='pgsql_tybuel_admin'?'tybuel_admin':'tybuel_app'))exit('wrong role');
if($n==='pgsql_tybuel_admin')$a=$d;else $p=$d;
}
function out($v){echo json_encode($v,JSON_UNESCAPED_SLASHES)."\n";}
$biz=$a->table('providers')->where('slug','test-salon-02')->first();
$uid=$a->table('provider_users')->where('provider_id',$biz->id)->where('role','owner')->value('user_id');
DB::setDefaultConnection('pgsql_tybuel');
$u=App\Models\User::findOrFail($uid);
$prior=$u->profile_media_id;
$p->beginTransaction();
$temp=sys_get_temp_dir().'/photo-check-'.Illuminate\Support\Str::uuid();
$disk=Storage::build(['driver'=>'local','root'=>$temp,'throw'=>true]);
Storage::set('local',$disk);

$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
$check=function($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";};
$probe=function($actor) use ($app,$kernel,$biz,$check){
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $token=$actor->createToken('media-ui-probe',['read'],now()->addMinutes(3))->plainTextToken;
    return function ($method,$url,$data=[],$file=null,$expected=200) use ($actor,$kernel,$token,$biz,$check){
        Auth::forgetGuards();
        $headers=['HTTP_ACCEPT'=>'application/json','HTTP_AUTHORIZATION'=>'Bearer '.$token];
        if($actor instanceof App\Models\User){
            $headers['HTTP_X_PROVIDER_ID']=$biz->id;
            $headers['HTTP_X_ORGANIZATION_ID']=$biz->organization_id;
        }
        $req=Request::create('/api/v1/'.$url,$method,$data,[],$file?['file'=>$file]:[],$headers);
        $response=$kernel->handle($req);
        $body=json_decode($response->getContent(),true);
        if($response->getStatusCode()!==$expected)throw new RuntimeException($method.' '.$url.' '.$response->getStatusCode().' '.substr($body['message']??'',0,190));
        return $body;
    };
};
try{
    $get=$probe($u);
    $asset=$get('POST','media/upload',['directory'=>'uploads'],UploadedFile::fake()->image('test.png',32,32),201);
    $id=$asset['id'];$path="media/$id";
    $get('GET',$path.'/file');
    $get('PATCH',$path,['alt_text'=>'Probe item'],null,204);
    $check($get('GET','media/choices?library=1&q=Probe%20item&asset='.$id)['total']===1,'search renamed asset');
    $check($get('GET','media/choices?target=cover&entity='.$biz->id.'&asset='.$id)['total']===0,'private excluded');
    $get('PUT',$path.'/publication',['publish'=>true]);
    foreach(['cover','logo'] as $target){
        $check($get('GET',"media/choices?target=$target&entity=$biz->id&asset=$id")['total']===1,"eligible $target");
        $get('PUT',"media/placements/$target/$biz->id",['media_id'=>$id],null,204);
    }
    $get('POST','gallery',['media_id'=>$id],null,201);
    $check(count($get('GET',$path)['usages'])===3,'three uses of one image');
    $get('DELETE',$path,[],null,409);
    $get('DELETE','gallery/'.$id,[],null,204);
    foreach(['cover','logo'] as $target)$get('PUT',"media/placements/$target/$biz->id",['media_id'=>null,'expected'=>$id],null,204);
    $get('DELETE',$path,[],null,204);
    $check(true,'409 and independent unlink before deletion');
    $get('POST','me/profile-photo',[],UploadedFile::fake()->image('avatar.png',12,12));
    $check(!empty($get('GET','me')['profile_photo']['url']),'profile reload');
    $specialist=App\Models\SpecialistAccount::where('is_active',true)->whereNotNull('specialist_id')->firstOrFail();
    $get=$probe($specialist);
    $asset=$get('POST','media/upload',['directory'=>'uploads'],UploadedFile::fake()->image('portrait.png',32,32),201);
    $id=$asset['id'];
    $get('PUT',"media/$id/publication",['publish'=>true]);
    foreach(['portrait','portfolio'] as $target)$get('PUT',"specialist-portal/media/$target",['ids'=>[$id]],null,204);
    $check(count($get('GET',"media/$id")['usages'])===2,'professional portrait and portfolio');
    $get=$probe(App\Models\PortalAccount::whereNotNull('customer_id')->firstOrFail());
    $asset=$get('POST','media/upload',['directory'=>'uploads'],UploadedFile::fake()->image('private.png',32,32),201);
    $id=$asset['id'];
    $get('GET',"media/$id/file");
    $get('PUT',"media/$id/publication",['publish'=>true],null,403);
    $check(!$get('GET',"media/$id")['url'],'private customer access and consent');
}finally{
    $p->rollBack();
    $check(!$disk->allFiles(),'temporary storage empty');
    if(is_dir($temp.'/media'))rmdir($temp.'/media');
    rmdir($temp);
}
