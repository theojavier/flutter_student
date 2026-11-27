<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('exams:update-statuses')->monthlyOn(1, '00:00');
Schedule::command('exams:cleanup-inactive-students')->everyMinute();
Schedule::command('exams:update-cheat-stats')->daily();
