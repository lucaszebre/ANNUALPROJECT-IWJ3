<?php

namespace App\Models;

use App\Enums\TranscriptStatus;
use App\Enums\VideoLanguage;
use App\Enums\VideoStatus;
use App\Jobs\DeleteVideoFiles;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\VideoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * @property VideoStatus $status
 * @property VideoLanguage $language
 * @property TranscriptStatus $transcript_status
 */
#[Fillable([
    'organization_id', 'lesson_id', 'status', 'source_path', 'hls_path', 'thumbnail_path',
    'duration_seconds', 'size_bytes', 'language', 'transcript_status', 'ready_at',
])]
class Video extends Model
{
    /** @use HasFactory<VideoFactory> */
    use BelongsToOrganization, HasFactory, HasUuids;

    /**
     * The files of a video live in the folder of its source: they are deleted with the video, or
     * when the video is given another source. The job only runs once the transaction commits.
     *
     * Deleting a lesson removes its video with the lesson_id cascade, which fires no model event:
     * delete the video through the model first (see DeleteLesson).
     */
    protected static function booted(): void
    {
        static::deleted(function (Video $video): void {
            DeleteVideoFiles::dispatch($video->directory());
        });

        static::updated(function (Video $video): void {
            $previous = $video->getOriginal('source_path');

            if ($video->wasChanged('source_path') && dirname($previous) !== $video->directory()) {
                DeleteVideoFiles::dispatch(dirname($previous));
            }
        });
    }

    /**
     * The folder of the video on the s3 disk: organizations/{org}/videos/{uuid}.
     */
    public function directory(): string
    {
        return dirname($this->source_path);
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /** @return HasMany<TranscriptSegment, $this> */
    public function transcriptSegments(): HasMany
    {
        return $this->hasMany(TranscriptSegment::class)->orderBy('start_ms');
    }

    public function playbackEvents(): HasMany
    {
        return $this->hasMany(PlaybackEvent::class);
    }

    /**
     * What the player loads. The route checks the user may watch the lesson.
     */
    public function playlistUrl(): string
    {
        return route('videos.hls.master', $this);
    }

    /**
     * A signed URL: the bucket is private. Only call it for a user allowed to see the lesson.
     */
    public function thumbnailUrl(): ?string
    {
        if ($this->thumbnail_path === null) {
            return null;
        }

        return Storage::disk('s3_signing')->temporaryUrl(
            $this->thumbnail_path,
            now()->addMinutes(config('videos.playback_url_ttl_minutes')),
        );
    }

    public function subtitlesPath(): string
    {
        return dirname($this->source_path).'/subtitles.vtt';
    }

    /**
     * Videos students may see: transcoding is finished.
     */
    #[Scope]
    protected function ready(Builder $query): void
    {
        $query->where('status', VideoStatus::Ready);
    }

    protected function casts(): array
    {
        return [
            'status' => VideoStatus::class,
            'language' => VideoLanguage::class,
            'transcript_status' => TranscriptStatus::class,
            'duration_seconds' => 'integer',
            'size_bytes' => 'integer',
            'ready_at' => 'datetime',
        ];
    }
}
