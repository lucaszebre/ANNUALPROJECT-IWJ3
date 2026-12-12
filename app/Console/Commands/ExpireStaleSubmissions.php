<?php

namespace App\Console\Commands;

use App\Models\Submission;
use Illuminate\Console\Command;

/**
 * Gives up the submissions no sandbox worker finished in time (worker stopped, crashed or
 * missing): they become errors, so the student's page stops waiting and shows what happened.
 * RunSubmission skips a submission in error if the job runs later after all.
 */
class ExpireStaleSubmissions extends Command
{
    protected $signature = 'submissions:expire-stale';

    protected $description = 'Mark as errors the submissions still queued or running after sandbox.stale_after_minutes';

    public function handle(): int
    {
        // Every organisation: the scheduler has no current organisation.
        $expired = Submission::giveUp(Submission::query()->withoutGlobalScopes()->stale());

        if ($expired > 0) {
            $this->warn("{$expired} submission(s) given up: is the queue-sandbox worker running?");
        }

        return self::SUCCESS;
    }
}
