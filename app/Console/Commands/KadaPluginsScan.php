<?php

namespace App\Console\Commands;

use App\Core\Plugins\PluginManager;
use Illuminate\Console\Command;
use Throwable;

class KadaPluginsScan extends Command
{
    protected $signature = 'kada:plugins:scan';

    protected $description = 'کشف و ثبت ماژول‌ها و افزونه‌ها از روی فایل plugin.json';

    public function handle(PluginManager $manager): int
    {
        try {
            $manifests = $manager->sync();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(count($manifests).' مورد ثبت شد.');

        foreach ($manifests as $manifest) {
            $this->line(" - {$manifest->id} ({$manifest->type->value}) v{$manifest->version}");
        }

        return self::SUCCESS;
    }
}
