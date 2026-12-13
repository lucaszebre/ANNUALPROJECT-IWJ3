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

/**
 * Prepares the audio of a ready video and fans it out into
 * independently retryable Whisper chunks (TranscribeVideoChunk).
 *
 * Queued by TranscodeVideo. A video deleted before the job
 * starts drops the job.
 */
#[DeleteWhenMissingModels]
class TranscribeVideo implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 60;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public Video $video)
    {
        $this->onConnection(JobQueue::Transcription->connection());
        $this->onQueue(JobQueue::Transcription->value);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            new InOrganization($this->video->organization_id),
            (new WithoutOverlapping("transcription:{$this->video->id}"))
                ->releaseAfter(60)->expireAfter($this->timeout + 100)->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $this->video->refresh();

        if ($this->video->transcript_status === TranscriptStatus::Ready) {
            return;
        }

        $startedAt = hrtime(true);
        $shouldContinue = DB::transaction(function (): bool {
            $video = Video::query()->lockForUpdate()->findOrFail($this->video->id);

            if ($video->transcript_status === TranscriptStatus::Ready) {
                return false;
            }

            $video->transcriptSegments()->delete();
            $video->update(['transcript_status' => TranscriptStatus::Processing]);

            return true;
        });

        if (! $shouldContinue) {
            return;
        }

        $existingChunks = DB::table('video_transcription_chunks')
            ->where('video_id', $this->video->id)
            ->orderBy('chunk_index')
            ->get();

        if ($existingChunks->isNotEmpty()) {
            foreach ($existingChunks->where('status', TranscriptChunkStatus::Pending->value) as $chunk) {
                TranscribeVideoChunk::dispatch($this->video, (int) $chunk->chunk_index);
            }
            (new FinalizeVideoTranscription)->handle($this->video);

            return;
        }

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

            $chunkDir = "{$workDir}/chunks";
            File::ensureDirectoryExists($chunkDir);
            $pattern = "{$chunkDir}/chunk_%05d.wav";
            // Extract directly into bounded WAV files; never create a second full-length WAV.
            Process::timeout((int) config('videos.audio_extraction_timeout_seconds'))->run([
                'ffmpeg', '-y', '-v', 'error', '-protocol_whitelist', 'file', '-i', $source, '-vn',
                '-acodec', 'pcm_s16le', '-ac', '1', '-ar', '16000',
                '-f', 'segment', '-segment_time', (string) config('videos.transcription_chunk_seconds'),
                '-reset_timestamps', '1', $pattern,
            ])->throw();

            $chunks = File::files($chunkDir);
            usort($chunks, fn ($left, $right) => strcmp($left->getFilename(), $right->getFilename()));
            if ($chunks === []) {
                throw new RuntimeException("Audio chunking produced no chunks for video {$this->video->id}.");
            }

            $disk = Storage::disk('s3');
            $prefix = dirname($this->video->source_path).'/transcription/'.(string) $this->video->id;
            $uploadedPaths = [];

            try {
                $chunkRows = [];
                foreach ($chunks as $index => $file) {
                    $path = "{$prefix}/chunk_".str_pad((string) $index, 5, '0', STR_PAD_LEFT).'.wav';
                    $uploadedPaths[] = $path;
                    $stream = fopen($file->getPathname(), 'rb');

                    try {
                        if (! is_resource($stream) || ! $disk->writeStream($path, $stream, ['ContentType' => 'audio/wav'])) {
                            throw new RuntimeException("Unable to store transcription chunk {$path}.");
                        }
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }

                    $chunkRows[] = [
                        'video_id' => $this->video->id,
                        'chunk_index' => $index,
                        'start_ms' => $index * (int) config('videos.transcription_chunk_seconds') * 1000,
                        'storage_path' => $path,
                        'status' => TranscriptChunkStatus::Pending->value,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                DB::transaction(function () use ($chunkRows): void {
                    DB::table('video_transcription_chunks')->insert($chunkRows);
                });
            } catch (Throwable $exception) {
                $this->deleteUploadedChunks($uploadedPaths);
                throw $exception;
            }

            foreach ($chunks as $index => $_file) {
                TranscribeVideoChunk::dispatch($this->video, $index);
            }

            Log::info('video transcription chunks queued', [
                'video_id' => $this->video->id,
                'chunk_count' => count($chunks),
                'chunk_seconds' => config('videos.transcription_chunk_seconds'),
                'preparation_seconds' => round((hrtime(true) - $startedAt) / 1_000_000_000, 3),
            ]);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('video transcription preparation failed permanently', [
            'video_id' => $this->video->id,
            'exception' => $exception?->getMessage(),
        ]);
        $this->video->update(['transcript_status' => TranscriptStatus::Failed]);
        $this->video->transcriptSegments()->delete();
        File::deleteDirectory(storage_path("app/transcription/{$this->video->id}"));
        $this->cleanupChunks();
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
            'ffprobe', '-v', 'error', '-select_streams', 'a', '-show_entries',
            'stream=index', '-of', 'json', '-protocol_whitelist', 'file', $source,
        ])->throw();
        $data = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);

        return count($data['streams'] ?? []) > 0;
    }

    private function storeSubtitles(string $subtitles): void
    {
        if (! Storage::disk('s3')->put($this->video->subtitlesPath(), $subtitles, ['ContentType' => 'text/vtt'])) {
            throw new RuntimeException("Unable to store subtitles for video {$this->video->id}.");
        }
    }

    private function cleanupChunks(): void
    {
        DB::transaction(function (): void {
            $paths = DB::table('video_transcription_chunks')
                ->where('video_id', $this->video->id)
                ->pluck('storage_path')
                ->all();

            DB::table('video_transcription_chunks')
                ->where('video_id', $this->video->id)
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

    /**
     * @param  list<string>  $paths
     */
    private function deleteUploadedChunks(array $paths): void
    {
        foreach ($paths as $path) {
            if (! Storage::disk('s3')->delete($path)) {
                Log::warning('uncommitted video transcription chunk cleanup failed', [
                    'video_id' => $this->video->id,
                    'storage_path' => $path,
                ]);
            }
        }
    }

    private function logBenchmark(int $startedAt): void
    {
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
        Log::info('video transcription preparation benchmark', [
            'video_id' => $this->video->id,
            'video_seconds' => (int) ($this->video->duration_seconds ?? 0),
            'preparation_seconds' => round($elapsed, 3),
        ]);
    }
}
