<?php

namespace App\Models;

use App\Support\TenantBootstrap;
use Illuminate\Database\Eloquent\Model;

/**
 * PlatformSetting — an allowlisted platform-level application setting.
 *
 * Only keys present in `config('platform.settings.editable')` are ever
 * written. Environment configuration, secrets and commercial policy are not
 * stored here and are never editable through the workspace.
 */
class PlatformSetting extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'updated_by'];

    /**
     * `value` holds a single JSON scalar (string / boolean / number), so it is
     * encoded and decoded explicitly rather than cast to an array.
     */
    protected $casts = [];

    /**
     * @return mixed
     */
    public function scalarValue(): mixed
    {
        if ($this->value === null) {
            return null;
        }

        $decoded = json_decode((string) $this->value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->value;
    }

    public function getConnectionName(): ?string
    {
        return TenantBootstrap::connectionName();
    }

    public function updater(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
