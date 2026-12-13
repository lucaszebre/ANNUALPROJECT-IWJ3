<?php

use App\Enums\JobQueue;
use App\Enums\VideoStatus;
use App\Jobs\TranscodeVideo;
use App\Jobs\TranscribeVideoChunk;
use App\Models\Video;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Jobs\FailingVideoJob;

it('gives every long job a timeout shorter than the retry_after of its connection', function () {
    $job = new TranscodeVideo(Video::factory()->make());

    expect($job->connection)->toBe('database_long')
        ->and($job->queue)->toBe(JobQueue::Transcoding->value)
        ->and($job->timeout)->toBeLessThan(config("queue.connections.{$job->connection}.retry_after"));
});

it('puts each named queue on a database connection', function (JobQueue $queue) {
    expect(config("queue.connections.{$queue->connection()}.driver"))->toBe('database');
})->with(JobQueue::cases());

it('only queues a job once its transaction commits', function () {
    $video = Video::factory()->create();

    DB::transaction(function () use ($video) {
        TranscodeVideo::dispatch($video);

        // Still inside the transaction: a worker must not be able to take the job yet.
        expect(DB::table('jobs')->count())->toBe(0);
    });

    expect(DB::table('jobs')->where('queue', 'transcoding')->count())->toBe(1);
});

it('retries a failing job, then stores it in failed_jobs and marks its video as failed', function () {
    FailingVideoJob::$attempts = 0;
    $video = Video::factory()->create(['status' => VideoStatus::Processing]);

    FailingVideoJob::dispatch($video);
    // The worker runs in the test process and stops after a job once it uses more than --memory
    // (128 MB by default): the whole suite reaches that, and the retry would never run.
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024]);

    expect(FailingVideoJob::$attempts)->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and($video->fresh()->status)->toBe(VideoStatus::Failed);
});

it('marks the video as failed when transcoding gives up', function () {
    $video = Video::factory()->create(['status' => VideoStatus::Processing]);

    (new TranscodeVideo($video))->failed(new RuntimeException('ffmpeg exited with code 1'));

    expect($video->fresh()->status)->toBe(VideoStatus::Failed);
});

it('leaves an already transcoded video alone when the job runs again', function () {
    $video = Video::factory()->ready()->create();

    (new TranscodeVideo($video))->handle();

    expect($video->fresh()->status)->toBe(VideoStatus::Ready);
});

it('drops the transcoding of a video deleted before the job starts', function () {
    $video = Video::factory()->create();
    TranscodeVideo::dispatch($video);
    $video->delete();

    Artisan::call('queue:work', ['connection' => 'database_long', '--queue' => 'transcoding', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024]);

    expect(DB::table('jobs')->where('queue', 'transcoding')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('drops the transcription chunk of a video deleted before the job starts', function () {
    $video = Video::factory()->ready()->create();

    TranscribeVideoChunk::dispatch($video, 0);
    $video->delete();

    Artisan::call('queue:work', [
        'connection' => 'database_long',
        '--queue' => 'transcription',
        '--stop-when-empty' => true,
        '--sleep' => 0,
        '--memory' => 1024,
    ]);

    expect(DB::table('jobs')->where('queue', 'transcription')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});
