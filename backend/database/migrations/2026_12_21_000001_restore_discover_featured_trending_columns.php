<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restores the discover columns that commit e53c160 accidentally deleted
 * (2026_08_01_225023_add_featured_and_trending_to_salons_services_specialists.php).
 *
 * DiscoverController orders by trending_score and filters on is_featured, so
 * these columns are required for /discover/featured and /discover/trending.
 * Guarded with hasColumn so it is safe on databases that already have them.
 */
return new class extends Migration
{
    /**
     * DDL runs as tybuel_admin (BYPASSRLS, table owner) — tybuel_app is
     * least-privilege and cannot ALTER providers/services/specialists.
     */
    protected $connection = 'pgsql_tybuel_admin';

    public function up(): void
    {
        foreach (['providers', 'services', 'specialists'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'is_featured')) {
                    $table->boolean('is_featured')->default(false);
                }
                if (!Schema::hasColumn($tableName, 'trending_score')) {
                    $table->decimal('trending_score', 10, 2)->default(0);
                }
                if (!Schema::hasColumn($tableName, 'view_count')) {
                    $table->integer('view_count')->default(0);
                }
            });

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (Schema::hasColumn($tableName, 'is_featured') && !Schema::hasIndex($tableName, ['is_featured'])) {
                    $table->index('is_featured');
                }
                if (Schema::hasColumn($tableName, 'trending_score') && !Schema::hasIndex($tableName, ['trending_score'])) {
                    $table->index('trending_score');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['providers', 'services', 'specialists'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                foreach (['is_featured', 'trending_score', 'view_count'] as $column) {
                    if (Schema::hasColumn($tableName, $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
