<?php

namespace App\Providers;

use App\Core\Plugins\PluginAutoloader;
use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginRegistry;
use App\Core\Plugins\RecordHistoryBridge;
use App\Models\RecordHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PluginAutoloader::class);
        $this->app->singleton(PluginRegistry::class);
        $this->app->singleton(PluginHooks::class);
        $this->app->scoped(RecordHistoryBridge::class);
        if (is_file(base_path('plugins/connector/config.php'))) {
            $this->mergeConfigFrom(base_path('plugins/connector/config.php'), 'kada');
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->make(PluginRegistry::class)->registerInstalledAutoloaders();
        $this->app->make(PluginRegistry::class)->loadPluginRoutes();
        RecordHistory::created(static function (RecordHistory $history): void {
            app(RecordHistoryBridge::class)->created($history);
        });
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
