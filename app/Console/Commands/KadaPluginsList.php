<?php

namespace App\Console\Commands;

use App\Models\Plugin;
use Illuminate\Console\Command;

class KadaPluginsList extends Command
{
    protected $signature = 'kada:plugins:list';

    protected $description = 'نمایش فهرست ماژول‌ها و افزونه‌های ثبت‌شده';

    public function handle(): int
    {
        $plugins = Plugin::query()->orderBy('slug')->get();

        if ($plugins->isEmpty()) {
            $this->info('هیچ ماژول یا افزونه‌ای ثبت نشده است.');

            return self::SUCCESS;
        }

        $this->table(
            ['Slug', 'Name', 'Type', 'Version', 'Status'],
            $plugins->map(fn (Plugin $plugin): array => [
                $plugin->slug,
                $plugin->name,
                $plugin->type->value,
                $plugin->version,
                $plugin->status,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
