<?php

use App\Jobs\Middleware\InOrganization;
use App\Jobs\TranscribeVideo;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use App\Models\Video;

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
        ->toBeGreaterThan($job->timeout);
});
