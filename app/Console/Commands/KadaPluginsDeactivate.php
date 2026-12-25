<?php

namespace App\Console\Commands;

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use Illuminate\Console\Command;
use Throwable;

class KadaPluginsDeactivate extends Command
{
    protected $signature = 'kada:plugins:deactivate
        {slug : شناسه افزونه}
        {scope : محدوده فعال‌سازی}
        {scopeId? : شناسه محدوده برای scopeهای غیر global}';

    protected $description = 'غیرفعال‌سازی یک ماژول یا افزونه در یک محدوده';

    public function handle(PluginManager $manager): int
    {
        $scope = PluginScope::tryFrom((string) $this->argument('scope'));

        if (! $scope) {
            $this->error('محدوده نامعتبر است. مقادیر مجاز: '.implode(', ', array_column(PluginScope::cases(), 'value')));

            return self::FAILURE;
        }

        try {
            $manager->deactivate((string) $this->argument('slug'), $scope, $this->argument('scopeId'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('افزونه غیرفعال شد.');

        return self::SUCCESS;
    }
}
