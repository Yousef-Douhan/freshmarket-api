<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// نسخة احتياطية كل ليلة 2:30 بتوقيت المحل. تحتاج cron على الخادم:
//   * * * * * cd /path/to/freshmarket-api && php artisan schedule:run >> /dev/null 2>&1
Illuminate\Support\Facades\Schedule::command('freshmarket:backup')
    ->dailyAt('02:30')
    ->timezone('Asia/Hebron')
    ->withoutOverlapping();
