<?php

use App\Http\Middleware\SetTeamUrlDefaults;
use App\Services\ErrorMonitor;
use App\Services\ProjectRealtime;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->booted(static function (Application $app): void {
        $app->scoped(ProjectRealtime::class);
        ProjectRealtime::listen();
    })
    ->withSchedule(static function (Schedule $schedule): void {
        $schedule->command('kada:backups:prune')->hourly()->withoutOverlapping(30);
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SetTeamUrlDefaults::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportDuplicates();
        $exceptions->report(static function (Throwable $error): void {
            ErrorMonitor::report($error);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
