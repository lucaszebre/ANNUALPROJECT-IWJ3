<?php

namespace App\Models;

use App\Enums\CommentStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property CommentStatus $status
 */
#[Fillable(['organization_id', 'lesson_id', 'user_id', 'parent_id', 'timecode_seconds', 'body', 'status', 'moderation_reviewed_at'])]
class Comment extends Model
{
    /** @use HasFactory<CommentFactory> */
    use BelongsToOrganization, HasFactory, HasUuids, SoftDeletes;

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(CommentReport::class);
    }

    #[Scope]
    protected function visible(Builder $query): void
    {
        $query->where('status', CommentStatus::Visible);
    }

    /**
     * The moderation queue: hidden by the filter and not reviewed yet, or with an open report.
     */
    #[Scope]
    protected function awaitingModeration(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where(function (Builder $hidden): void {
                $hidden->where('status', CommentStatus::Hidden)
                    ->whereNull('moderation_reviewed_at');
            })->orWhereHas('reports', fn (Builder $reports) => $reports->whereNull('resolved_at'));
        });
    }

    protected function casts(): array
    {
        return [
            'status' => CommentStatus::class,
            'moderation_reviewed_at' => 'datetime',
            'timecode_seconds' => 'integer',
        ];
    }
}
