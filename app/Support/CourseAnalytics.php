<?php

namespace App\Support;

use App\Enums\SubmissionStatus;
use App\Enums\VideoStatus;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the teacher's analytics page shows for one course (#38): where students stop watching,
 * which exercises and tests they fail, how far they get through the lessons.
 *
 * Only the course's enrolled students count (the data model's analytics denominator): the
 * teacher's own runs, an admin's and a reference solution's are left out. Every query starts
 * from this course's lessons, which the caller has authorised; the tables read here that have
 * no organisation scope (enrollments, lesson_completions, submission_results,
 * video_retention_stats) are only reached through them.
 *
 * The drop-off curves come from video_retention_stats (AggregateVideoRetention); the exercise
 * and completion figures are computed on each load, from tables small enough (data model 4.10).
 */
final class CourseAnalytics
{
    /** @var EloquentCollection<int, Lesson> */
    private EloquentCollection $lessons;

    public function __construct(private Course $course)
    {
        $this->lessons = $course->lessons()->with(['video', 'exercise.tests'])->get();
    }

    /**
     * @return array{students: int, average_completion: float|null, viewers: int, graded_submissions: int}
     */
    public function summary(): array
    {
        $students = $this->students()->count();
        $completions = DB::table('lesson_completions')
            ->whereIn('lesson_id', $this->lessons->modelKeys())
            ->whereIn('user_id', $this->students())
            ->count();
        $videoIds = $this->readyVideos()->pluck('video.id');

        return [
            'students' => $students,
            'average_completion' => $students > 0 && $this->lessons->isNotEmpty()
                ? $completions / (float) ($students * $this->lessons->count())
                : null,
            'viewers' => $videoIds->isEmpty() ? 0 : DB::table('playback_events')
                ->whereIn('video_id', $videoIds)
                ->whereIn('user_id', $this->students())
                ->distinct()
                ->count('user_id'),
            'graded_submissions' => $this->gradedSubmissions()->count(),
        ];
    }

    /**
     * One drop-off curve per ready video, in lesson order. `points` is empty until the curve
     * has been built; `viewers` is bucket 0.
     *
     * @return list<array{lesson: Lesson, duration: int|null, viewers: int, updated_at: string|null, points: list<array{start: int, viewers: int}>}>
     */
    public function retention(): array
    {
        $videos = $this->readyVideos();
        $stats = DB::table('video_retention_stats')
            ->whereIn('video_id', $videos->pluck('video.id'))
            ->orderBy('bucket_start_seconds')
            ->get()
            ->groupBy('video_id');

        return $videos->map(function (Lesson $lesson) use ($stats): array {
            $rows = $stats->get($lesson->video->id, collect());

            return [
                'lesson' => $lesson,
                'duration' => $lesson->video->duration_seconds,
                'viewers' => (int) ($rows->first()->viewers ?? 0),
                'updated_at' => $rows->max('updated_at'),
                'points' => $rows->map(fn (object $row): array => [
                    'start' => (int) $row->bucket_start_seconds,
                    'viewers' => (int) $row->viewers,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Failure rate of each exercise and each of its tests, over the graded submissions
     * (passed or failed). Submissions that hit a sandbox error are counted apart: the student's
     * code did not fail, the run did.
     *
     * @return list<array{lesson: Lesson, exercise: Exercise, graded: int, failed: int, errors: int, students: int, students_passed: int, failure_rate: float|null, average_attempts: float|null, tests: list<array{test: ExerciseTest, runs: int, failed: int, failure_rate: float|null}>}>
     */
    public function exercises(): array
    {
        $exercises = $this->lessons->filter(fn (Lesson $lesson) => $lesson->exercise !== null);
        $exerciseIds = $exercises->pluck('exercise.id');

        $submissions = $this->studentSubmissions()
            ->whereIn('exercise_id', $exerciseIds)
            ->groupBy('exercise_id')
            ->selectRaw('exercise_id')
            ->selectRaw('sum(case when status in (?, ?) then 1 else 0 end) as graded', [SubmissionStatus::Passed->value, SubmissionStatus::Failed->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as failed', [SubmissionStatus::Failed->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as errors', [SubmissionStatus::Error->value])
            ->selectRaw('count(distinct case when status in (?, ?) then user_id end) as students', [SubmissionStatus::Passed->value, SubmissionStatus::Failed->value])
            ->selectRaw('count(distinct case when status = ? then user_id end) as students_passed', [SubmissionStatus::Passed->value])
            ->get()
            ->keyBy('exercise_id');

        $tests = DB::table('submission_results')
            ->joinSub($this->gradedSubmissions()->whereIn('exercise_id', $exerciseIds)->select('id'), 'graded', 'graded.id', '=', 'submission_results.submission_id')
            ->groupBy('exercise_test_id')
            ->selectRaw('exercise_test_id, count(*) as runs, sum(case when passed then 0 else 1 end) as failed')
            ->get()
            ->keyBy('exercise_test_id');

        return $exercises->map(function (Lesson $lesson) use ($submissions, $tests): array {
            /** @var Exercise $exercise */
            $exercise = $lesson->exercise;
            /** @var EloquentCollection<int, ExerciseTest> $exerciseTests */
            $exerciseTests = $exercise->tests;
            $row = $submissions->get($exercise->id);
            $graded = (int) ($row->graded ?? 0);
            $students = (int) ($row->students ?? 0);
            $failed = (int) ($row->failed ?? 0);

            return [
                'lesson' => $lesson,
                'exercise' => $exercise,
                'graded' => $graded,
                'failed' => $failed,
                'errors' => (int) ($row->errors ?? 0),
                'students' => $students,
                'students_passed' => (int) ($row->students_passed ?? 0),
                'failure_rate' => $graded > 0 ? $failed / (float) $graded : null,
                'average_attempts' => $students > 0 ? $graded / (float) $students : null,
                'tests' => $exerciseTests->sortBy('position')->map(function (ExerciseTest $test) use ($tests): array {
                    $result = $tests->get($test->id);
                    $runs = (int) ($result->runs ?? 0);

                    return [
                        'test' => $test,
                        'runs' => $runs,
                        'failed' => (int) ($result->failed ?? 0),
                        'failure_rate' => $runs > 0 ? (int) $result->failed / (float) $runs : null,
                    ];
                })->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Share of the enrolled students who completed each lesson, in lesson order.
     *
     * @return list<array{lesson: Lesson, completed: int, rate: float|null}>
     */
    public function completion(): array
    {
        $students = $this->students()->count();
        $completed = DB::table('lesson_completions')
            ->whereIn('lesson_id', $this->lessons->modelKeys())
            ->whereIn('user_id', $this->students())
            ->groupBy('lesson_id')
            ->selectRaw('lesson_id, count(*) as completed')
            ->pluck('completed', 'lesson_id');

        return $this->lessons->map(fn (Lesson $lesson): array => [
            'lesson' => $lesson,
            'completed' => (int) ($completed[$lesson->id] ?? 0),
            'rate' => $students > 0 ? (int) ($completed[$lesson->id] ?? 0) / (float) $students : null,
        ])->values()->all();
    }

    /**
     * The ids of the course's enrolled students, as a subquery.
     */
    private function students(): Builder
    {
        return DB::table('enrollments')->where('course_id', $this->course->id)->select('user_id');
    }

    /**
     * @return Collection<int, Lesson>
     */
    private function readyVideos(): Collection
    {
        return $this->lessons
            ->filter(fn (Lesson $lesson) => $lesson->video?->status === VideoStatus::Ready)
            ->values();
    }

    private function studentSubmissions(): Builder
    {
        return DB::table('submissions')
            ->whereIn('exercise_id', $this->lessons->pluck('exercise.id')->filter())
            ->whereIn('user_id', $this->students())
            // A teacher enrolled in their own course: their reference runs are not attempts.
            ->where('is_reference', false);
    }

    private function gradedSubmissions(): Builder
    {
        return $this->studentSubmissions()
            ->whereIn('status', [SubmissionStatus::Passed->value, SubmissionStatus::Failed->value]);
    }
}
