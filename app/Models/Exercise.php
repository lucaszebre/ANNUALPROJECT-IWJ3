<?php

namespace App\Models;

use App\Enums\CodeLanguage;
use App\Enums\SubmissionStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\ExerciseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property CodeLanguage $language
 * @property Carbon|null $content_changed_at
 */
#[Fillable([
    'organization_id', 'lesson_id', 'language', 'statement', 'starter_code', 'solution_code',
    'time_limit_ms', 'memory_limit_mb',
])]
#[Hidden(['solution_code'])]
class Exercise extends Model
{
    /** @use HasFactory<ExerciseFactory> */
    use BelongsToOrganization, HasFactory, HasUuids;

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /** @return HasMany<ExerciseTest, $this> */
    public function tests(): HasMany
    {
        return $this->hasMany(ExerciseTest::class)->orderBy('position');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /**
     * The teacher's latest run of the reference solution.
     *
     * @return HasOne<Submission, $this>
     */
    public function latestReferenceRun(): HasOne
    {
        // latestOfMany() needs max() on the key, which PostgreSQL has not for uuid. The ids are
        // ordered UUIDs (v7), so they break ties between runs of the same second.
        return $this->hasOne(Submission::class)->where('is_reference', true)->latest()->latest('id');
    }

    /**
     * The reference solution passed every test, and nothing changed since that run.
     */
    public function isSolutionVerified(): bool
    {
        $run = $this->latestReferenceRun;

        return $run !== null
            && $run->status === SubmissionStatus::Passed
            && $run->code === $this->solution_code
            && ($this->content_changed_at === null || $run->created_at->gte($this->content_changed_at));
    }

    protected function casts(): array
    {
        return [
            'language' => CodeLanguage::class,
            'time_limit_ms' => 'integer',
            'memory_limit_mb' => 'integer',
            'content_changed_at' => 'datetime',
        ];
    }
}
