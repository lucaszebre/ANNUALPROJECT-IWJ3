<?php

namespace App\Jobs;

use App\Actions\Videos\FinalizeVideoTranscription;
use App\Enums\JobQueue;
use App\Enums\TranscriptChunkStatus;
use App\Enums\TranscriptStatus;
use App\Jobs\Middleware\InOrganization;
use App\Models\Video;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Transcribes one independently retryable two-minute audio chunk. */
#[DeleteWhenMissingModels]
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
                ->releaseAfter(60)->expireAfter($this->timeout + 100)->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $chunk = DB::table('video_transcription_chunks')
            ->where('video_id', $this->video->id)
            ->where('chunk_index', $this->chunkIndex)
            ->first();

        if ($chunk === null) {
            return;
        }

        if ($chunk->status === TranscriptChunkStatus::Ready->value) {
            (new FinalizeVideoTranscription)->handle($this->video);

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
            $whisperStartedAt = hrtime(true);
            try {
                Process::timeout((int) config('videos.whisper_timeout_seconds'))->run([
                    (string) config('videos.whisper_binary'),
                    '-m', (string) config('videos.whisper_model'),
                    '-f', $audio,
                    '-l', $this->video->language->value,
                    '-t', (string) config('videos.whisper_threads'),
                    '-oj', '-of', $jsonBase,
                ])->throw();
            } finally {
                Log::info('video transcription chunk Whisper attempt', [
                    'video_id' => $this->video->id,
                    'chunk_index' => $this->chunkIndex,
                    'whisper_seconds' => round((hrtime(true) - $whisperStartedAt) / 1_000_000_000, 3),
                ]);
            }

            if (! File::exists("{$jsonBase}.json")) {
                throw new RuntimeException("Whisper did not create JSON for chunk {$this->chunkIndex}.");
            }

            $data = json_decode(File::get("{$jsonBase}.json"), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! is_array($data['transcription'] ?? null)) {
                throw new RuntimeException("Whisper returned invalid JSON for chunk {$this->chunkIndex}.");
            }

            $segments = [];
            foreach ($data['transcription'] as $item) {
                if (! is_array($item) || ! is_array($item['offsets'] ?? null)) {
                    continue;
                }
                $localStart = max(0, (int) ($item['offsets']['from'] ?? 0));
                $localEnd = max($localStart, (int) ($item['offsets']['to'] ?? 0));
                $text = trim((string) ($item['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $segments[] = [
                    'start_ms' => (int) $chunk->start_ms + $localStart,
                    'end_ms' => (int) $chunk->start_ms + $localEnd,
                    'text' => $text,
                ];
            }

            DB::transaction(function () use ($segments): void {
                $video = Video::query()->lockForUpdate()->findOrFail($this->video->id);
                $record = DB::table('video_transcription_chunks')
                    ->where('video_id', $video->id)
                    ->where('chunk_index', $this->chunkIndex)
                    ->lockForUpdate()->first();

                if ($record === null || $record->status === TranscriptChunkStatus::Ready->value) {
                    return;
                }

                DB::table('video_transcription_chunks')
                    ->where('video_id', $video->id)
                    ->where('chunk_index', $this->chunkIndex)
                    ->update([
                        'segments' => json_encode($segments, JSON_THROW_ON_ERROR),
                        'status' => TranscriptChunkStatus::Ready->value,
                        'updated_at' => now(),
                    ]);
            });

            Log::info('video transcription chunk completed', [
                'video_id' => $this->video->id,
                'chunk_index' => $this->chunkIndex,
                'segment_count' => count($segments),
            ]);
            (new FinalizeVideoTranscription)->handle($this->video);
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
        File::deleteDirectory(storage_path("app/transcription-chunks/{$this->video->id}/{$this->chunkIndex}"));
        DB::transaction(function (): void {
            $video = Video::query()->lockForUpdate()->findOrFail($this->video->id);
            $video->update(['transcript_status' => TranscriptStatus::Failed]);
            $video->transcriptSegments()->delete();
            $paths = DB::table('video_transcription_chunks')
                ->where('video_id', $video->id)
                ->pluck('storage_path')
                ->all();

            DB::table('video_transcription_chunks')
                ->where('video_id', $video->id)
                ->delete();

            DB::afterCommit(function () use ($paths): void {
                foreach ($paths as $path) {
                    if (! Storage::disk('s3')->delete($path)) {
                        Log::warning('video transcription chunk cleanup failed', [
                            'video_id' => $this->video->id,
                            'storage_path' => $path,
                        ]);
                    }
                }
            });
        });
    }
}
