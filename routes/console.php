<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('vulnfeed:refresh')->dailyAt('03:17')->withoutOverlapping();
Schedule::command('sites:ping')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sites:whois')->dailyAt('04:05')->withoutOverlapping();
Schedule::command('credits:reset')->hourly()->withoutOverlapping();
Schedule::call(function () {
    // Backups stuck pending/running >15 min died with the queue worker.
    \App\Models\SiteBackup::whereIn('status', ['pending', 'running'])
        ->where('created_at', '<', now()->subMinutes(15))
        ->update(['status' => 'failed', 'error' => 'Timed out — the job did not complete.']);
})->everyFiveMinutes();
