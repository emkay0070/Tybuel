<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql_tybuel_admin';

    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        Schema::connection($this->connection)->table('plans', function (Blueprint $table) {
            if (!Schema::connection($this->connection)->hasColumn('plans', 'currency')) {
                $table->string('currency', 3)->default('UGX')->after('yearly_price');
            }
        });

        DB::connection($this->connection)
            ->table('plans')
            ->whereNull('currency')
            ->orWhere('currency', '')
            ->update(['currency' => 'UGX']);
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('plans', function (Blueprint $table) {
            if (Schema::connection($this->connection)->hasColumn('plans', 'currency')) {
                $table->dropColumn('currency');
            }
        });
    }
};
