<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('aurora:complete-bookings')->everyTenMinutes();
Schedule::command('bookings:dispatch-pending-emails --limit=100 --max-attempts=3')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
