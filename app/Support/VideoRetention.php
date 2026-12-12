<?php

namespace App\Support;

use App\Enums\PlaybackEventType;
use App\Models\Video;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The drop-off curve of a video (#37): for each 10-second bucket, how many viewers watched at
 * least up to its start. Computed from playback_events into video_retention_stats, so the
 * dashboard never reads the raw events (data model 4.10).
 *
 * A viewer is a student enrolled in the video's course, across all their playback sessions: the
 * teacher previewing the video or an admin checking it are not counted. Their furthest point is the highest
 * position of a heartbeat, pause or ended event; a play event alone counts for bucket 0. Seek
 * events are left out: their position is where the viewer jumped to, not what they watched.
 * The curve therefore never rises, and bucket 0 holds every viewer.
 *
 * Events older than the retention period are pruned (model:prune), and the next rebuild only
 * counts the events left: the curve covers that rolling period, as the analytics page says.
 */
final class VideoRetention
{
    public const BUCKET_SECONDS = 10;

    /**
     * Replaces the video's rows. $asOf is stored as updated_at: events created after it are
     * picked up by the next run (AggregateVideoRetentionCommand compares the two).
     */
    public static function rebuild(Video $video, CarbonInterface $asOf): void
    {
        $watched = [PlaybackEventType::Heartbeat->value, PlaybackEventType::Pause->value, PlaybackEventType::Ended->value];

        $courseId = DB::table('lessons')->where('id', $video->lesson_id)->value('course_id');

        $furthest = DB::table('playback_events')
            ->where('video_id', $video->id)
            ->whereExists(fn (Builder $enrolled) => $enrolled->from('enrollments')
                ->whereColumn('enrollments.user_id', 'playback_events.user_id')
                ->where('enrollments.course_id', $courseId))
            ->groupBy('user_id')
            ->selectRaw('coalesce(max(case when event in (?, ?, ?) then position_seconds end), 0) as furthest', $watched)
            ->pluck('furthest')
            ->map(fn ($seconds): int => (int) $seconds)
            ->sortDesc()
            ->values();

        $rows = [];

        if ($furthest->isNotEmpty()) {
            $length = max($video->duration_seconds ?? 0, $furthest->first());
            $lastBucket = intdiv(max($length - 1, 0), self::BUCKET_SECONDS) * self::BUCKET_SECONDS;
            $viewers = $furthest->count();

            // Buckets from the end: $viewers is the number of viewers whose furthest point is at
            // or past the bucket start ($furthest is sorted from the furthest).
            $reached = 0;
            for ($start = $lastBucket; $start >= 0; $start -= self::BUCKET_SECONDS) {
                while ($reached < $viewers && $furthest[$reached] >= $start) {
                    $reached++;
                }

                $rows[] = [
                    'video_id' => $video->id,
                    'bucket_start_seconds' => $start,
                    'viewers' => $reached,
                    'created_at' => $asOf,
                    'updated_at' => $asOf,
                ];
            }
        }

        DB::transaction(function () use ($video, $rows): void {
            DB::table('video_retention_stats')->where('video_id', $video->id)->delete();

            foreach (array_chunk(array_reverse($rows), 500) as $chunk) {
                DB::table('video_retention_stats')->insert($chunk);
            }
        });
    }
}
