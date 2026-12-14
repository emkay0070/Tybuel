<?php

namespace App\Services;

use App\Models\PlatformAdminAuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\TenantBootstrap;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * PlatformSettingsService — supported platform-level configuration only.
 *
 * Three clearly separated surfaces:
 *  - `editable`        allowlisted application settings (exhaustive config map)
 *  - `environment`     read-only configuration reported for diagnosis
 *  - `operational`     live status probes
 *  - `server_access`   configuration that exists but requires server access —
 *                      reported by NAME only, never by value.
 *
 * There is no generic environment editor, no database credential, no
 * application encryption key and no gateway secret is ever read or returned.
 * Commercial policy, pricing and trial duration are not editable here.
 */
class PlatformSettingsService
{
    public function __construct(private PlatformAuthorizationService $auth) {}

    /**
     * @return array<string, mixed>
     */
    public function show(): array
    {
        $definitions = config('platform.settings.editable', []);

        $stored = PlatformSetting::query()->get()->keyBy('key');

        $editable = [];
        foreach ($definitions as $key => $definition) {
            $setting = $stored->get($key);

            $editable[] = [
                'key'         => $key,
                'label'       => (string) ($definition['label'] ?? $key),
                'type'        => (string) ($definition['type'] ?? 'string'),
                'description' => (string) ($definition['description'] ?? ''),
                'max'         => $definition['max'] ?? null,
                'value'       => $setting ? $setting->scalarValue() : $this->defaultFor((string) ($definition['type'] ?? 'string')),
                'default'     => $this->defaultFor((string) ($definition['type'] ?? 'string')),
                'updated_at'  => $setting?->updated_at?->toIso8601String(),
            ];
        }

        return [
            'editable'         => $editable,
            'environment'      => $this->environment(),
            'operational'      => $this->operationalStatus(),
            'server_access'    => [
                'note'  => 'These values exist in the server environment. They are never read, displayed or editable from this workspace.',
                'keys'  => config('platform.settings.server_access_required', []),
            ],
            'read_only_notes'  => [
                'Application settings listed as editable are stored in platform_settings and are audited on every change.',
                'Environment configuration and operational status are read-only.',
                'Anything listed under server access requires a server operator; there is no environment editor here.',
                'Commercial policy, pricing and trial duration are not configurable from this workspace.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(array $data, User $actor): array
    {
        if (!$this->auth->canManagePlatformSettings($actor)) {
            abort(403, 'Forbidden: insufficient permission to change platform settings.');
        }

        $definitions = config('platform.settings.editable', []);
        $key = (string) ($data['key'] ?? '');

        if ($key === '' || !isset($definitions[$key])) {
            throw ValidationException::withMessages([
                'key' => ['Unknown setting. Only allowlisted application settings can be changed.'],
            ]);
        }

        $definition = $definitions[$key];
        $type = (string) ($definition['type'] ?? 'string');
        $raw = $data['value'] ?? null;

        $value = $this->coerce($key, $type, $definition, $raw);

        $existing = PlatformSetting::query()->where('key', $key)->first();
        $previous = $existing ? $existing->scalarValue() : $this->defaultFor($type);

        if ($existing) {
            $existing->update([
                'value'      => json_encode($value),
                'updated_by' => $actor->id,
            ]);
        } else {
            PlatformSetting::create([
                'key'        => $key,
                'value'      => json_encode($value),
                'updated_by' => $actor->id,
            ]);
        }

        PlatformAdminAuditLog::create([
            'actor_user_id'   => $actor->id,
            'actor_email'     => $actor->email,
            'action'          => PlatformAdminAuditLog::ACTION_SETTINGS_UPDATED,
            'subject_domain'  => PlatformAdminAuditLog::DOMAIN_SETTINGS,
            'subject_type'    => 'platform_setting',
            'subject_id'      => null,
            'subject_label'   => $key,
            'previous_values' => ['value' => $previous],
            'new_values'      => ['value' => $value],
            'reason'          => trim((string) ($data['reason'] ?? '')) ?: null,
        ]);

        return [
            'data' => [
                'key'        => $key,
                'value'      => $value,
                'updated_at' => now()->toIso8601String(),
            ],
            'message' => 'Setting updated.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function environment(): array
    {
        $db = config('database.default');

        return [
            ['key' => 'application_environment', 'label' => 'Application environment', 'value' => app()->environment(), 'editable' => false],
            ['key' => 'php_version', 'label' => 'PHP version', 'value' => PHP_VERSION, 'editable' => false],
            ['key' => 'laravel_version', 'label' => 'Laravel version', 'value' => app()->version(), 'editable' => false],
            ['key' => 'timezone', 'label' => 'Timezone', 'value' => config('app.timezone'), 'editable' => false],
            ['key' => 'database_driver', 'label' => 'Database driver', 'value' => config("database.connections.{$db}.driver"), 'editable' => false],
            ['key' => 'database_host', 'label' => 'Database host', 'value' => config("database.connections.{$db}.host"), 'editable' => false],
            ['key' => 'database_port', 'label' => 'Database port', 'value' => config("database.connections.{$db}.port"), 'editable' => false],
            ['key' => 'database_name', 'label' => 'Database name', 'value' => config("database.connections.{$db}.database"), 'editable' => false],
            ['key' => 'cache_driver', 'label' => 'Cache driver', 'value' => config('cache.default'), 'editable' => false],
            ['key' => 'session_driver', 'label' => 'Session driver', 'value' => config('session.driver'), 'editable' => false],
            ['key' => 'queue_driver', 'label' => 'Queue connection', 'value' => config('queue.default'), 'editable' => false],
            ['key' => 'mail_mailer', 'label' => 'Mail mailer', 'value' => config('mail.default'), 'editable' => false],
            ['key' => 'seeder_production_block', 'label' => 'Seeder/operation execution blocked in production', 'value' => (bool) config('platform.disable_seeders_in_production', true), 'editable' => false],
            ['key' => 'platform_owner_bootstrap', 'label' => 'Platform Owner bootstrap configured', 'value' => count(config('platform.roles.platform_owner', []) ?: []) > 0, 'editable' => false],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function operationalStatus(): array
    {
        return [
            $this->probe('database', 'Database connectivity', function () {
                DB::connection(TenantBootstrap::connectionName())->selectOne('select 1 as ok');

                return 'reachable';
            }),
            $this->probe('cache', 'Cache store', function () {
                Cache::put('platform-settings-health', 1, 5);
                $ok = Cache::get('platform-settings-health') === 1;
                Cache::forget('platform-settings-health');

                return $ok ? 'reachable' : 'unreachable';
            }),
            $this->probe('storage', 'Storage disk', function () {
                $path = storage_path('framework/testing');
                $writable = is_writable(dirname($path)) || is_writable($path);

                return $writable ? 'writable' : 'not writable';
            }),
            $this->probe('queue', 'Queue', function () {
                Queue::size();

                return config('queue.default') . ' connected';
            }),
            $this->probe('migrations', 'Migrations', function () {
                $migrator = app('migrator');
                $ran = $migrator->getRepository()->getRan();
                $files = $migrator->getMigrationFiles($migrator->paths());
                $pending = array_diff(array_keys($files), $ran);

                return count($pending) === 0
                    ? 'up to date'
                    : count($pending) . ' pending';
            }),
            $this->probe('system_operations', 'System operations', function () {
                $enabled = config('platform.disable_seeders_in_production', true) && app()->environment('production')
                    ? 'blocked in production'
                    : 'available';

                return $enabled;
            }),
        ];
    }

    /**
     * @param  \Closure(): mixed  $callback
     * @return array<string, mixed>
     */
    private function probe(string $key, string $label, \Closure $callback): array
    {
        try {
            $value = $callback();

            return ['key' => $key, 'label' => $label, 'status' => 'ok', 'detail' => (string) $value];
        } catch (\Throwable $e) {
            return ['key' => $key, 'label' => $label, 'status' => 'error', 'detail' => 'Unavailable'];
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function coerce(string $key, string $type, array $definition, mixed $raw): mixed
    {
        if ($type === 'boolean') {
            if (!is_bool($raw)) {
                throw ValidationException::withMessages([$key => ["{$key} must be true or false."]]);
            }

            return $raw;
        }

        if ($type === 'email') {
            $value = is_string($raw) ? trim($raw) : '';
            if ($value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([$key => ["{$key} must be a valid email address."]]);
            }

            return $value;
        }

        $value = is_scalar($raw) ? trim((string) $raw) : '';
        $max = (int) ($definition['max'] ?? 300);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $max) {
            throw ValidationException::withMessages([$key => ["{$key} must be {$max} characters or fewer."]]);
        }

        return $value;
    }

    private function defaultFor(string $type): mixed
    {
        return match ($type) {
            'boolean' => true,
            'email'   => null,
            default   => null,
        };
    }
}
