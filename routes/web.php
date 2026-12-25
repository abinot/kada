<?php

use App\Http\Controllers\Auth\OtpAuthController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Models\Team;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('login', [OtpAuthController::class, 'showLogin'])->name('login');
Route::post('login', [OtpAuthController::class, 'requestLoginOtp'])->name('login.store');
Route::get('register', [OtpAuthController::class, 'showRegister'])->name('register');
Route::post('register', [OtpAuthController::class, 'requestRegisterOtp'])->name('register.store');
Route::get('otp/verify', [OtpAuthController::class, 'showVerify'])->name('otp.verify');
Route::post('otp/verify', [OtpAuthController::class, 'verifyOtp'])->name('otp.verify.submit');
Route::post('otp/resend', [OtpAuthController::class, 'resend'])->name('otp.resend');
Route::get('welcome', [OtpAuthController::class, 'showWelcome'])->middleware('auth')->name('welcome.onboarding');
Route::post('welcome', [OtpAuthController::class, 'completeWelcome'])->middleware('auth')->name('welcome.onboarding.save');
Route::post('logout', [OtpAuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'verified', EnsureTeamMembership::class])->group(function () {
    $teamFromParameter = static function (?string $currentTeam = null): ?Team {
        return filled($currentTeam)
            ? Team::query()->where('uuid', $currentTeam)->firstOrFail()
            : null;
    };

    // The optional-parameter route stays first so route('khoneh') resolves to
    // /khoneh and route('khoneh', ['current_team' => $uuid]) resolves to
    // /{uuid}/khoneh. Laravel's compiled regex cannot match an optional
    // parameter before a static segment, so an explicit static route handles
    // GET /khoneh with a distinct name (route caching requires unique names).
    Route::get('{current_team?}/khoneh', function (?string $currentTeam = null) use ($teamFromParameter) {
        return view('khoneh', ['team' => $teamFromParameter($currentTeam)]);
    })->name('khoneh');
    Route::get('khoneh', fn () => view('khoneh', ['team' => null]))->name('khoneh.dashboard');
});

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->group(function () {

        Route::livewire('b/no', 'pages::projects.create')->name('projects.create');
        Route::livewire('b/{project}', 'pages::projects.show')->name('projects.show');
        Route::livewire('b/{project}/v', 'pages::projects.edit')->name('projects.edit');

        Route::livewire('b/{project}/y', 'pages::projects.records.index')->name('projects.records.index');
        Route::livewire('b/{project}/y/no', 'pages::projects.records.create')->name('projects.records.create');
        Route::livewire('b/{project}/y/daron-rizy', 'pages::projects.records.import')->name('projects.records.import');
        Route::livewire('b/{project}/y/{record}/v', 'pages::projects.records.edit')->name('projects.records.edit');
        Route::livewire('b/{project}/y/{record}', 'pages::projects.records.show')->name('projects.records.show');
    });

require __DIR__.'/settings.php';
require __DIR__.'/records.php';
require __DIR__.'/notifications.php';
require __DIR__.'/operations.php';
