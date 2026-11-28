<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rentflow:schedule:run')->dailyAt('00:10')->timezone('Asia/Manila')->withoutOverlapping();
Schedule::command('rentflow:landlords:update-inactivity')->dailyAt('00:05')->timezone('Asia/Manila')->withoutOverlapping();
Schedule::command('rentflow:trash:purge')->dailyAt('00:20')->timezone('Asia/Manila')->withoutOverlapping();
