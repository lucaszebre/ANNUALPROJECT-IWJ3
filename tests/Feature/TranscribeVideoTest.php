<?php

use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeVideo;
use App\Models\TranscriptSegment;
use App\Models\Video;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3');
    Queue::fake();

    $this->video = Video::factory()->ready()->create([
        'source_path' => 'organizations/org/videos/abc/source.mp4',
        'language' => 'fr',
    ]);
    Storage::disk('s3')->put($this->video->source_path, 'source-bytes');
});

it('extracts audio, transcribes it and stores segments and WebVTT', function () {
    Process::fake(function ($process) {
        $command = $process->command;

        if ($command[0] === 'ffprobe') {
            return Process::result(json_encode(['streams' => [['index' => 0]]]));
        }

        if ($command[0] === 'ffmpeg') {
            File::put(end($command), 'wav');

            return Process::result();
        }

        $jsonBase = $command[array_search('-of', $command, true) + 1];
        File::put($jsonBase.'.json', json_encode([
            'transcription' => [
                [
                    'offsets' => ['from' => 1250, 'to' => 3000],
                    'text' => 'Première phrase',
                ],
                [
                    'timestamps' => ['from' => '00:00:03,500', 'to' => '00:00:05,000'],
                    'text' => 'Deuxième phrase',
                ],
            ],
        ]));

        return Process::result();
    });

    (new TranscribeVideo($this->video))->handle();

    $video = $this->video->fresh();
    expect($video->transcript_status)->toBe(TranscriptStatus::Ready)
        ->and($video->transcriptSegments()->count())->toBe(2);

    expect($video->transcriptSegments()->pluck('text')->all())
        ->toBe(['Première phrase', 'Deuxième phrase']);

    Storage::disk('s3')->assertExists($video->subtitlesPath());
    expect(Storage::disk('s3')->get($video->subtitlesPath()))
        ->toContain('00:00:01.250 --> 00:00:03.000')
        ->toContain('Première phrase');
});

it('marks silent videos ready with an empty WebVTT file', function () {
    Process::fake(fn ($process) => $process->command[0] === 'ffprobe'
        ? Process::result(json_encode(['streams' => []]))
        : Process::result());

    (new TranscribeVideo($this->video))->handle();

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Ready)
        ->and(TranscriptSegment::where('video_id', $this->video->id)->count())->toBe(0);
    Storage::disk('s3')->assertExists($this->video->subtitlesPath());
});

it('does not mark a silent video ready when storing its WebVTT fails', function () {
    Process::fake(fn () => Process::result(json_encode(['streams' => []])));

    $source = fopen('php://temp', 'w+b');
    fwrite($source, 'source-bytes');
    rewind($source);

    $disk = Mockery::mock();
    $disk->shouldReceive('readStream')->once()->with($this->video->source_path)->andReturn($source);
    $disk->shouldReceive('put')
        ->once()
        ->with($this->video->subtitlesPath(), "WEBVTT\n\n", ['ContentType' => 'text/vtt'])
        ->andReturn(false);
    Storage::shouldReceive('disk')->twice()->with('s3')->andReturn($disk);

    expect(fn () => (new TranscribeVideo($this->video))->handle())
        ->toThrow(RuntimeException::class, "Unable to store subtitles for video {$this->video->id}.");

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Processing);
});

it('leaves an already transcribed video alone', function () {
    $video = Video::factory()->ready()->create(['transcript_status' => TranscriptStatus::Ready]);
    Process::fake();

    (new TranscribeVideo($video))->handle();

    Process::assertNothingRan();
});

it('marks the video failed when transcription gives up', function () {
    (new TranscribeVideo($this->video))->failed(new RuntimeException('Whisper failed'));

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Failed);
});
