<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ithildin:backup')->dailyAt('03:00');
Schedule::command('ithildin:duplicate-check')->dailyAt('03:30');
Schedule::command('ithildin:discover')->dailyAt('04:00');
