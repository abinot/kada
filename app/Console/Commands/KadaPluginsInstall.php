<?php

namespace App\Console\Commands;

use App\Core\Plugins\PluginInstaller;
use Illuminate\Console\Command;
use Throwable;

class KadaPluginsInstall extends Command
{
    protected $signature = 'kada:plugins:install {file : مسیر فایل ZIP افزونه}';

    protected $description = 'نصب افزونه اختیاری از فایل ZIP';

    public function handle(PluginInstaller $installer): int
    {
        try {
            $plugin = $installer->install((string) $this->argument('file'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("افزونه [{$plugin->slug}] نسخه [{$plugin->version}] نصب شد. برای استفاده، آن را فعال کنید.");

        return self::SUCCESS;
    }
}
