<?php

namespace App\Jobs;

use App\Enums\JobQueue;
use App\Enums\TranscriptStatus;
use App\Jobs\Middleware\InOrganization;
use App\Models\Video;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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

    /** Must stay below the retry_after of the database_long connection. */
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
        return [new InOrganization($this->video->organization_id)];
    }

    public function handle(): void
    {
        if ($this->video->transcript_status === TranscriptStatus::Ready) {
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
            DB::transaction(function () use ($segments, $subtitles): void {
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

                $this->storeSubtitles($subtitles);
                $this->video->update(['transcript_status' => TranscriptStatus::Ready]);
            });
            $this->logBenchmark($startedAt);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    public function failed(?Throwable $exception): void
    {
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

        try {
            stream_copy_to_stream($input, $output);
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
        Process::timeout((int) config('videos.whisper_timeout_seconds'))->run([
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
        $items = $data['transcription'] ?? $data['segments'] ?? [];
        $segments = [];

        foreach ($items as $item) {
            $start = $this->timestampToMilliseconds(
                $item['offsets']['from'] ?? $item['timestamps']['from'] ?? $item['start'] ?? 0,
            );
            $end = $this->timestampToMilliseconds(
                $item['offsets']['to'] ?? $item['timestamps']['to'] ?? $item['end'] ?? $start,
            );
            $text = trim((string) ($item['text'] ?? ''));

            if ($text !== '') {
                $segments[] = [
                    'start_ms' => max(0, $start),
                    'end_ms' => max($start, $end),
                    'text' => $text,
                ];
            }
        }

        return $segments;
    }

    private function timestampToMilliseconds(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            return (int) round((float) $value);
        }

        if (! is_string($value)) {
            return 0;
        }

        if (preg_match('/^(\d{2,}):(\d{2}):(\d{2})[,.](\d{3})$/', $value, $matches)) {
            return ((int) $matches[1] * 3600 + (int) $matches[2] * 60 + (int) $matches[3]) * 1000
                + (int) $matches[4];
        }

        if (preg_match('/^(\d+)[,.](\d+)$/', $value, $matches)) {
            return ((int) $matches[1] * 1000) + (int) str_pad(substr($matches[2], 0, 3), 3, '0');
        }

        return 0;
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
            $lines[] = $segment['text'];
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

    private function subtitlesPath(): string
    {
        return dirname($this->video->source_path).'/subtitles.vtt';
    }

    private function storeSubtitles(string $subtitles): void
    {
        if (! Storage::disk('s3')->put($this->subtitlesPath(), $subtitles, ['ContentType' => 'text/vtt'])) {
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
