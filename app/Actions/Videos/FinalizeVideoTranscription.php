<?php

namespace App\Actions\Videos;

use App\Enums\TranscriptChunkStatus;
use App\Enums\TranscriptStatus;
use App\Models\Video;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class FinalizeVideoTranscription
{
    public function handle(Video $video): void
    {
        $chunks = $this->chunks($video);

        if ($chunks->isEmpty() || $chunks->contains(fn (object $chunk) => $chunk->status !== TranscriptChunkStatus::Ready->value)) {
            return;
        }

        $segments = $chunks->flatMap(function (object $chunk): array {
            $segments = json_decode($chunk->segments ?? 'null', true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($segments)) {
                throw new RuntimeException("Transcription chunk {$chunk->chunk_index} has no stored segments.");
            }

            return $segments;
        })->all();

        $this->storeSubtitles($video, $segments);

        $chunkPaths = DB::transaction(function () use ($video, $segments): ?array {
            $lockedVideo = Video::query()->lockForUpdate()->findOrFail($video->id);
            $chunks = $this->chunks($lockedVideo);

            if ($chunks->isEmpty() || $chunks->contains(fn (object $chunk) => $chunk->status !== TranscriptChunkStatus::Ready->value)) {
                return null;
            }

            $lockedVideo->transcriptSegments()->delete();

            foreach ($segments as $segment) {
                $lockedVideo->transcriptSegments()->create($segment + [
                    'organization_id' => $lockedVideo->organization_id,
                    'search_config' => $lockedVideo->language->searchConfig(),
                ]);
            }

            $lockedVideo->update(['transcript_status' => TranscriptStatus::Ready]);

            $paths = $chunks->pluck('storage_path')->all();
            DB::table('video_transcription_chunks')->where('video_id', $lockedVideo->id)->delete();

            return $paths;
        });

        if ($chunkPaths === null) {
            return;
        }

        foreach ($chunkPaths as $path) {
            if (! Storage::disk('s3')->delete($path)) {
                Log::warning('video transcription chunk cleanup failed', [
                    'video_id' => $video->id,
                    'storage_path' => $path,
                ]);
            }
        }

        $videoSeconds = (int) ($video->duration_seconds ?? 0);
        $transcriptionSeconds = max(0, Carbon::parse($chunks->min('created_at'))->diffInMilliseconds(now()) / 1000);

        Log::info('video transcription completed', [
            'video_id' => $video->id,
            'video_seconds' => $videoSeconds,
            'transcription_seconds' => round($transcriptionSeconds, 3),
            'ratio' => $videoSeconds > 0 ? round($transcriptionSeconds / $videoSeconds, 3) : null,
            'segment_count' => count($segments),
        ]);
    }

    /** @return Collection<int, \stdClass> */
    private function chunks(Video $video): Collection
    {
        return DB::table('video_transcription_chunks')
            ->where('video_id', $video->id)
            ->orderBy('chunk_index')
            ->get();
    }

    /**
     * @param  list<array{start_ms: int, end_ms: int, text: string}>  $segments
     */
    private function storeSubtitles(Video $video, array $segments): void
    {
        $lines = ['WEBVTT', ''];

        foreach ($segments as $index => $segment) {
            $lines[] = (string) ($index + 1);
            $lines[] = $this->vttTime($segment['start_ms']).' --> '.$this->vttTime($segment['end_ms']);
            $lines[] = htmlspecialchars($segment['text'], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $lines[] = '';
        }

        if (! Storage::disk('s3')->put($video->subtitlesPath(), implode("\n", $lines), ['ContentType' => 'text/vtt'])) {
            throw new RuntimeException("Unable to store subtitles for video {$video->id}.");
        }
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
