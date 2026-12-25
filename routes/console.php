<?php

use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::command('kada:reminders:process')->everyMinute()->onOneServer()->withoutOverlapping(10);
Schedule::command('kada:framework:reminders')->everyMinute()->onOneServer()->withoutOverlapping(10);

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');
