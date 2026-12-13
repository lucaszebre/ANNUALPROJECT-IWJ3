<?php

namespace App\Support;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * A student's progress in one course, computed from lesson_completions and
 * lesson_prerequisites (never stored, see data model 4.8 and 4.9).
 * Loaded once per page: two queries whatever the number of lessons.
 */
class CourseProgress
{
    /** @var Collection<int, string> ids of the completed lessons */
    private Collection $completed;

    /** @var Collection<int|string, Collection<int, string>> prerequisite ids by lesson id */
    private Collection $prerequisites;

    /** @var WeakMap<Request, array<string, self>>|null instances shared within a request */
    private static ?WeakMap $shared = null;

    /**
     * The same instance for a course and user during one request: LessonPolicy runs for every
     * comment of the lesson page (CommentPolicy asks it), and would otherwise query the
     * completions each time. Keyed by request, and cleared when a completion is written
     * (LessonCompletions), so a check never sees stale completions.
     */
    public static function shared(Course $course, ?User $user): self
    {
        self::$shared ??= new WeakMap;
        $request = request();
        $instances = self::$shared[$request] ?? [];
        $key = $course->id.'|'.($user->id ?? '');

        if (! isset($instances[$key])) {
            $instances[$key] = new self($course, $user);
            self::$shared[$request] = $instances;
        }

        return $instances[$key];
    }

    public static function forgetShared(): void
    {
        self::$shared = null;
    }

    public function __construct(private Course $course, private ?User $user)
    {
        $lessonIds = $course->lessons->pluck('id');

        $this->completed = $user
            ? DB::table('lesson_completions')
                ->where('user_id', $user->id)
                ->whereIn('lesson_id', $lessonIds)
                ->pluck('lesson_id')
            : collect();

        $this->prerequisites = DB::table('lesson_prerequisites')
            ->whereIn('lesson_id', $lessonIds)
            ->get(['lesson_id', 'prerequisite_id'])
            ->groupBy('lesson_id')
            ->map(fn (Collection $rows) => $rows->map(fn (object $row): string => $row->prerequisite_id)->values());
    }

    /**
     * Whether some lessons of the course wait for others.
     */
    public function hasPrerequisites(): bool
    {
        return $this->prerequisites->isNotEmpty();
    }

    public function isCompleted(Lesson $lesson): bool
    {
        return $this->completed->contains($lesson->id);
    }

    /**
     * A lesson is unlocked when all its prerequisites are completed.
     */
    public function isUnlocked(Lesson $lesson): bool
    {
        return $this->prerequisites->get($lesson->id, collect())
            ->every(fn (string $id) => $this->completed->contains($id));
    }

    /**
     * Prerequisites of a lesson the student has not completed yet.
     *
     * @return Collection<int, Lesson>
     */
    public function missingPrerequisites(Lesson $lesson): Collection
    {
        $missing = $this->prerequisites->get($lesson->id, collect())
            ->reject(fn (string $id) => $this->completed->contains($id));

        return $this->course->lessons->whereIn('id', $missing)->values();
    }

    /**
     * The lesson to continue with: the first one, in order, not completed and unlocked.
     */
    public function currentLesson(): ?Lesson
    {
        return $this->course->lessons->first(
            fn (Lesson $lesson) => ! $this->isCompleted($lesson) && $this->isUnlocked($lesson),
        );
    }

    public function completedCount(): int
    {
        return $this->completed->count();
    }

    public function percent(): int
    {
        return self::percentOf($this->completedCount(), $this->course->lessons->count());
    }

    /**
     * Completed lessons as a percentage of the course's current lessons: a lesson the teacher
     * adds later lowers it, which is why it is never stored.
     */
    public static function percentOf(int $completed, int $total): int
    {
        return $total === 0 ? 0 : (int) round($completed / $total * 100);
    }
}
