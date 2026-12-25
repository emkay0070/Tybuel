<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class InspectMediaLifecycle extends Command
{
    protected $signature = 'media:inspect-usage';
    protected $description = 'Report storage and placement inconsistencies without deleting anything';

    public function handle(): int
    {
        $admin = DB::connection('pgsql_tybuel_admin');
        foreach (['local','public'] as $disk) {
            $storage = Storage::disk($disk);
            $rows = $admin->table('media as m')->where('disk',$disk)
                ->select('m.id','path','deleted_at','owner_kind')
                ->selectRaw('(select count(*) from media_usages where media_id=m.id) as uses')
                ->orderBy('m.id')->get();
            $paths = $rows->countBy('path');
            foreach ($rows as $row) {
                if (!$storage->exists($row->path)) {
                    $this->warn("Missing bytes $row->id");
                }
                if ($paths[$row->path]>1) {
                    $this->warn("Shared path $row->id");
                }
                if ($row->uses && ($row->deleted_at || $row->owner_kind==='unresolved')) {
                    $this->error("Invalid placement $row->id");
                } elseif (!$row->uses) {
                    $state = $row->deleted_at ? 'Retained after deletion' : 'Unassigned';
                    $this->line("$state $row->id");
                }
            }
            foreach ($storage->allFiles($disk==='local'?'media':'') as $file) {
                if (!$paths->has($file) && preg_match('/\.(png|jpe?g|webp|gif)$/i',$file)) {
                    $this->warn("Unregistered image candidate $disk/$file");
                }
            }
        }
        return self::SUCCESS;
    }
}
