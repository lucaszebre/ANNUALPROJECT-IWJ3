<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\Video;

/**
 * Each organisation may store a limited amount of video (organizations.video_storage_quota_bytes).
 * A video counts with everything it takes on the storage: the source file when it is uploaded,
 * then the source, the HLS renditions and the thumbnail once TranscodeVideo has run. Deleting a
 * lesson deletes its video and frees the space.
 *
 * Only new uploads are refused: a video already accepted is always transcoded, even if its
 * renditions take the organisation past the limit.
 */
final class VideoStorageQuota
{
    public function used(Organization $organization): int
    {
        return (int) Video::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->sum('size_bytes');
    }

    public function remaining(Organization $organization): int
    {
        return max(0, $organization->video_storage_quota_bytes - $this->used($organization));
    }

    public function allows(Organization $organization, int $bytes): bool
    {
        return $bytes <= $this->remaining($organization);
    }
}
