<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReviewMediaPrivacy extends Command
{
    protected $signature = 'media:privacy {--asset=} {--quarantine : Relocate one reviewed public file} {--sha256=}';
    protected $description = 'Report unresolved and restricted media. Default is read-only.';

    public function handle(): int
    {
        $db = DB::connection('pgsql_tybuel_admin');
        $id = $this->option('asset');
        $write = $this->option('quarantine');
        if (($id && !Str::isUuid($id)) || ($write && (!$id || !$this->option('sha256')))) {
            $this->error('Quarantine requires one reviewed asset UUID and its SHA-256.');
            return self::FAILURE;
        }
        $rows = $db->table('media')->when($id,fn($q)=>$q->where('id',$id))->orderBy('id')->get();
        foreach ($rows as $row) {
            $public = $row->disk==='public';
            $risk = !$row->published_at || $row->deleted_at || $row->visibility!=='public' || $row->owner_kind==='unresolved';
            $digest = '-';
            if (in_array($row->disk,['local','public'],true) && $this->safePath($row->path)) {
                $file = Storage::disk($row->disk)->path($row->path);
                if (is_file($file)) {
                    $digest = hash_file('sha256',$file);
                }
            }
            $this->line(implode(' ',[$row->id,$row->owner_kind,$row->purpose,$row->disk,
                $public && $risk ? 'REVIEW_PUBLIC' : 'INSPECTED',$digest]));
        }
        if (!$write) {
            return self::SUCCESS;
        }
        if (!$this->confirm('Quarantine only this approved asset?')) {
            return self::FAILURE;
        }

        $moved = false;
        try {
            $db->transaction(function () use ($db,$id,&$source,&$dest,&$moved) {
                $row = $db->table('media')->where('id',$id)->lockForUpdate()->firstOrFail();
                if (!$this->safePath($row->path) || $row->disk!=='public' || $row->published_at
                    || $db->table('media')->where('path',$row->path)->count()!==1) {
                    throw new \RuntimeException('Only unique, unpublished public paths are eligible.');
                }
                $source = Storage::disk('public')->path($row->path);
                $dest = Storage::disk('local')->path($row->path);
                if (!is_file($source) || is_link($source) || file_exists($dest)
                    || !hash_equals($this->option('sha256'),hash_file('sha256',$source))) {
                    throw new \RuntimeException('Review fingerprint or destination changed.');
                }
                Storage::disk('local')->makeDirectory(dirname($row->path));
                if (!rename($source,$dest)) {
                    throw new \RuntimeException('Quarantine move failed.');
                }
                $moved = true;
                if (!hash_equals($this->option('sha256'),hash_file('sha256',$dest))
                    || $db->table('media')->where('id',$id)->update(['disk'=>'local','visibility'=>'private'])!==1) {
                    throw new \RuntimeException('Quarantine verification failed.');
                }
            });
        } catch (\Throwable $e) {
            if ($moved && !file_exists($source) && !rename($dest,$source)) {
                $this->error('Manual recovery required from the same path on the private disk.');
            }
            throw $e;
        }
        return self::SUCCESS;
    }

    private function safePath(string $path): bool
    {
        return !str_contains($path,'..') && preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_.-]+)+\.[a-zA-Z0-9]+$~D',$path)===1;
    }
}
