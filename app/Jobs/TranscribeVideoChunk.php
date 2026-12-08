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

/** Transcribes one independently retryable five-minute audio chunk. */
class TranscribeVideoChunk implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 120;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public Video $video, public int $chunkIndex)
    {
        $this->onConnection(JobQueue::Transcription->connection());
        $this->onQueue(JobQueue::Transcription->value);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            new InOrganization($this->video->organization_id),
            (new WithoutOverlapping("transcription:{$this->video->id}:{$this->chunkIndex}"))
                ->releaseAfter(60)->expireAfter($this->timeout + 100),
        ];
    }

    public function handle(): void
    {
        $chunk = DB::table('video_transcription_chunks')
            ->where('video_id', $this->video->id)
            ->where('chunk_index', $this->chunkIndex)
            ->first();

        if ($chunk === null || $chunk->status === 'ready') {
            return;
        }

        $workDir = storage_path("app/transcription-chunks/{$this->video->id}/{$this->chunkIndex}");
        File::deleteDirectory($workDir);
        File::ensureDirectoryExists($workDir);

        try {
            $audio = "{$workDir}/chunk.wav";
            $input = Storage::disk('s3')->readStream($chunk->storage_path);
            if (! is_resource($input)) {
                throw new RuntimeException("Cannot read transcription chunk {$this->chunkIndex}.");
            }
            $output = fopen($audio, 'wb');
            try {
                if (stream_copy_to_stream($input, $output) === false) {
                    throw new RuntimeException("Cannot download transcription chunk {$this->chunkIndex}.");
                }
            } finally {
                fclose($input);
                fclose($output);
            }

            $jsonBase = "{$workDir}/transcript";
            Process::timeout((int) config('videos.whisper_timeout_seconds'))->run([
                (string) config('videos.whisper_binary'),
                '-m', (string) config('videos.whisper_model'),
                '-f', $audio,
                '-l', $this->video->language->value,
                '-t', (string) config('videos.whisper_threads'),
                '-oj', '-of', $jsonBase,
            ])->throw();

            if (! File::exists("{$jsonBase}.json")) {
                throw new RuntimeException("Whisper did not create JSON for chunk {$this->chunkIndex}.");
            }

            $data = json_decode(File::get("{$jsonBase}.json"), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! is_array($data['transcription'] ?? null)) {
                throw new RuntimeException("Whisper returned invalid JSON for chunk {$this->chunkIndex}.");
            }

            DB::transaction(function () use ($data): void {
                $video = Video::query()->lockForUpdate()->findOrFail($this->video->id);
                $record = DB::table('video_transcription_chunks')
                    ->where('video_id', $video->id)
                    ->where('chunk_index', $this->chunkIndex)
                    ->lockForUpdate()->first();

                if ($record === null || $record->status === 'ready') {
                    return;
                }

                foreach ($data['transcription'] as $item) {
                    if (! is_array($item) || ! is_array($item['offsets'] ?? null)) {
                        continue;
                    }
                    $start = max(0, (int) ($item['offsets']['from'] ?? 0)) + (int) $record->start_ms;
                    $end = max($start - (int) $record->start_ms, (int) ($item['offsets']['to'] ?? 0)) + (int) $record->start_ms;
                    $text = trim((string) ($item['text'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $video->transcriptSegments()->create([
                        'organization_id' => $video->organization_id,
                        'start_ms' => $start,
                        'end_ms' => max($start, $end),
                        'text' => $text,
                        'search_config' => $video->language->searchConfig(),
                    ]);
                }

                DB::table('video_transcription_chunks')
                    ->where('video_id', $video->id)
                    ->where('chunk_index', $this->chunkIndex)
                    ->update(['status' => 'ready', 'updated_at' => now()]);

                $total = DB::table('video_transcription_chunks')->where('video_id', $video->id)->count();
                $ready = DB::table('video_transcription_chunks')->where('video_id', $video->id)->where('status', 'ready')->count();

                if ($total > 0 && $ready === $total) {
                    $segments = $video->transcriptSegments()->get();
                    $lines = ['WEBVTT', ''];
                    foreach ($segments as $index => $segment) {
                        $lines[] = (string) ($index + 1);
                        $lines[] = $this->vttTime($segment->start_ms).' --> '.$this->vttTime($segment->end_ms);
                        $lines[] = htmlspecialchars($segment->text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $lines[] = '';
                    }

                    if (! Storage::disk('s3')->put($video->subtitlesPath(), implode("\n", $lines), ['ContentType' => 'text/vtt'])) {
                        throw new RuntimeException("Unable to store subtitles for video {$video->id}.");
                    }

                    $video->update(['transcript_status' => TranscriptStatus::Ready]);
                    $paths = DB::table('video_transcription_chunks')
                        ->where('video_id', $video->id)
                        ->pluck('storage_path')
                        ->all();

                    DB::table('video_transcription_chunks')->where('video_id', $video->id)->delete();

                    DB::afterCommit(function () use ($paths): void {
                        foreach ($paths as $path) {
                            Storage::disk('s3')->delete($path);
                        }
                    });

                    $duration = (int) ($video->duration_seconds ?? 0);
                    Log::info('video transcription completed', [
                        'video_id' => $video->id,
                        'video_seconds' => $duration,
                        'segment_count' => $segments->count(),
                    ]);
                }
            });
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('video transcription chunk failed permanently', [
            'video_id' => $this->video->id,
            'chunk_index' => $this->chunkIndex,
            'exception' => $exception?->getMessage(),
        ]);
        DB::transaction(function (): void {
            $this->video->update(['transcript_status' => TranscriptStatus::Failed]);
            $paths = DB::table('video_transcription_chunks')
                ->where('video_id', $this->video->id)
                ->pluck('storage_path')
                ->all();

            DB::table('video_transcription_chunks')
                ->where('video_id', $this->video->id)
                ->delete();

            DB::afterCommit(function () use ($paths): void {
                foreach ($paths as $path) {
                    Storage::disk('s3')->delete($path);
                }
            });
        });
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
}
