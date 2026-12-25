<?php

namespace App\Models;

use App\Enums\PluginType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property PluginType $type
 * @property string $version
 * @property string $status
 * @property string|null $path
 * @property array<string, mixed> $manifest
 * @property CarbonInterface|null $installed_at
 */
class Plugin extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'type',
        'version',
        'status',
        'path',
        'manifest',
        'installed_at',
    ];

    protected $casts = [
        'type' => PluginType::class,
        'manifest' => 'array',
        'installed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (Plugin $plugin): void {
            if ($plugin->isModule()) {
                throw new InvalidArgumentException("Module [{$plugin->slug}] is mandatory and cannot be deleted.");
            }
        });
    }

    /** @return HasMany<PluginActivation, $this> */
    public function activations(): HasMany
    {
        return $this->hasMany(PluginActivation::class);
    }

    public function isModule(): bool
    {
        return $this->type === PluginType::Module;
    }
}
