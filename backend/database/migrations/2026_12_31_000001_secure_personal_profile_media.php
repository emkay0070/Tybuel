<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    public function up(): void
    {
        DB::connection($this->connection)->table('media')
            ->where('owner_kind', 'user')
            ->where('purpose', 'profile')
            ->where(function ($query) {
                $query->where('visibility', '<>', 'private')->orWhereNotNull('published_at');
            })
            ->update(['visibility' => 'private', 'published_at' => null]);
    }

    public function down(): void
    {
        throw new LogicException('Personal profile media must remain private.');
    }
};
