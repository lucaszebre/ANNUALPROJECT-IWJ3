<?php

use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeVideo;
use App\Jobs\TranscribeVideoChunk;
use App\Models\Video;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Support\Facades\DB;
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
        'duration_seconds' => 601,
    ]);
    Storage::disk('s3')->put($this->video->source_path, 'source-bytes');
});

it('splits long audio into five-minute chunks and dispatches one job per chunk', function () {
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
            File::put(str_replace('%05d', '00000', $output), 'chunk-zero');
            File::put(str_replace('%05d', '00001', $output), 'chunk-one');
        } else {
            File::put($output, 'wav');
        }

        return Process::result();
    });

    (new TranscribeVideo($this->video))->handle();

    expect(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(2)
        ->and(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->orderBy('chunk_index')->pluck('start_ms')->all())
        ->toBe([0, 300000]);

    Queue::assertPushed(TranscribeVideoChunk::class, 2);
    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Processing)
        ->and($this->video->fresh()->transcriptSegments()->count())->toBe(0);
});

it('keeps chunk timestamps absolute and publishes WebVTT only after every chunk succeeds', function () {
    $this->video->update(['transcript_status' => TranscriptStatus::Processing]);
    $paths = [];
    foreach ([0, 1] as $index) {
        $path = "organizations/org/videos/abc/transcription/{$this->video->id}/chunk_".str_pad((string) $index, 5, '0', STR_PAD_LEFT).'.wav';
        Storage::disk('s3')->put($path, 'audio');
        $paths[] = $path;

        DB::table('video_transcription_chunks')->insert([
            'video_id' => $this->video->id,
            'chunk_index' => $index,
            'start_ms' => $index * 300000,
            'storage_path' => $path,
            'status' => 'pending',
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
                'text' => 'Phrase du morceau',
            ]],
        ]));

        return Process::result();
    });

    (new TranscribeVideoChunk($this->video, 0))->handle();

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Processing);
    Storage::disk('s3')->assertMissing($this->video->subtitlesPath());

    (new TranscribeVideoChunk($this->video, 1))->handle();

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Ready)
        ->and($this->video->fresh()->transcriptSegments()->orderBy('start_ms')->pluck('start_ms')->all())
        ->toBe([1250, 301250]);

    $vtt = Storage::disk('s3')->get($this->video->subtitlesPath());
    expect($vtt)->toContain('00:00:01.250 --> 00:00:03.000')
        ->toContain('00:05:01.250 --> 00:05:03.000')
        ->toContain('Phrase du morceau');

    expect(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(0);
    foreach ($paths as $path) {
        Storage::disk('s3')->assertMissing($path);
    }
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
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (new TranscribeVideoChunk($this->video, 0))->failed(new RuntimeException('Whisper failed'));

    expect($this->video->fresh()->transcript_status)->toBe(TranscriptStatus::Failed)
        ->and(DB::table('video_transcription_chunks')->where('video_id', $this->video->id)->count())->toBe(0);
    Storage::disk('s3')->assertMissing($path);
});

it('uses five-minute internal chunks without imposing a maximum video duration', function () {
    expect(config('videos.transcription_chunk_seconds'))->toBe(300)
        ->and(config('videos'))->not->toHaveKey('max_transcription_duration_seconds');
});
