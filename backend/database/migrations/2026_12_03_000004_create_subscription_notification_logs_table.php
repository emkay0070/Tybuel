<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Durable, per-Organization idempotency ledger for subscription/trial lifecycle
 * notifications.
 *
 * Why this exists
 * ───────────────
 * The trial lifecycle (started / expiring reminders / expired) is driven by
 * scheduled sweeps that must be safe to run repeatedly and concurrently. Email
 * delivery is already durable and retryable through `notification_jobs`, but
 * that table has no uniqueness guarantee, so a repeated or concurrent sweep
 * could enqueue the same reminder more than once.
 *
 * This table records *what has already been queued* for an Organization, keyed
 * by recipient and notification stage:
 *
 *   UNIQUE(organization_id, notification_type, recipient)
 *
 * It is written in the same transaction as the NotificationJob it guards, so
 * the "queue once" decision is atomic. It is deliberately NOT the delivery
 * record — delivery success/failure/retry stays on `notification_jobs`
 * (sent_at / status / attempts). A row here means "already queued", never
 * "delivered".
 *
 *   • subscription_id nullable — set NULL if the Subscription is deleted so the
 *                                idempotency marker outlives the subscription.
 *   • notification_job_id nullable — cleared if the job is pruned; the marker
 *                                itself must never be lost.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Connection: DDL must run as the postgres superuser (tybuel_app cannot create
 * tables). Run migrations via:
 *   php artisan migrate --database=pgsql_tybuel_admin
 * tybuel_app still receives DML rights through the database's ALTER DEFAULT
 * PRIVILEGES and connects as the runtime role afterwards.
 * ─────────────────────────────────────────────────────────────────────────────
 */
return new class extends Migration
{
    /**
     * Admin (superuser) connection for DDL. Never run this as tybuel_app.
     */
    protected $connection = 'pgsql_tybuel_admin';

    /**
     * Outside tests this privileged DDL runs as the superuser admin connection.
     * The test suite provisions its own database and already connects as an
     * RLS-bypassing superuser, so the table is created in the test database.
     */
    public function __construct()
    {
        if (app()->environment('testing')) {
            $this->connection = DB::getDefaultConnection();
        }
    }

    public function up(): void
    {
        Schema::connection($this->connection)->create('subscription_notification_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('subscription_id')->nullable();
            $table->string('notification_type');
            $table->string('recipient');
            $table->uuid('notification_job_id')->nullable();
            $table->timestamps();

            // At most one queued notification per Organization, stage and recipient.
            $table->unique(
                ['organization_id', 'notification_type', 'recipient'],
                'subscription_notification_logs_unique'
            );

            $table->index(['organization_id', 'notification_type']);

            // Historical references only — never block deletion of the
            // Organization, subscription or job. Nulling the references retains
            // the idempotency record.
            $table->foreign('organization_id')->references('id')->on('organizations')->onDelete('cascade');
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->onDelete('set null');
            $table->foreign('notification_job_id')->references('id')->on('notification_jobs')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('subscription_notification_logs');
    }
};
