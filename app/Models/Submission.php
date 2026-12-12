<?php

namespace App\Models;

use App\Enums\CompletionSource;
use App\Enums\SubmissionStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\LessonCompletions;
use Database\Factories\SubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A run of code against the tests of an exercise. `is_reference`: a teacher's run of the
 * reference solution (#29), which validates no lesson and does not count in the analytics.
 *
 * @property SubmissionStatus $status
 * @property bool $is_reference
 */
#[Fillable(['organization_id', 'exercise_id', 'user_id', 'code', 'is_reference', 'status', 'tests_passed', 'tests_total', 'finished_at'])]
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
     * Waiting for a sandbox worker or being graded.
     */
    public function isPending(): bool
    {
        return in_array($this->status, [SubmissionStatus::Queued, SubmissionStatus::Running], true);
    }

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'is_reference' => 'boolean',
            'tests_passed' => 'integer',
            'tests_total' => 'integer',
            'finished_at' => 'datetime',
        ];
    }
}
