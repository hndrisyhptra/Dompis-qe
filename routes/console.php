<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('aiss:sync-google-sheet')
    ->cron('0 9-19/2 * * *')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(30);
