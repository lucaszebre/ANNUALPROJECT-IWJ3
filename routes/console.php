<?php

use App\Models\PlaybackEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Deletes old playback events (config videos.playback_events_retention_days), at night.
Schedule::command('model:prune', ['--model' => [PlaybackEvent::class]])
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();

// Submissions no sandbox worker finished in time become errors (config sandbox.stale_after_minutes).
Schedule::command('submissions:expire-stale')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Drop-off curves of the videos watched since the last run (#37). Cheap when nothing changed.
Schedule::command('analytics:aggregate-retention')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Uploads never claimed by a video (#40, #127): they would otherwise stay on the storage forever.
Schedule::command('videos:delete-unclaimed-uploads')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();
