<?php

namespace App\Models;

use App\Enums\CompletionSource;
use App\Enums\SubmissionStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\LessonCompletions;
use Database\Factories\SubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property SubmissionStatus $status
 */
#[Fillable(['organization_id', 'exercise_id', 'user_id', 'code', 'status', 'tests_passed', 'tests_total', 'finished_at'])]
class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use BelongsToOrganization, HasFactory, HasUuids;

    /**
     * A submission that passes all its tests completes the exercise's lesson (data model 4.9).
     * Runs when the sandbox job saves the final status.
     */
    protected static function booted(): void
    {
        static::saved(function (Submission $submission): void {
            if ($submission->status === SubmissionStatus::Passed && $submission->exercise?->lesson) {
                LessonCompletions::record($submission->user_id, $submission->exercise->lesson, CompletionSource::Exercise);
            }
        });
    }

    /**
     * @return BelongsTo<Exercise, $this>
     */
    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(SubmissionResult::class);
    }

    /**
     * Waiting for a sandbox worker or being graded, and not given up yet: older ones no longer
     * block the student (config sandbox.stale_after_minutes).
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereIn('status', [SubmissionStatus::Queued, SubmissionStatus::Running])
            ->where('created_at', '>=', now()->subMinutes((int) config('sandbox.stale_after_minutes')));
    }

    /**
     * Still queued or running long after it was sent: no worker picked it up, or it died.
     */
    #[Scope]
    protected function stale(Builder $query): void
    {
        $query->whereIn('status', [SubmissionStatus::Queued, SubmissionStatus::Running])
            ->where('created_at', '<', now()->subMinutes((int) config('sandbox.stale_after_minutes')));
    }

    /**
     * Waiting for a sandbox worker or being graded, and not given up yet (see pending()).
     */
    public function isPending(): bool
    {
        return in_array($this->status, [SubmissionStatus::Queued, SubmissionStatus::Running], true)
            && $this->created_at?->gte(now()->subMinutes((int) config('sandbox.stale_after_minutes')));
    }

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'tests_passed' => 'integer',
            'tests_total' => 'integer',
            'finished_at' => 'datetime',
        ];
    }
}
