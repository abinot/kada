<?php

namespace App\Models;

use App\Enums\PluginScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $plugin_id
 * @property PluginScope $scope_type
 * @property int|null $scope_id
 * @property string $scope_key
 * @property bool $enabled
 * @property array<string, mixed>|null $settings
 * @property array<int, string>|null $permissions
 */
class PluginActivation extends Model
{
    protected $fillable = [
        'plugin_id',
        'scope_type',
        'scope_id',
        'scope_key',
        'enabled',
        'settings',
        'permissions',
    ];

    protected $casts = [
        'scope_type' => PluginScope::class,
        'enabled' => 'boolean',
        'settings' => 'array',
        'permissions' => 'array',
    ];

    /** @return BelongsTo<Plugin, $this> */
    public function plugin(): BelongsTo
    {
        return $this->belongsTo(Plugin::class);
    }
}
