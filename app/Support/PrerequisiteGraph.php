<?php

namespace App\Support;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The prerequisites of a course's lessons form a directed acyclic graph (docs/data-model.md, 4.8):
 * an edge lesson → prerequisite means "complete the prerequisite first". This service is the only
 * way to change the edges, so no cycle can be saved, and it tells which lessons a student has
 * not unlocked yet. Unlocking is computed from lesson_completions, never stored.
 */
final class PrerequisiteGraph
{
    /**
     * Replaces the prerequisites of a lesson.
     *
     * @param  list<string>  $prerequisiteIds
     *
     * @throws ValidationException when a prerequisite is the lesson itself, belongs to another
     *                             course, or would close a cycle
     */
    public function sync(Lesson $lesson, array $prerequisiteIds, string $errorKey = 'prerequisite_ids'): void
    {
        $prerequisiteIds = array_values(array_unique($prerequisiteIds));

        DB::transaction(function () use ($lesson, $prerequisiteIds, $errorKey): void {
            $this->lockCourse($lesson);

            if (in_array($lesson->id, $prerequisiteIds, true)) {
                throw ValidationException::withMessages([$errorKey => __('A lesson cannot require itself.')]);
            }

            $found = Lesson::query()
                ->where('course_id', $lesson->course_id)
                ->whereKey($prerequisiteIds)
                ->count();

            if ($found !== count($prerequisiteIds)) {
                throw ValidationException::withMessages([$errorKey => __('A prerequisite must be a lesson of the same course.')]);
            }

            $cycle = $this->findCycle($lesson, $prerequisiteIds);

            if ($cycle !== null) {
                throw ValidationException::withMessages([
                    $errorKey => __('These prerequisites would create a cycle: :cycle.', ['cycle' => $cycle]),
                ]);
            }

            $lesson->prerequisites()->sync($prerequisiteIds);
        });
    }

    /**
     * Adds one prerequisite to a lesson, keeping the others.
     *
     * @throws ValidationException
     */
    public function add(Lesson $lesson, Lesson $prerequisite, string $errorKey = 'prerequisite_id'): void
    {
        DB::transaction(function () use ($lesson, $prerequisite, $errorKey): void {
            // Read the current prerequisites under the lock: two teachers adding one at the same
            // time would otherwise start from the same list, and the second save would drop the
            // first addition. sync() takes the lock again, which this transaction already holds.
            $this->lockCourse($lesson);

            /** @var list<string> $current */
            $current = $lesson->prerequisites()->pluck('lessons.id')->all();

            $this->sync($lesson, [...$current, $prerequisite->id], $errorKey);
        });
    }

    /**
     * The prerequisites of the lesson the user has not completed yet, in course order. The lesson
     * is unlocked for the user when this is empty.
     *
     * @return Collection<int, Lesson>
     */
    public function missingFor(User $user, Lesson $lesson): Collection
    {
        return $lesson->prerequisites()
            ->whereDoesntHave('completedBy', fn ($query) => $query->whereKey($user->id))
            ->orderBy('position')
            ->get();
    }

    public function isUnlockedFor(User $user, Lesson $lesson): bool
    {
        return $this->missingFor($user, $lesson)->isEmpty();
    }

    /**
     * For a page that lists every lesson of a course (course page, lesson navigation): the
     * locked lessons, each with the prerequisites still to complete. Two queries for the whole course.
     *
     * @return array<string, list<Lesson>> lesson id => missing prerequisites; unlocked lessons are absent
     */
    public function lockedLessons(User $user, Course $course): array
    {
        /** @var Collection<int, Lesson> $lessons */
        $lessons = $course->lessons()->with('prerequisites:id,title,position')->get();

        $completed = array_flip(
            $user->completedLessons()->where('lessons.course_id', $course->id)->pluck('lessons.id')->all(),
        );

        $locked = [];

        foreach ($lessons as $lesson) {
            $missing = $lesson->prerequisites
                ->reject(fn (Lesson $prerequisite) => isset($completed[$prerequisite->id]))
                ->sortBy('position')
                ->values()
                ->all();

            if ($missing !== []) {
                $locked[$lesson->id] = $missing;
            }
        }

        return $locked;
    }

    /**
     * Two teachers could otherwise each save half of a cycle (A → B and B → A) at the same time,
     * both checks passing: every change to a course's graph waits for this lock, until the end of
     * the transaction.
     */
    private function lockCourse(Lesson $lesson): void
    {
        Course::query()->whereKey($lesson->course_id)->lockForUpdate()->first();
    }

    /**
     * Would giving $lesson these prerequisites close a loop? With the new edges, a cycle exists
     * only if $lesson can be reached again by following prerequisites from one of them.
     *
     * @param  list<string>  $prerequisiteIds
     * @return string|null the titles along the cycle ("A → B → C → A"), or null
     */
    private function findCycle(Lesson $lesson, array $prerequisiteIds): ?string
    {
        if ($prerequisiteIds === []) {
            return null;
        }

        /** @var array<string, list<string>> $edges lesson id => its prerequisite ids */
        $edges = [];

        $rows = DB::table('lesson_prerequisites')
            ->join('lessons', 'lessons.id', '=', 'lesson_prerequisites.lesson_id')
            ->where('lessons.course_id', $lesson->course_id)
            ->where('lesson_prerequisites.lesson_id', '!=', $lesson->id) // replaced by the new ones
            ->get(['lesson_prerequisites.lesson_id', 'lesson_prerequisites.prerequisite_id']);

        foreach ($rows as $row) {
            $edges[$row->lesson_id][] = $row->prerequisite_id;
        }

        $edges[$lesson->id] = $prerequisiteIds;

        // Breadth-first search from the lesson, remembering how each lesson was reached.
        $cameFrom = [];
        $queue = [$lesson->id];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($edges[$current] ?? [] as $next) {
                if ($next === $lesson->id) {
                    return $this->describeCycle($lesson->id, $current, $cameFrom);
                }

                if (! isset($cameFrom[$next])) {
                    $cameFrom[$next] = $current;
                    $queue[] = $next;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $cameFrom
     */
    private function describeCycle(string $start, string $last, array $cameFrom): string
    {
        $path = [$last];

        while ($path[0] !== $start) {
            array_unshift($path, $cameFrom[$path[0]]);
        }

        $path[] = $start;

        $titles = Lesson::query()->whereKey($path)->pluck('title', 'id');

        return implode(' → ', array_map(fn (string $id) => $titles[$id], $path));
    }
}
