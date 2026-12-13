<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$backup = Schedule::command('backup:database')->daily();
$archive = Schedule::command('issues:archive-done')->hourly();
$recurring = Schedule::command('issues:spawn-recurring')->hourly();
$docs = Schedule::command('docs:sync')->dailyAt('03:00');
$azure = Schedule::command('azure:sync')->everyFiveMinutes()->withoutOverlapping();
$autoStart = Schedule::command('agents:start-ready')->everyFiveMinutes()->withoutOverlapping();
$pullRequests = Schedule::command('pull-requests:watch')->everyFiveMinutes()->withoutOverlapping();
$pollPullRequests = Schedule::command('pull-requests:poll')->everyFiveMinutes()->withoutOverlapping();
$overview = Schedule::command('overview:daily')->dailyAt('07:00')->timezone('Europe/Amsterdam');

if (($adminEmail = config('tracker.admin_email')) !== null) {
    $backup->emailOutputOnFailure($adminEmail);
    $archive->emailOutputOnFailure($adminEmail);
    $recurring->emailOutputOnFailure($adminEmail);
    $docs->emailOutputOnFailure($adminEmail);
    $azure->emailOutputOnFailure($adminEmail);
    $autoStart->emailOutputOnFailure($adminEmail);
    $overview->emailOutputOnFailure($adminEmail);
    $pullRequests->emailOutputOnFailure($adminEmail);
    $pollPullRequests->emailOutputOnFailure($adminEmail);
}
