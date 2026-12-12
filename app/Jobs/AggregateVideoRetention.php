<?php

namespace App\Jobs;

use App\Enums\JobQueue;
use App\Jobs\Middleware\InOrganization;
use App\Models\Video;
use App\Support\VideoRetention;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

/**
 * Rebuilds the drop-off curve of one video (#37). Dispatched by the scheduled
 * `analytics:aggregate-retention` command for the videos watched since their last run.
 */
#[DeleteWhenMissingModels]
class AggregateVideoRetention implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public Video $video)
    {
        $this->onConnection(JobQueue::Default->connection());
        $this->onQueue(JobQueue::Default->value);
    }

    /**
     * One pending job per video: a slow queue never stacks the same rebuild twice.
     */
    public function uniqueId(): string
    {
        return $this->video->id;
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
        VideoRetention::rebuild($this->video, now());
    }
}
