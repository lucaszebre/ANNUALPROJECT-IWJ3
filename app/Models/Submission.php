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
use Illuminate\Support\Facades\DB;

/**
 * A run of code against the tests of an exercise. `is_reference`: a teacher's run of the
 * reference solution (#29), which validates no lesson and does not count in the analytics.
 *
 * @property SubmissionStatus $status
 * @property bool $is_reference
 */
#[Fillable(['organization_id', 'exercise_id', 'user_id', 'code', 'is_reference', 'status', 'started_at', 'tests_passed', 'tests_total', 'finished_at'])]
class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use BelongsToOrganization, HasFactory, HasUuids;

    /**
     * A submission that passes all its tests completes the exercise's lesson (data model 4.9).
     * Runs when the sandbox job saves the final status. A teacher's reference run validates nothing.
     */
    protected static function booted(): void
    {
        static::saved(function (Submission $submission): void {
            if ($submission->status === SubmissionStatus::Passed && ! $submission->is_reference && $submission->exercise?->lesson) {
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
     * Waiting for a sandbox worker or being graded, and not given up yet: a run nobody finished
     * in time no longer blocks the student (see stale()).
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereIn('status', [SubmissionStatus::Queued, SubmissionStatus::Running])
            ->whereNot(fn (Builder $query) => self::staleCondition($query));
    }

    /**
     * Queued for longer than sandbox.stale_after_minutes (no worker picked it up), or running
     * for longer than sandbox.stale_running_minutes (the worker died).
     */
    #[Scope]
    protected function stale(Builder $query): void
    {
        $query->where(fn (Builder $query) => self::staleCondition($query));
    }

    /**
     * Waiting for a sandbox worker or being graded. Purely the status: the page keeps polling a
     * run that is late until submissions:expire-stale turns it into an error.
     */
    public function isPending(): bool
    {
        return in_array($this->status, [SubmissionStatus::Queued, SubmissionStatus::Running], true);
    }

    /**
     * Marks these runs as errors and drops their partial results, so an error never lists a test
     * run before the failure. Used when the job fails and when a run is given up. A run that was
     * graded in the meantime is left alone.
     *
     * @param  Builder<self>  $submissions
     * @return int the number of submissions marked
     */
    public static function giveUp(Builder $submissions): int
    {
        return DB::transaction(function () use ($submissions): int {
            $ids = (clone $submissions)
                ->whereNotIn('status', [SubmissionStatus::Passed, SubmissionStatus::Failed, SubmissionStatus::Error])
                ->lockForUpdate()
                ->pluck('id');

            if ($ids->isEmpty()) {
                return 0;
            }

            SubmissionResult::whereIn('submission_id', $ids)->delete();

            return self::withoutGlobalScopes()->whereKey($ids)->update([
                'status' => SubmissionStatus::Error,
                'tests_passed' => 0,
                'finished_at' => now(),
            ]);
        });
    }

    private static function staleCondition(Builder $query): void
    {
        $query->where(fn (Builder $queued) => $queued
            ->where('status', SubmissionStatus::Queued)
            ->where('created_at', '<', now()->subMinutes((int) config('sandbox.stale_after_minutes'))))
            ->orWhere(fn (Builder $running) => $running
                ->where('status', SubmissionStatus::Running)
                ->where(DB::raw('coalesce(started_at, created_at)'), '<', now()->subMinutes((int) config('sandbox.stale_running_minutes'))));
    }

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'is_reference' => 'boolean',
            'tests_passed' => 'integer',
            'tests_total' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
