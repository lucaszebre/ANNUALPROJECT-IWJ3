<?php

use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeVideo;
use App\Jobs\TranscribeVideoChunk;
use App\Models\Video;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3');
    Queue::fake();

    $this->video = Video::factory()->ready()->create([
        'source_path' => 'organizations/org/videos/abc/source.mp4',
        'language' => 'fr',
        'duration_seconds' => 601,
    ]);
    Storage::disk('s3')->put($this->video->source_path, 'source-bytes');
});

it('splits long audio into two-minute chunks and dispatches one job per chunk', function () {
    $this->video->transcriptSegments()->create([
        'organization_id' => $this->video->organization_id,
        'start_ms' => 1000,
        'end_ms' => 2000,
        'text' => 'Ancienne transcription',
        'search_config' => $this->video->language->searchConfig(),
    ]);

    Process::fake(function ($process) {
        $command = $process->command;

        if ($command[0] === 'ffprobe') {
            return Process::result(json_encode(['streams' => [['index' => 0]]]));
        }

        $output = end($command);
        if (in_array('-segment_time', $command, true)) {
            $count = (int) ceil(601 / config('videos.transcription_chunk_seconds'));
            for ($index = 0; $index < $count; $index++) {
                File::put(str_replace('%05d', str_pad((string) $index, 5, '0', STR_PAD_LEFT), $output), "chunk-{$index}");
            }
        } else {
            File::put($output, 'wav');
        }

        return Process::result();
    });

    (new TranscribeVideo($this->video))->handle();

    expect(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(6)
        ->and(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->orderBy('chunk_index')->pluck('start_ms')->all())
        ->toBe([0, 120000, 240000, 360000, 480000, 600000]);

    Process::assertRan(fn ($process) => $process->command[0] === 'ffprobe'
        && in_array('-protocol_whitelist', $process->command, true)
        && in_array('file', $process->command, true));
    Process::assertRan(fn ($process) => $process->command[0] === 'ffmpeg'
        && in_array('-protocol_whitelist', $process->command, true)
        && in_array('file', $process->command, true));

    Queue::assertPushed(TranscribeVideoChunk::class, 6);
    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Processing)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(0);
});

it('cleans uploaded audio chunks when a later chunk upload fails', function () {
    Process::fake(function ($process) {
        if ($process->command[0] === 'ffprobe') {
            return Process::result(json_encode(['streams' => [['index' => 0]]]));
        }

        $pattern = end($process->command);
        File::put(str_replace('%05d', '00000', $pattern), 'first chunk');
        File::put(str_replace('%05d', '00001', $pattern), 'second chunk');

        return Process::result();
    });

    $source = fopen('php://temp', 'w+b');
    fwrite($source, 'source-bytes');
    rewind($source);

    $disk = Mockery::mock();
    $disk->shouldReceive('readStream')->once()->with($this->video->source_path)->andReturn($source);
    $disk->shouldReceive('writeStream')->twice()->andReturn(true, false);
    $disk->shouldReceive('delete')->twice()->andReturn(true);
    Storage::shouldReceive('disk')->times(4)->with('s3')->andReturn($disk);

    expect(fn () => (new TranscribeVideo($this->video))->handle())
        ->toThrow(RuntimeException::class, 'Unable to store transcription chunk');

    expect(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(0);
});

it('keeps chunk timestamps absolute and publishes WebVTT only after every chunk succeeds', function () {
    $this->video->update(['transcript_status' => TranscriptStatus::Processing]);
    Log::spy();
    $paths = [];
    foreach ([0, 1] as $index) {
        $path = "organizations/org/videos/abc/transcription/{$this->video->id}/chunk_".str_pad((string) $index, 5, '0', STR_PAD_LEFT).'.wav';
        Storage::disk('s3')->put($path, 'audio');
        $paths[] = $path;

        DB::table('video_transcription_chunks')->insert([
            'video_id' => $this->video->id,
            'chunk_index' => $index,
            'start_ms' => $index * 120000,
            'storage_path' => $path,
            'status' => 'pending',
            'segments' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    Process::fake(function ($process) {
        $command = $process->command;
        $jsonBase = $command[array_search('-of', $command, true) + 1];
        File::put($jsonBase.'.json', json_encode([
            'transcription' => [[
                'offsets' => ['from' => 1250, 'to' => 3000],
                'text' => 'Phrase <du> morceau & suite',
            ]],
        ]));

        return Process::result();
    });

    (new TranscribeVideoChunk($this->video, 0))->handle();

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Processing)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(0)
        ->and(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->where('chunk_index', 0)->value('segments'))
        ->not->toBeNull();
    Storage::disk('s3')->assertMissing($this->video->subtitlesPath());

    (new TranscribeVideoChunk($this->video, 1))->handle();

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Ready)
        ->and($this->video->fresh()->transcriptSegments()->orderBy('start_ms')->pluck('start_ms')->all())
        ->toBe([1250, 121250]);

    $vtt = Storage::disk('s3')->get($this->video->subtitlesPath());
    expect($vtt)->toContain('00:00:01.250 --> 00:00:03.000')
        ->toContain('00:02:01.250 --> 00:02:03.000')
        ->toContain('Phrase &lt;du&gt; morceau &amp; suite');

    expect(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(0);
    foreach ($paths as $path) {
        Storage::disk('s3')->assertMissing($path);
    }

    Log::shouldHaveReceived('info')->with('video transcription completed', Mockery::on(
        fn (array $context) => $context['video_id'] === $this->video->id
            && isset($context['video_seconds'], $context['transcription_seconds'], $context['ratio']),
    ))->once();
});

it('retries finalization when a ready chunk could not publish the WebVTT', function () {
    $this->video->update(['transcript_status' => TranscriptStatus::Processing]);
    $path = "organizations/org/videos/abc/transcription/{$this->video->id}/chunk.wav";
    Storage::disk('s3')->put($path, 'audio');
    DB::table('video_transcription_chunks')->insert([
        'video_id' => $this->video->id,
        'chunk_index' => 0,
        'start_ms' => 0,
        'storage_path' => $path,
        'status' => 'ready',
        'segments' => json_encode([
            ['start_ms' => 1000, 'end_ms' => 2000, 'text' => 'Segment final'],
        ], JSON_THROW_ON_ERROR),
        'created_at' => now()->subMinute(),
        'updated_at' => now(),
    ]);

    $disk = Mockery::mock();
    $disk->shouldReceive('put')->twice()->andReturn(false, true);
    $disk->shouldReceive('delete')->once()->with($path)->andReturn(true);
    Storage::shouldReceive('disk')->times(3)->with('s3')->andReturn($disk);
    Process::fake();

    $job = new TranscribeVideoChunk($this->video, 0);

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, "Unable to store subtitles for video {$this->video->id}.");
    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Processing)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(0);

    $job->handle();

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Ready)
        ->and($this->video->fresh()->transcriptSegments()->pluck('text')->all())->toBe(['Segment final']);
    Process::assertNothingRan();
});

it('retries an individual chunk after a Whisper process failure', function () {
    $path = "organizations/org/videos/abc/transcription/{$this->video->id}/chunk.wav";
    Storage::disk('s3')->put($path, 'audio');
    DB::table('video_transcription_chunks')->insert([
        'video_id' => $this->video->id,
        'chunk_index' => 0,
        'start_ms' => 0,
        'storage_path' => $path,
        'status' => 'pending',
        'segments' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $attempt = 0;
    Process::fake(function ($process) use (&$attempt) {
        $attempt++;

        if ($attempt === 1) {
            return Process::result('', 'Temporary Whisper failure', 1);
        }

        $command = $process->command;
        $jsonBase = $command[array_search('-of', $command, true) + 1];
        File::put($jsonBase.'.json', json_encode([
            'transcription' => [[
                'offsets' => ['from' => 0, 'to' => 1000],
                'text' => 'Réussi après une nouvelle tentative',
            ]],
        ]));

        return Process::result();
    });

    expect(fn () => (new TranscribeVideoChunk($this->video, 0))->handle())
        ->toThrow(ProcessFailedException::class);

    (new TranscribeVideoChunk($this->video, 0))->handle();

    expect($attempt)->toBe(2)
        ->and($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Ready)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(1);
});

it('marks the transcript failed after a chunk exhausts its retries', function () {
    $path = "organizations/org/videos/abc/transcription/{$this->video->id}/chunk.wav";
    Storage::disk('s3')->put($path, 'audio');
    DB::table('video_transcription_chunks')->insert([
        'video_id' => $this->video->id,
        'chunk_index' => 0,
        'start_ms' => 0,
        'storage_path' => $path,
        'status' => 'pending',
        'segments' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (new TranscribeVideoChunk($this->video, 0))->failed(new RuntimeException('Whisper failed'));

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Failed)
        ->and(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(0)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(0);
    Storage::disk('s3')->assertMissing($path);
});

it('does not persist any transcript segments when one chunk ultimately fails', function () {
    foreach ([0, 1] as $index) {
        DB::table('video_transcription_chunks')->insert([
            'video_id' => $this->video->id,
            'chunk_index' => $index,
            'start_ms' => $index * 120000,
            'storage_path' => "organizations/org/videos/abc/chunk_{$index}.wav",
            'status' => 'pending',
            'segments' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    DB::table('video_transcription_chunks')->where('video_id', $this->video->id)
        ->where('chunk_index', 0)
        ->update(['status' => 'ready', 'segments' => json_encode([
            ['start_ms' => 1000, 'end_ms' => 2000, 'text' => 'Morceau terminé'],
        ])]);

    (new TranscribeVideoChunk($this->video, 1))->failed(new RuntimeException('Whisper failed'));

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Failed)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(0)
        ->and(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(0);
});

it('uses two-minute internal chunks without imposing a maximum video duration', function () {
    expect(config('videos.transcription_chunk_seconds'))->toBe(120)
        ->and(config('videos'))->not->toHaveKey('max_transcription_duration_seconds');
});
