<?php

use App\Enums\CompletionSource;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\CourseProgress;
use App\Support\CurrentOrganization;
use App\Support\PrerequisiteGraph;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    [$this->a, $this->b, $this->c, $this->d] = Lesson::factory()->for($this->course)->count(4)
        ->sequence(['title' => 'A'], ['title' => 'B'], ['title' => 'C'], ['title' => 'D'])
        ->create()
        ->all();

    $this->graph = app(PrerequisiteGraph::class);

    $this->student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($this->student)->create();
    $this->course->students()->attach($this->student);
});

function complete(User $user, Lesson $lesson): void
{
    $user->completedLessons()->attach($lesson, ['source' => CompletionSource::Manual]);
    // Written directly here, so clear what LessonCompletions would have cleared.
    CourseProgress::forgetShared();
}

function validationMessage(Closure $callback): string
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return collect($exception->errors())->flatten()->first();
    }

    throw new RuntimeException('No validation error was thrown.');
}

function savePrerequisites(Lesson $lesson, array $ids): TestResponse
{
    return test()
        ->withSession(['current_organization_id' => $lesson->organization_id])
        ->putJson(route('lessons.prerequisites.update', $lesson), ['prerequisite_ids' => $ids]);
}

describe('the graph', function () {
    it('refuses the edge that closes the cycle A → B → C → A, and names the cycle', function () {
        $this->graph->sync($this->a, [$this->b->id]);
        $this->graph->sync($this->b, [$this->c->id]);

        $message = validationMessage(fn () => $this->graph->sync($this->c, [$this->a->id]));

        expect($message)->toBe('Ces prérequis créeraient un cycle : C → A → B → C.')
            ->and($this->c->prerequisites()->count())->toBe(0);
    });

    it('accepts a lesson with several prerequisites that share one (a diamond is not a cycle)', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        $this->graph->sync($this->c, [$this->a->id]);
        $this->graph->sync($this->d, [$this->b->id, $this->c->id]);

        expect($this->d->prerequisites()->pluck('title')->sort()->values()->all())->toBe(['B', 'C']);
    });

    it('refuses a lesson that requires itself', function () {
        expect(validationMessage(fn () => $this->graph->sync($this->a, [$this->a->id])))
            ->toBe('Une leçon ne peut pas être son propre prérequis.');
    });

    it('refuses a lesson of another course, even of the same organisation', function () {
        $other = Lesson::factory()->for(Course::factory()->for($this->organization))->create();

        expect(validationMessage(fn () => $this->graph->sync($this->a, [$other->id])))
            ->toBe('Un prérequis doit être une leçon du même cours.');
    });

    it('replaces the prerequisites, so a removed edge no longer blocks the reverse one', function () {
        $this->graph->sync($this->a, [$this->b->id]);
        $this->graph->sync($this->a, []);
        $this->graph->sync($this->b, [$this->a->id]);

        expect($this->a->prerequisites()->count())->toBe(0)
            ->and($this->b->prerequisites()->pluck('title')->all())->toBe(['A']);
    });

    it('adds one prerequisite and keeps the others', function () {
        $this->graph->sync($this->d, [$this->a->id]);
        $this->graph->add($this->d, $this->b);

        expect($this->d->prerequisites()->pluck('title')->sort()->values()->all())->toBe(['A', 'B']);
    });
});

describe('unlocking', function () {
    beforeEach(function () {
        // The policies only answer inside an organisation (ADR-0011), as on a real request.
        app(CurrentOrganization::class)->set($this->organization->id);
    });

    it('keeps a lesson locked (403) until every prerequisite is completed', function () {
        $this->graph->sync($this->c, [$this->a->id, $this->b->id]);

        expect(fn () => Gate::forUser($this->student)->authorize('view', $this->c))
            ->toThrow(AuthorizationException::class, 'Terminez d’abord ces leçons : A, B.');

        complete($this->student, $this->a);

        expect(fn () => Gate::forUser($this->student)->authorize('view', $this->c))
            ->toThrow(AuthorizationException::class, 'Terminez d’abord ces leçons : B.');

        complete($this->student, $this->b);

        expect(Gate::forUser($this->student)->allows('view', $this->c))->toBeTrue();
    });

    it('sends a student to the programme from a locked lesson page, and opens it once unlocked', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        $this->actingAs($this->student)->withSession(['current_organization_id' => $this->organization->id]);

        $this->get(route('lessons.show', $this->b))
            ->assertRedirect(route('courses.show', $this->course).'#programme');

        complete($this->student, $this->a);

        $this->get(route('lessons.show', $this->b))->assertOk();
    });

    it('opens no lesson to a student who is not enrolled, locked or not', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        $visitor = User::factory()->create();
        Membership::factory()->for($this->organization)->for($visitor)->create();
        $this->actingAs($visitor)->withSession(['current_organization_id' => $this->organization->id]);

        $this->get(route('lessons.show', $this->a))->assertForbidden();
        $this->get(route('lessons.show', $this->b))->assertForbidden();
    });

    it('shows an enrolled student which lessons are still locked', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        $this->actingAs($this->student)->withSession(['current_organization_id' => $this->organization->id]);

        $this->get(route('lessons.show', $this->a))
            ->assertOk()
            ->assertSee('B <span class="sr-only">(leçon verrouillée)</span>', false);
    });

    it('opens every lesson page to the course owner', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $this->get(route('lessons.show', $this->b))
            ->assertOk()
            ->assertDontSee('(leçon verrouillée)');
    });

    it('checks the prerequisites once per page, not once per comment', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        complete($this->student, $this->a);
        $this->actingAs($this->student)->withSession(['current_organization_id' => $this->organization->id]);

        $queries = function (int $comments): int {
            Comment::query()->delete();
            Comment::factory()->count($comments)->for($this->b)->create();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('lessons.show', $this->b))->assertOk();
            DB::disableQueryLog();

            return collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'lesson_prerequisites'))->count();
        };

        expect($queries(1))->toBe($queries(6));
    });

    it('opens a lesson with no prerequisites', function () {
        expect(Gate::forUser($this->student)->allows('view', $this->a))->toBeTrue();
    });

    it('does not count the completions of another student', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        complete(User::factory()->create(), $this->a);

        expect(Gate::forUser($this->student)->allows('view', $this->b))->toBeFalse();
    });

    it('does not let a student comment on a locked lesson', function () {
        $this->graph->sync($this->b, [$this->a->id]);

        expect(Gate::forUser($this->student)->allows('create', [Comment::class, $this->b]))->toBeFalse();

        complete($this->student, $this->a);

        expect(Gate::forUser($this->student)->allows('create', [Comment::class, $this->b]))->toBeTrue();
    });

    it('lets the course owner see every lesson, locked or not', function () {
        $this->graph->sync($this->b, [$this->a->id]);

        expect(Gate::forUser($this->teacher)->allows('view', $this->b))->toBeTrue();
    });
});

describe('the prerequisites form', function () {
    it('lets the course owner save the prerequisites of a lesson', function () {
        $this->actingAs($this->teacher);

        savePrerequisites($this->d, [$this->a->id, $this->b->id])
            ->assertOk()
            ->assertJson(['prerequisite_ids' => [$this->a->id, $this->b->id]]);

        expect($this->d->prerequisites()->count())->toBe(2);
    });

    it('answers 422 with the cycle when the edge would close one', function () {
        $this->graph->sync($this->a, [$this->b->id]);
        $this->actingAs($this->teacher);

        savePrerequisites($this->b, [$this->a->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prerequisite_ids' => 'B → A → B']);
    });

    it('refuses ids that are not uuids or are given twice', function () {
        $this->actingAs($this->teacher);

        savePrerequisites($this->d, ['not-a-uuid', $this->a->id, $this->a->id])
            ->assertJsonValidationErrors(['prerequisite_ids.0', 'prerequisite_ids.1', 'prerequisite_ids.2']);
    });

    it('refuses another teacher and a student', function (string $who) {
        $user = $who === 'teacher' ? User::factory()->create() : $this->student;

        if ($who === 'teacher') {
            Membership::factory()->teacher()->for($this->organization)->for($user)->create();
        }

        $this->actingAs($user);

        savePrerequisites($this->d, [$this->a->id])->assertForbidden();
        expect($this->d->prerequisites()->count())->toBe(0);
    })->with(['teacher', 'student']);

    it('sends a visitor to the login page', function () {
        $this->put(route('lessons.prerequisites.update', $this->d), ['prerequisite_ids' => []])
            ->assertRedirect(route('login'));
    });
    it('shows the other lessons in the lesson editor, ticked when already required', function () {
        $this->graph->sync($this->d, [$this->a->id]);
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $page = $this->get(route('teaching.lessons.edit', $this->d))->assertOk()->assertSee('Prérequis');

        expect($page->content())
            ->toMatch('/<input[^>]*id="prerequisite-'.$this->a->id.'"[^>]*\schecked[\s>]/')
            ->not->toMatch('/<input[^>]*id="prerequisite-'.$this->b->id.'"[^>]*\schecked[\s>]/')
            ->not->toContain('id="prerequisite-'.$this->d->id.'"'); // not itself
    });

    it('greys out the lessons that already depend on this one, directly or not', function () {
        $this->graph->sync($this->b, [$this->a->id]);
        $this->graph->sync($this->c, [$this->b->id]);
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $page = $this->get(route('teaching.lessons.edit', $this->a))->assertOk()->content();

        expect($page)
            ->toMatch('/<input[^>]*id="prerequisite-'.$this->b->id.'"[^>]*\sdisabled[\s>=]/')
            ->toMatch('/<input[^>]*id="prerequisite-'.$this->c->id.'"[^>]*\sdisabled[\s>=]/')
            ->not->toMatch('/<input[^>]*id="prerequisite-'.$this->d->id.'"[^>]*\sdisabled[\s>=]/')
            ->toContain('Elle dépend déjà de cette leçon.');
        expect($this->graph->dependentsOf($this->a))->toEqualCanonicalizing([$this->b->id, $this->c->id]);
    });

    it('saves the ticked lessons from the editor form and confirms it', function () {
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $this->from(route('teaching.lessons.edit', $this->d))
            ->put(route('lessons.prerequisites.update', $this->d), ['prerequisite_ids' => [$this->a->id, $this->c->id]])
            ->assertRedirect(route('teaching.lessons.edit', $this->d))
            ->assertSessionHas('toast', 'Prérequis enregistrés.');

        expect($this->d->prerequisites()->pluck('lessons.id')->all())->toEqualCanonicalizing([$this->a->id, $this->c->id]);
    });

    it('removes every prerequisite when the form is sent with no box ticked', function () {
        $this->graph->sync($this->d, [$this->a->id, $this->b->id]);
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $this->from(route('teaching.lessons.edit', $this->d))
            ->put(route('lessons.prerequisites.update', $this->d))
            ->assertRedirect(route('teaching.lessons.edit', $this->d))
            ->assertSessionHasNoErrors();

        expect($this->d->prerequisites()->count())->toBe(0);
    });

    it('still asks a JSON client for the list', function () {
        $this->actingAs($this->teacher);

        $this->withSession(['current_organization_id' => $this->organization->id])
            ->putJson(route('lessons.prerequisites.update', $this->d), [])
            ->assertJsonValidationErrors('prerequisite_ids');
    });

    it('shows the cycle on the editor when the form would close one', function () {
        $this->graph->sync($this->a, [$this->b->id]);
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $this->from(route('teaching.lessons.edit', $this->b))
            ->followingRedirects()
            ->put(route('lessons.prerequisites.update', $this->b), ['prerequisite_ids' => [$this->a->id]])
            ->assertOk()
            ->assertSee('Ces prérequis créeraient un cycle : B → A → B.');

        expect($this->b->prerequisites()->count())->toBe(0);
    });

    it('shows on the editor an error about a single lesson of the list', function () {
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $this->from(route('teaching.lessons.edit', $this->d))
            ->followingRedirects()
            ->put(route('lessons.prerequisites.update', $this->d), ['prerequisite_ids' => ['not-a-uuid']])
            ->assertOk()
            ->assertSee('Le champ prérequis est invalide.');
    });

    it('tells the teacher to add lessons when the course has only this one', function () {
        $course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
        $only = Lesson::factory()->for($course)->create();
        $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);

        $this->get(route('teaching.lessons.edit', $only))
            ->assertOk()
            ->assertSee('Ajoutez d’autres leçons au cours', false)
            ->assertDontSee('Enregistrer les prérequis');
    });
});
