<?php

namespace App\Console\Commands;

use App\Models\Video;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the video folders on the storage that no video points to (#40, #127). The browser uploads
 * the file before store() creates the video, so an upload the teacher never finished (tab closed,
 * error, quota refused) leaves its folder behind, outside the organisation’s quota.
 *
 * A folder is only deleted once none of its files changed for videos.unclaimed_upload_hours, so
 * an upload in progress or waiting for store() is never touched.
 */
class DeleteUnclaimedUploads extends Command
{
    protected $signature = 'videos:delete-unclaimed-uploads';

    protected $description = 'Delete the uploaded video folders that no video points to';

    public function handle(): int
    {
        $disk = Storage::disk('s3');
        $cutoff = now()->subHours((int) config('videos.unclaimed_upload_hours'))->getTimestamp();

        // Every organisation: the scheduler has no current organisation.
        $claimed = Video::query()->withoutGlobalScopes()->pluck('source_path')
            ->map(fn (string $path) => dirname($path))
            ->flip();

        $deleted = 0;

        foreach ($disk->directories('organizations') as $organization) {
            foreach ($disk->directories("{$organization}/videos") as $directory) {
                if ($claimed->has($directory)) {
                    continue;
                }

                $recent = collect($disk->allFiles($directory))
                    ->contains(fn (string $file) => $disk->lastModified($file) > $cutoff);

                if ($recent) {
                    continue;
                }

                $disk->deleteDirectory($directory);
                $deleted++;
            }
        }

        if ($deleted > 0) {
            $this->info("{$deleted} unclaimed upload(s) deleted.");
        }

        return self::SUCCESS;
    }
}
