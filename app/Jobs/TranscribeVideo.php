<?php

namespace App\Jobs;

use App\Enums\JobQueue;
use App\Enums\TranscriptStatus;
use App\Jobs\Middleware\InOrganization;
use App\Models\Video;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Transcribes a ready video with whisper.cpp. */
class TranscribeVideo implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** Seconds to wait before the retry. */
    public int $backoff = 60;

    /**
     * Covers download/probing plus the two independently bounded FFmpeg and Whisper stages.
     * Keep in sync with the worker timeout and database_long.retry_after.
     */
    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public Video $video)
    {
        $this->onConnection(JobQueue::Transcription->connection());
        $this->onQueue(JobQueue::Transcription->value);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new InOrganization($this->video->organization_id),
            (new WithoutOverlapping("transcription:{$this->video->id}"))
                ->releaseAfter(60)
                ->expireAfter($this->timeout + 300),
        ];
    }

    public function handle(): void
    {
        if ($this->video->transcript_status === TranscriptStatus::Ready) {
            return;
        }

        $duration = (int) ($this->video->duration_seconds ?? 0);
        $maximumDuration = (int) config('videos.max_transcription_duration_seconds');

        if ($duration <= 0 || $duration > $maximumDuration) {
            Log::warning('video exceeds the supported transcription duration', [
                'video_id' => $this->video->id,
                'video_seconds' => $duration,
                'maximum_video_seconds' => $maximumDuration,
            ]);
            $this->video->update(['transcript_status' => TranscriptStatus::Failed]);

            return;
        }

        $startedAt = hrtime(true);
        $this->video->update(['transcript_status' => TranscriptStatus::Processing]);
        $workDir = storage_path("app/transcription/{$this->video->id}");
        File::deleteDirectory($workDir);
        File::ensureDirectoryExists($workDir);

        try {
            $source = $this->download($workDir);

            if (! $this->hasAudio($source)) {
                $this->storeSubtitles("WEBVTT\n\n");
                DB::transaction(function (): void {
                    $this->video->transcriptSegments()->delete();
                    $this->video->update(['transcript_status' => TranscriptStatus::Ready]);
                });
                $this->logBenchmark($startedAt);

                return;
            }

            $audio = "{$workDir}/audio.wav";
            $this->extractAudio($source, $audio);

            $jsonBase = "{$workDir}/transcript";
            $this->transcribe($audio, $jsonBase);
            $segments = $this->segments("{$jsonBase}.json");

            $subtitles = $this->webVtt($segments);
            $this->storeSubtitles($subtitles);

            DB::transaction(function () use ($segments): void {
                $this->video->transcriptSegments()->delete();

                foreach ($segments as $segment) {
                    $this->video->transcriptSegments()->create([
                        'organization_id' => $this->video->organization_id,
                        'start_ms' => $segment['start_ms'],
                        'end_ms' => $segment['end_ms'],
                        'text' => $segment['text'],
                        'search_config' => $this->video->language->searchConfig(),
                    ]);
                }

                $this->video->update(['transcript_status' => TranscriptStatus::Ready]);
            });
            $this->logBenchmark($startedAt);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('video transcription failed permanently', [
            'video_id' => $this->video->id,
            'exception' => $exception?->getMessage(),
        ]);

        File::deleteDirectory(storage_path("app/transcription/{$this->video->id}"));
        $this->video->update(['transcript_status' => TranscriptStatus::Failed]);
    }

    private function download(string $workDir): string
    {
        $local = "{$workDir}/source.".pathinfo($this->video->source_path, PATHINFO_EXTENSION);
        $input = Storage::disk('s3')->readStream($this->video->source_path);

        if (! is_resource($input)) {
            throw new RuntimeException("Cannot read the source of video {$this->video->id}.");
        }

        $output = fopen($local, 'wb');

        if (! is_resource($output)) {
            fclose($input);

            throw new RuntimeException("Cannot create a local source file for video {$this->video->id}.");
        }

        try {
            if (stream_copy_to_stream($input, $output) === false) {
                throw new RuntimeException("Cannot download the source of video {$this->video->id}.");
            }
        } finally {
            fclose($input);
            fclose($output);
        }

        return $local;
    }

    private function hasAudio(string $source): bool
    {
        $result = Process::timeout(120)->run([
            'ffprobe', '-v', 'error', '-select_streams', 'a',
            '-show_entries', 'stream=index', '-of', 'json', $source,
        ])->throw();

        $data = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);

        return count($data['streams'] ?? []) > 0;
    }

    private function extractAudio(string $source, string $audio): void
    {
        Process::timeout((int) config('videos.audio_extraction_timeout_seconds'))->run([
            'ffmpeg', '-y', '-v', 'error', '-i', $source,
            '-vn', '-acodec', 'pcm_s16le', '-ac', '1', '-ar', '16000', $audio,
        ])->throw();
    }

    private function transcribe(string $audio, string $jsonBase): void
    {
        Process::timeout((int) config('videos.whisper_timeout_seconds'))->run([
            (string) config('videos.whisper_binary'),
            '-m', (string) config('videos.whisper_model'),
            '-f', $audio,
            '-l', $this->video->language->value,
            '-t', (string) config('videos.whisper_threads'),
            '-oj',
            '-of', $jsonBase,
        ])->throw();

        if (! File::exists("{$jsonBase}.json")) {
            throw new RuntimeException("Whisper did not create a JSON transcript for video {$this->video->id}.");
        }
    }

    /**
     * @return list<array{start_ms: int, end_ms: int, text: string}>
     */
    private function segments(string $jsonPath): array
    {
        $data = json_decode(File::get($jsonPath), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data) || ! is_array($data['transcription'] ?? null)) {
            throw new RuntimeException("Whisper returned an invalid transcript structure for video {$this->video->id}.");
        }

        $segments = [];

        foreach ($data['transcription'] as $item) {
            if (! is_array($item) || ! is_array($item['offsets'] ?? null)) {
                continue;
            }

            $start = max(0, (int) ($item['offsets']['from'] ?? 0));
            $end = max($start, (int) ($item['offsets']['to'] ?? $start));
            $text = trim((string) ($item['text'] ?? ''));

            if ($text !== '') {
                $segments[] = [
                    'start_ms' => $start,
                    'end_ms' => $end,
                    'text' => $text,
                ];
            }
        }

        return $segments;
    }

    /**
     * @param  list<array{start_ms: int, end_ms: int, text: string}>  $segments
     */
    private function webVtt(array $segments): string
    {
        $lines = ['WEBVTT', ''];

        foreach ($segments as $index => $segment) {
            $lines[] = (string) ($index + 1);
            $lines[] = $this->vttTime($segment['start_ms']).' --> '.$this->vttTime($segment['end_ms']);
            $lines[] = htmlspecialchars($segment['text'], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function vttTime(int $milliseconds): string
    {
        $hours = intdiv($milliseconds, 3600000);
        $milliseconds %= 3600000;
        $minutes = intdiv($milliseconds, 60000);
        $milliseconds %= 60000;
        $seconds = intdiv($milliseconds, 1000);
        $milliseconds %= 1000;

        return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $seconds, $milliseconds);
    }

    private function storeSubtitles(string $subtitles): void
    {
        if (! Storage::disk('s3')->put($this->video->subtitlesPath(), $subtitles, ['ContentType' => 'text/vtt'])) {
            throw new RuntimeException("Unable to store subtitles for video {$this->video->id}.");
        }
    }

    private function logBenchmark(int $startedAt): void
    {
        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
        $videoSeconds = (int) ($this->video->duration_seconds ?? 0);

        Log::info('video transcription benchmark', [
            'video_id' => $this->video->id,
            'video_seconds' => $videoSeconds,
            'transcription_seconds' => round($elapsedSeconds, 3),
            'ratio' => $videoSeconds > 0 ? round($elapsedSeconds / $videoSeconds, 3) : null,
        ]);
    }
}
