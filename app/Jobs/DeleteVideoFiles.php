<?php

namespace App\Jobs;

use App\Enums\JobQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Deletes the folder of a deleted video on the s3 disk: the source, the HLS renditions and
 * segments, and the thumbnail (organizations/{org}/videos/{uuid}/).
 *
 * Queued by the Video model once the deletion has committed, so a rolled-back deletion keeps its
 * files, and a Garage outage only delays the cleanup instead of making the deletion fail.
 */
class DeleteVideoFiles implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Seconds to wait before each retry: Garage may be down for a while.
     *
     * @var list<int>
     */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $directory)
    {
        // Never delete a wider folder than one video's because of an unexpected path.
        if (preg_match('#^organizations/[A-Za-z0-9-]+/videos/[A-Za-z0-9-]+$#', $directory) !== 1) {
            throw new InvalidArgumentException("{$directory} is not the folder of a video.");
        }

        $this->onConnection(JobQueue::Default->connection());
        $this->onQueue(JobQueue::Default->value);
        $this->afterCommit();
    }

    public function handle(): void
    {
        $disk = Storage::disk('s3');

        // The directory may already have been deleted.
        if (! $disk->directoryExists($this->directory)) {
            return;
        }

        if (! $disk->deleteDirectory($this->directory)) {
            throw new RuntimeException("Cannot delete {$this->directory}.");
        }
    }
}
