<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Durable one-time trial consumption for global Specialist identities,
 * plus one-live-subscription enforcement and Specialist-scoped RLS on
 * `specialist_trials` and `specialist_subscriptions`.
 */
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
        Schema::connection($this->connection)->create('specialist_trials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('specialist_id');
            $table->uuid('plan_id')->nullable();
            $table->uuid('specialist_subscription_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('trial_ends_at');
            $table->timestamps();

            // One lifetime trial per global Specialist identity.
            $table->unique('specialist_id', 'specialist_trials_specialist_id_unique');

            $table->foreign('specialist_id')->references('id')->on('specialists')->onDelete('cascade');
            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('set null');
            $table->foreign('specialist_subscription_id')
                ->references('id')
                ->on('specialist_subscriptions')
                ->onDelete('set null');
            $table->index('specialist_subscription_id');
        });

        $conn = DB::connection($this->connection);

        // Enforce at most one live (active / trialing / past_due) subscription per Specialist.
        $conn->statement("
            CREATE UNIQUE INDEX specialist_subscriptions_one_live_per_specialist
            ON specialist_subscriptions (specialist_id)
            WHERE status IN ('active', 'trialing', 'past_due')
        ");

        $selfId = "NULLIF(current_setting('app.current_specialist_id', true), '')::uuid";

        foreach (['specialist_trials', 'specialist_subscriptions'] as $table) {
            $conn->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            $conn->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            $conn->statement("
                CREATE POLICY {$table}_specialist_self_isolation
                ON {$table}
                FOR ALL
                TO PUBLIC
                USING (specialist_id = {$selfId})
                WITH CHECK (specialist_id = {$selfId})
            ");
        }
    }

    public function down(): void
    {
        $conn = DB::connection($this->connection);
        $conn->statement('DROP INDEX IF EXISTS specialist_subscriptions_one_live_per_specialist');
        Schema::connection($this->connection)->dropIfExists('specialist_trials');
    }
};
