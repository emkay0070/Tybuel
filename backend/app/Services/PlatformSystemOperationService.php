<?php

namespace App\Services;

use App\Models\PlatformAdminAuditLog;
use App\Models\PlatformSetting;
use App\Models\PlatformSystemOperationRun;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PlatformSystemOperationService — the controlled registry of explicitly
 * approved system operations.
 *
 * Only keys defined in `config('platform.system_operations')` exist. Callers
 * never supply a seeder class, an Artisan command, a PHP snippet or SQL: the
 * execution target is resolved server-side from the registry, so an arbitrary
 * operation cannot be reached even by a fully privileged administrator.
 *
 * Additional guards: non-production environment allowlist, master enable
 * switch, explicit confirmation, a cache lock plus a durable in-flight row to
 * prevent duplicate/concurrent execution, sanitised output, and a full audit
 * trail of actor / operation / environment / start / completion / outcome.
 */
class PlatformSystemOperationService
{
    private const OUTPUT_LIMIT = 4000;

    public function __construct(private PlatformAuthorizationService $auth) {}

    /**
     * The approved registry as seen by the caller, including availability.
     *
     * @return array<string, mixed>
     */
    public function registry(User $actor): array
    {
        $operations = [];
        foreach (config('platform.system_operations', []) as $key => $operation) {
            $operations[] = $this->describe((string) $key, $operation, $actor);
        }

        usort($operations, fn (array $a, array $b) => [$a['risk'], $a['name']] <=> [$b['risk'], $b['name']]);

        return [
            'items' => $operations,
            'meta'  => [
                'total'                => count($operations),
                'environment'          => app()->environment(),
                'execution_enabled'    => $this->executionEnabled(),
                'production_blocked'   => $this->auth->isSeederExecutionDisabledInCurrentEnvironment(),
            ],
        ];
    }

    /**
     * Execute a single registered operation.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function execute(string $key, array $data, User $actor): array
    {
        $operation = config("platform.system_operations.{$key}");

        if (!is_array($operation)) {
            abort(404, 'Unknown system operation. Only explicitly registered operations can be executed.');
        }

        // Environment first: no registered operation may run in production.
        $environments = (array) ($operation['environments'] ?? []);
        if (!in_array(app()->environment(), $environments, true)) {
            abort(403, "This operation is not permitted in the '" . app()->environment() . "' environment.");
        }

        if (!$this->executionEnabled()) {
            abort(403, 'System operations are disabled for this platform.');
        }

        $permission = (string) ($operation['permission'] ?? 'system_operations_execute');
        if (!$this->auth->canPerform($actor, $permission)) {
            abort(403, 'Forbidden: you are not authorised to execute this system operation.');
        }

        // Explicit confirmation must name the operation being executed.
        $confirmation = trim((string) ($data['confirmation'] ?? ''));
        if ($confirmation !== $key) {
            throw ValidationException::withMessages([
                'confirmation' => ["Type the operation key '{$key}' exactly to confirm execution."],
            ]);
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required to execute a system operation.'],
            ]);
        }

        // Cross-process lock, then a durable in-flight row.
        $lock = Cache::lock('system-operation:' . $key, 30);

        if (!$lock->get()) {
            abort(409, 'This operation is already running. Concurrent execution is blocked.');
        }

        try {
            $alreadyRunning = PlatformSystemOperationRun::query()
                ->where('operation_key', $key)
                ->where('status', PlatformSystemOperationRun::STATUS_RUNNING)
                ->exists();

            if ($alreadyRunning) {
                abort(409, 'This operation is already running. Concurrent execution is blocked.');
            }

            $run = PlatformSystemOperationRun::create([
                'operation_key'  => $key,
                'operation_name' => (string) ($operation['name'] ?? $key),
                'risk'           => (string) ($operation['risk'] ?? 'low'),
                'environment'    => app()->environment(),
                'actor_user_id'  => $actor->id,
                'actor_email'    => $actor->email,
                'status'         => PlatformSystemOperationRun::STATUS_RUNNING,
                'started_at'     => now(),
                'reason'         => $reason,
            ]);

            $this->audit(
                PlatformAdminAuditLog::ACTION_SYSTEM_OP_AUTHORIZED,
                $actor,
                $key,
                ['status' => 'authorized'],
                ['environment' => app()->environment(), 'risk' => $run->risk],
                $reason
            );

            try {
                [$exitCode, $output] = $this->dispatch($operation);
                $succeeded = $exitCode === 0;

                $run->update([
                    'status'       => $succeeded
                        ? PlatformSystemOperationRun::STATUS_SUCCEEDED
                        : PlatformSystemOperationRun::STATUS_FAILED,
                    'completed_at' => now(),
                    'exit_code'    => $exitCode,
                    'output'       => $this->sanitize($output),
                    'error'        => $succeeded ? null : 'Operation exited with a non-zero status.',
                ]);
            } catch (\Throwable $e) {
                $run->update([
                    'status'       => PlatformSystemOperationRun::STATUS_FAILED,
                    'completed_at' => now(),
                    'error'        => $this->sanitize($e->getMessage()),
                ]);

                $exitCode = 1;
                $succeeded = false;
            }

            $this->audit(
                PlatformAdminAuditLog::ACTION_SYSTEM_OP_COMPLETED,
                $actor,
                $key,
                ['status' => PlatformSystemOperationRun::STATUS_RUNNING],
                [
                    'status'       => $run->status,
                    'started_at'   => $run->started_at?->toIso8601String(),
                    'completed_at' => $run->completed_at?->toIso8601String(),
                    'environment'  => $run->environment,
                    'exit_code'    => $run->exit_code,
                ],
                $reason
            );

            return [
                'data' => $this->presentRun($run->fresh()),
                'message' => $succeeded
                    ? 'System operation completed.'
                    : 'System operation failed. See the recorded output.',
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Execution history for the registered registry.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function history(array $filters): array
    {
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $query = PlatformSystemOperationRun::query()->orderByDesc('started_at');

        $key = (string) ($filters['operation'] ?? '');
        if ($key !== '') {
            $query->where('operation_key', $key);
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '') {
            $query->where('status', $status);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . strtolower($search) . '%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw('lower(actor_email) like ?', [$term])
                    ->orWhereRaw('lower(operation_name) like ?', [$term])
                    ->orWhereRaw('lower(coalesce(reason, \'\')) like ?', [$term]);
            });
        }

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get();

        return [
            'items' => $rows->map(fn (PlatformSystemOperationRun $run) => $this->presentRun($run))->values()->all(),
            'meta'  => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $total,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function describe(string $key, array $operation, User $actor): array
    {
        $environments = (array) ($operation['environments'] ?? []);
        $permission = (string) ($operation['permission'] ?? 'system_operations_execute');
        $allowedHere = in_array(app()->environment(), $environments, true);
        $enabled = $this->executionEnabled();
        $canExecute = $this->auth->canPerform($actor, $permission);

        $running = PlatformSystemOperationRun::query()
            ->where('operation_key', $key)
            ->where('status', PlatformSystemOperationRun::STATUS_RUNNING)
            ->exists();

        $lastRun = PlatformSystemOperationRun::query()
            ->where('operation_key', $key)
            ->orderByDesc('started_at')
            ->first();

        $status = 'available';
        if (!$allowedHere) {
            $status = 'blocked_environment';
        } elseif (!$enabled) {
            $status = 'blocked_disabled';
        } elseif (!$canExecute) {
            $status = 'blocked_permission';
        } elseif ($running) {
            $status = 'running';
        }

        return [
            'key'                => $key,
            'name'               => (string) ($operation['name'] ?? $key),
            'description'        => (string) ($operation['description'] ?? ''),
            'purpose'            => (string) ($operation['purpose'] ?? ''),
            'risk'               => (string) ($operation['risk'] ?? 'low'),
            'type'               => (string) ($operation['type'] ?? 'seeder'),
            'required_permission' => $permission,
            'execution_status'   => $status,
            'running'            => $running,
            'can_execute'        => $canExecute && $allowedHere && $enabled && !$running,
            'environments'       => $environments,
            'environment'        => app()->environment(),
            'allowed_here'       => $allowedHere,
            'execution_count'    => PlatformSystemOperationRun::query()->where('operation_key', $key)->count(),
            'last_run'           => $lastRun ? $this->presentRun($lastRun) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array{0: int, 1: string}
     */
    private function dispatch(array $operation): array
    {
        $type = (string) ($operation['type'] ?? 'seeder');
        $target = (string) ($operation['target'] ?? '');

        if ($target === '') {
            throw new \RuntimeException('The registered operation has no execution target.');
        }

        if ($type === 'seeder') {
            $exitCode = Artisan::call('db:seed', ['--class' => $target, '--force' => true]);

            return [(int) $exitCode, Artisan::output()];
        }

        if ($type === 'artisan') {
            // Only a fixed, registry-defined command name reaches this branch.
            $exitCode = Artisan::call($target);

            return [(int) $exitCode, Artisan::output()];
        }

        throw new \RuntimeException('Unsupported operation type.');
    }

    /**
     * Strip terminal control sequences and absolute filesystem paths, then
     * bound the stored output. No secrets are expected in seeder output and
     * none are deliberately recorded.
     */
    private function sanitize(string $output): string
    {
        $output = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $output) ?? '';
        $output = str_replace(base_path(), '…', $output);
        $output = str_replace(storage_path(), '…', $output);
        $output = preg_replace('/[ \t]+/', ' ', $output) ?? '';
        $output = trim($output);

        if (mb_strlen($output) > self::OUTPUT_LIMIT) {
            $output = mb_substr($output, 0, self::OUTPUT_LIMIT) . ' … [truncated]';
        }

        return $output;
    }

    private function executionEnabled(): bool
    {
        if ($this->auth->isSeederExecutionDisabledInCurrentEnvironment()) {
            return false;
        }

        $setting = PlatformSetting::query()->where('key', 'system_operations_enabled')->first();
        if ($setting === null) {
            return true;
        }

        return (bool) ($setting->value ?? true);
    }

    /**
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $action, User $actor, string $key, array $previous, array $new, string $reason): void
    {
        PlatformAdminAuditLog::create([
            'actor_user_id'  => $actor->id,
            'actor_email'    => $actor->email,
            'action'         => $action,
            'subject_domain' => PlatformAdminAuditLog::DOMAIN_SYSTEM_OPERATION,
            'subject_type'   => 'system_operation',
            'subject_id'     => null,
            'subject_label'  => $key,
            'previous_values'=> $previous,
            'new_values'     => $new,
            'reason'         => $reason,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRun(PlatformSystemOperationRun $run): array
    {
        return [
            'id'             => (string) $run->id,
            'operation_key'  => $run->operation_key,
            'operation_name' => $run->operation_name,
            'risk'           => $run->risk,
            'environment'    => $run->environment,
            'actor_id'       => $run->actor_user_id ? (string) $run->actor_user_id : null,
            'actor_email'    => $run->actor_email,
            'status'         => $run->status,
            'started_at'     => $run->started_at?->toIso8601String(),
            'completed_at'   => $run->completed_at?->toIso8601String(),
            'duration_ms'    => ($run->started_at && $run->completed_at)
                ? (int) $run->started_at->diffInMilliseconds($run->completed_at)
                : null,
            'exit_code'      => $run->exit_code,
            'output'         => $run->output,
            'error'          => $run->error,
            'reason'         => $run->reason,
        ];
    }
}
