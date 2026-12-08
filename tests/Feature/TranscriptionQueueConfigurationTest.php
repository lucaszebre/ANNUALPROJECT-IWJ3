<?php

use App\Jobs\Middleware\InOrganization;
use App\Jobs\TranscribeVideo;
use App\Models\Video;
use Illuminate\Queue\Middleware\WithoutOverlapping;

it('runs transcription on its dedicated long queue inside the video organisation', function () {
    $video = Video::factory()->ready()->create();
    $job = new TranscribeVideo($video);

    expect($job->connection)->toBe('database_long')
        ->and($job->queue)->toBe('transcription')
        ->and($job->middleware())->toHaveCount(2)
        ->and($job->middleware()[0])->toBeInstanceOf(InOrganization::class)
        ->and($job->middleware()[1])->toBeInstanceOf(WithoutOverlapping::class);
});

it('keeps the long queue retry window above the transcription job timeout', function () {
    $video = Video::factory()->ready()->create();
    $job = new TranscribeVideo($video);

    expect(config('queue.connections.database_long.retry_after'))
        ->toBeGreaterThan($job->timeout)
        ->and(config('videos.max_transcription_duration_seconds'))->toBe(300)
        ->and(config('videos.whisper_threads'))->toBe(2);
});
