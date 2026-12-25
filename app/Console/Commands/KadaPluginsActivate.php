<?php

namespace App\Console\Commands;

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use Illuminate\Console\Command;
use Throwable;

class KadaPluginsActivate extends Command
{
    protected $signature = 'kada:plugins:activate
        {slug : شناسه افزونه}
        {scope : محدوده فعال‌سازی}
        {scopeId? : شناسه محدوده برای scopeهای غیر global}
        {--permission=* : مجوزهای اعطا شده به این فعال‌سازی}';

    protected $description = 'فعال‌سازی یک ماژول یا افزونه در یک محدوده';

    public function handle(PluginManager $manager): int
    {
        $scope = PluginScope::tryFrom((string) $this->argument('scope'));

        if (! $scope) {
            $this->error('محدوده نامعتبر است. مقادیر مجاز: '.implode(', ', array_column(PluginScope::cases(), 'value')));

            return self::FAILURE;
        }

        $permissions = array_values(array_filter(
            (array) $this->option('permission'),
            fn (mixed $permission): bool => is_string($permission) && $permission !== '',
        ));

        try {
            $activation = $manager->activate(
                (string) $this->argument('slug'),
                $scope,
                $this->argument('scopeId'),
                [],
                $permissions,
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("افزونه [{$activation->plugin->slug}] در محدوده [{$activation->scope_key}] فعال شد.");

        return self::SUCCESS;
    }
}
