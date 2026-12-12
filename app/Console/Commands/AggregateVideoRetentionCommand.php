<?php

namespace App\Console\Commands;

use App\Jobs\AggregateVideoRetention;
use App\Models\Video;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Queues a drop-off curve rebuild (#37) for each video watched since its curve was last built,
 * and for each curve whose events were all pruned. Run by the scheduler (routes/console.php);
 * a console command sees every organisation, each job then runs in its video's organisation.
 */
class AggregateVideoRetentionCommand extends Command
{
    protected $signature = 'analytics:aggregate-retention {--all : Rebuild every watched video, not only the stale ones}';

    protected $description = 'Queue the drop-off curve rebuild of the videos watched since the last run';

    public function handle(): int
    {
        // An event committed just after a rebuild read the table, but created just before its $asOf,
        // waits for the video's next event: acceptable for a dashboard refreshed every 10 minutes.
        $watched = DB::table('playback_events')
            ->select('video_id')
            ->groupBy('video_id')
            ->unless($this->option('all'), fn (Builder $query) => $query->havingRaw(
                "max(created_at) > coalesce((select max(updated_at) from video_retention_stats s where s.video_id = playback_events.video_id), '-infinity')",
            ))
            ->pluck('video_id');

        $pruned = DB::table('video_retention_stats as s')
            ->whereNotExists(fn (Builder $query) => $query->from('playback_events as e')->whereColumn('e.video_id', 's.video_id'))
            ->distinct()
            ->pluck('s.video_id');

        $count = 0;

        Video::query()->whereIn('id', $watched->merge($pruned)->unique())->each(function (Video $video) use (&$count): void {
            AggregateVideoRetention::dispatch($video);
            $count++;
        });

        $this->info("Queued {$count} drop-off curve rebuild(s).");

        return self::SUCCESS;
    }
}
