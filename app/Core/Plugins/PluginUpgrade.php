<?php

namespace App\Core\Plugins;

use App\Models\Plugin;
use App\Models\RecordValue;
use InvalidArgumentException;

final class PluginUpgrade
{
    public function apply(Plugin $plugin, PluginManifest $manifest): void
    {
        $steps = $manifest->upgrades;
        uksort($steps, static fn (string $a, string $b): int => version_compare($a, $b));
        $renames = [];

        foreach ($steps as $version => $step) {
            if (version_compare((string) $version, $plugin->version, '<=') || version_compare((string) $version, $manifest->version, '>')) {
                continue;
            }

            foreach ($step['settings'] ?? [] as $old => $new) {
                $renames[] = [$old, $new];
            }

            foreach ($step['record_values'] ?? [] as $old => $new) {
                $source = RecordValue::query()->forPlugin($plugin->slug)->where('key', $old);
                if (RecordValue::query()
                    ->forPlugin($plugin->slug)->where('key', $new)->whereIn('record_id', (clone $source)->select('record_id'))->exists()) {
                    throw new InvalidArgumentException('تغییر کلید داده‌های افزونه بدون از دست رفتن اطلاعات ممکن نیست.');
                }
                $source->update(['key' => $new]);
            }
        }

        foreach ($plugin->activations()->lockForUpdate()->lazyById() as $activation) {
            $settings = $activation->settings ?? [];
            foreach ($renames as [$old, $new]) {
                if (! array_key_exists($old, $settings)) {
                    continue;
                }
                if (array_key_exists($new, $settings)) {
                    throw new InvalidArgumentException('کلید جدید تنظیمات تکراری یا نامعتبر است.');
                }
                $settings[$new] = $settings[$old];
                unset($settings[$old]);
            }

            $settings += PluginSettings::defaults($manifest->settingsSchema);
            $grants = array_values(array_intersect($activation->permissions ?? [], $manifest->permissions));
            $activation->update([
                'settings' => $settings ?: null,
                'permissions' => $grants ?: null,
                'enabled' => $activation->enabled && ($plugin->isModule() || $manifest->allowsScope($activation->scope_type)),
            ]);
        }
    }
}
