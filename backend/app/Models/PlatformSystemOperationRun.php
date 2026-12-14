<?php

namespace App\Models;

use App\Support\TenantBootstrap;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PlatformSystemOperationRun — execution history for the registered system
 * operation registry (`config('platform.system_operations')`).
 *
 * A row with `status = running` is the durable in-flight marker used to
 * prevent duplicate or concurrent execution of the same operation.
 * `output` is sanitised before it is stored and is never raw shell output.
 */
class PlatformSystemOperationRun extends Model
{
    use HasUuids;

    public const STATUS_QUEUED   = 'queued';
    public const STATUS_RUNNING  = 'running';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED   = 'failed';
    public const STATUS_REFUSED  = 'refused';

    protected $fillable = [
        'operation_key',
        'operation_name',
        'risk',
        'environment',
        'actor_user_id',
        'actor_email',
        'status',
        'started_at',
        'completed_at',
        'exit_code',
        'output',
        'error',
        'reason',
    ];

    protected $casts = [
        'started_at'  => 'datetime',
        'completed_at' => 'datetime',
        'exit_code'   => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return TenantBootstrap::connectionName();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }
}
