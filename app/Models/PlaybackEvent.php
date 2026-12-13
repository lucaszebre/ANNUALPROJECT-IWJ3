<?php

namespace App\Models;

use App\Enums\PlaybackEventType;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\PlaybackEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organization_id', 'video_id', 'user_id', 'playback_session', 'event', 'position_seconds', 'occurred_at'])]
class PlaybackEvent extends Model
{
    /** @use HasFactory<PlaybackEventFactory> */
    use BelongsToOrganization, HasFactory, MassPrunable;

    /**
     * Old events, deleted by the scheduled `model:prune` (routes/console.php).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('occurred_at', '<', now()->subDays(config('videos.playback_events_retention_days')));
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'event' => PlaybackEventType::class,
            'position_seconds' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }
}
