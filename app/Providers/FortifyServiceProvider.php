<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Authentication is handled by the custom phone OTP flow.
    }

    public function boot(): void
    {
        Fortify::ignoreRoutes();

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input('phone', '')).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
