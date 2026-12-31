<?php

namespace App\Services;

use App\Models\Media;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MediaService
{
    private const FORMATS = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/gif'=>'gif', 'image/webp'=>'webp'];
    private const PURPOSES = [
        'providers/logos'=>'branding','providers/covers'=>'branding','brand/backgrounds'=>'branding',
        'brand-experience'=>'branding','staff/photos'=>'staff','specialists/photos'=>'portrait',
        'profile-photos'=>'profile','services'=>'service','gallery'=>'gallery','timeline'=>'timeline',
        'uploads'=>'image','portfolio'=>'portfolio',
    ];

    public function __construct(private MediaAuthorizationService $authorization) {}

    public function upload(UploadedFile $file, array $options = []): Media
    {
        if (isset($options['disk']) || isset($options['path']) || isset($options['owner_kind'])) {
            throw ValidationException::withMessages(['file'=>'Storage is server managed.']);
        }
        $purpose = self::PURPOSES[$options['directory'] ?? 'uploads'] ?? null;
        if (!$purpose || !$file->isValid() || !$file->getSize() || $file->getSize() > 10485760) {
            throw ValidationException::withMessages(['file'=>'Invalid upload or image larger than 10 MB.']);
        }
        $mime = $file->getMimeType();
        $dimensions = @getimagesize($file->getRealPath());
        $extension = strtolower($file->getClientOriginalExtension());
        if (!isset(self::FORMATS[$mime]) || !$dimensions || $dimensions['mime'] !== $mime
            || ($extension === 'jpeg' ? 'jpg' : $extension) !== self::FORMATS[$mime]
            || $dimensions[0]*$dimensions[1] > 20000000) {
            throw ValidationException::withMessages(['file'=>'Expected a JPEG, PNG, GIF or WebP image.']);
        }
        $bytes = file_get_contents($file->getRealPath());
        if (!@imagecreatefromstring($bytes)) {
            throw ValidationException::withMessages(['file'=>'Unable to decode image.']);
        }

        $actor = auth()->user();
        $personalProfile = !empty($options['personal_profile']);
        unset($options['personal_profile']);
        if ($personalProfile) {
            abort_unless($actor instanceof \App\Models\User && $purpose==='profile' && empty($options['attachable']), 403);
            $scope = $this->authorization->personalScope($actor);
        } else {
            $scope = $this->authorization->scope($actor,$options['provider_id'] ?? null,$options['location_id'] ?? null);
        }
        $kind = $scope['owner_kind'];
        $target = $options['attachable'] ?? null;
        if ($target) {
            abort_unless($this->authorization->canUploadFor($actor,$target),403);
        }
        abort_if($purpose==='timeline' && (!$target instanceof \App\Models\CustomerTimeline || $kind!=='customer'),403);
        abort_if($kind==='customer' && !in_array($purpose,['timeline','image'],true),403);
        abort_if($kind==='user' && $purpose!=='profile',403);
        abort_if($kind==='specialist' && !in_array($purpose,['portrait','portfolio','service','image'],true),403);
        abort_if($kind==='organization' && !$scope['wide'] && !in_array($purpose,['gallery','image'],true),403);
        if ($purpose==='portrait' && $kind==='organization') {
            // Onboarding creates the global identity before registering the portrait.
            $new = $options['new_specialist'] ?? null;
            abort_unless($new instanceof \App\Models\Specialist && $new->wasRecentlyCreated && $scope['wide'],403);
            $scope = ['owner_kind'=>'specialist','specialist_id'=>$new->id];
        }
        $publish = $kind!=='customer' && in_array($purpose,['branding','staff','portrait','profile','service','portfolio'],true)
            && ($options['visibility'] ?? 'public') === 'public';
        $id = (string) Str::uuid();
        $filename = $id.'.'.self::FORMATS[$mime];
        $path = 'media/'.$filename;
        return $this->authorization->within($scope, function () use ($scope,$actor,$target,$purpose,$id,$filename,$path,$publish,$options,$bytes,$mime,$dimensions) {
            $media = new Media();
            unset($scope['wide']);
            $media->forceFill($scope + [
                'id'=>$id,'purpose'=>$purpose,'disk'=>'local','path'=>$path,'filename'=>$filename,
                'mime_type'=>$mime,'size'=>strlen($bytes),'width'=>$dimensions[0],'height'=>$dimensions[1],
                'uploader_type'=>get_class($actor),'uploader_id'=>$actor->getKey(),
                'uploaded_by'=>$actor instanceof \App\Models\User ? $actor->id : null,
                'attachable_type'=>$target ? get_class($target) : null,'attachable_id'=>$target?->getKey(),
                'alt_text'=>$options['alt_text'] ?? null,'metadata'=>$options['metadata'] ?? [],
                'visibility'=>$publish ? 'public' : (($options['visibility'] ?? '')==='authenticated' && $scope['owner_kind']!=='customer' ? 'authenticated' : 'private'),
                'published_at'=>$publish ? now() : null,
            ]);
            $media->saveOrFail();
            $disk = Storage::disk('local');
            DB::connection()->afterRollBack(static function () use ($disk,$path) {
                try {
                    if ($disk->exists($path) && !$disk->delete($path)) {
                        throw new \RuntimeException('Unable to remove rolled-back media.');
                    }
                } catch (\Throwable $error) {
                    logger()->error('Media storage reconciliation required', ['path'=>$path,'exception'=>$error]);
                }
            });
            if (!Storage::disk('local')->put($path,$bytes)) {
                throw new \RuntimeException('Image storage failed.');
            }
            return $media;
        });
    }

    public function uploadFromBase64(string $base64Data, array $options = []): Media
    {
        if (strlen($base64Data)>13981100 || !preg_match('~^data:image/(jpeg|jpg|png|gif|webp);base64,~D',$base64Data,$match)) {
            throw ValidationException::withMessages(['data'=>'Invalid image data.']);
        }
        $encoded = substr($base64Data,strlen($match[0]));
        $bytes = base64_decode($encoded,true);
        if (!$bytes || base64_encode($bytes)!==$encoded) {
            throw ValidationException::withMessages(['data'=>'Invalid Base64 encoding.']);
        }
        $tmp = tmpfile();
        try {
            fwrite($tmp,$bytes);
            return $this->upload(new UploadedFile(stream_get_meta_data($tmp)['uri'],'image.'.$match[1],null,null,true),$options);
        } finally {
            fclose($tmp);
        }
    }

    public function delete(Media $media): bool
    {
        abort_unless($this->authorization->canDelete($media,auth()->user()),403);
        return DB::transaction(function () use ($media) {
            $locked = Media::whereKey($media->id)->lockForUpdate()->firstOrFail();
            if (DB::selectOne('select media_in_use(?) as used',[$locked->id])->used) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'code'=>'media_in_use','message'=>'Unlink existing usages before deleting this asset.',
                    'usages'=>DB::table('media_usages')->where('media_id',$locked->id)
                        ->get(['consumer','consumer_id','slot']),
                ],409));
            }
            abort_if($locked->disk==='public',409,'Historical file requires privacy reconciliation.');
            DB::table('media_grants')->where('media_id',$locked->id)->delete();
            return $locked->delete();
        });
    }
}
