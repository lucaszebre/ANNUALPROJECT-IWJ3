<?php

use App\Enums\CodeLanguage;
use App\Enums\SubmissionStatus;
use App\Jobs\RunSubmission;
use App\Livewire\ExerciseEditor;
use App\Livewire\ExerciseForm;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->organization = Organization::factory()->create(['code_runs_quota_monthly' => 1000]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    $this->lesson = Lesson::factory()->for($this->course)->create(['title' => 'Les boucles']);

    // Like a real request: the organisation is selected (develop's policies require it).
    app(CurrentOrganization::class)->set($this->organization->id);
    $this->actingAs($this->teacher)->withSession(['current_organization_id' => $this->organization->id]);
});

function exerciseForm(): Testable
{
    return Livewire::test(ExerciseForm::class, ['lesson' => test()->lesson]);
}

/**
 * A filled-in form: sum of two integers, one visible and one hidden test.
 */
function filledExerciseForm(): Testable
{
    return exerciseForm()
        ->set('statement', 'Affichez la somme de deux entiers.')
        ->set('starterCode', "a, b = map(int, input().split())\n")
        ->set('solutionCode', "a, b = map(int, input().split())\nprint(a + b)\n")
        ->set('tests', [
            ['id' => null, 'name' => 'Petits nombres', 'stdin' => "1 2\n", 'expected_stdout' => "3\n", 'is_hidden' => false],
            ['id' => null, 'name' => 'Grands nombres', 'stdin' => "424242 1\n", 'expected_stdout' => "424243\n", 'is_hidden' => true],
        ]);
}

/**
 * Each `docker run` prints the next output (exit code 0).
 *
 * @param  list<string>  $outputs
 */
function fakeReferenceOutputs(array $outputs): void
{
    Process::fake(function (PendingProcess $process) use (&$outputs) {
        $isRun = is_array($process->command) && ($process->command[1] ?? null) === 'run';

        return $isRun ? Process::result(array_shift($outputs) ?? '') : Process::result();
    });
}

/**
 * What the sandbox worker does: grades the queued reference run.
 */
function gradeReferenceRun(Testable $form): Testable
{
    RunSubmission::dispatchSync(Submission::query()->where('is_reference', true)->latest()->firstOrFail());

    return $form->call('$refresh');
}

/**
 * Creates fixtures of another organisation: the tenancy trait refuses them in the current one.
 *
 * @template T
 *
 * @param  callable(): T  $create
 * @return T
 */
function inAnotherOrganization(callable $create): mixed
{
    $organization = app(CurrentOrganization::class);
    $current = $organization->id();
    $organization->forget();

    try {
        return $create();
    } finally {
        $organization->set($current);
    }
}

// Access

it('opens the exercise page for the owner of the course and an admin only', function () {
    $this->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.exercise.edit', $this->lesson))
        ->assertOk()
        ->assertSee('Exercice de « Les boucles »', false)
        ->assertSeeLivewire(ExerciseForm::class);

    $admin = User::factory()->create();
    Membership::factory()->admin()->for($this->organization)->for($admin)->create();
    $this->actingAs($admin)->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.exercise.edit', $this->lesson))
        ->assertOk();
});

it('refuses other teachers and students', function (string $role) {
    $user = User::factory()->create();
    Membership::factory()->for($this->organization)->for($user)->create(['role' => $role]);
    $this->course->students()->attach($user);

    $this->actingAs($user)->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.exercise.edit', $this->lesson))
        ->assertForbidden();

    $this->actingAs($user);
    Livewire::test(ExerciseForm::class, ['lesson' => $this->lesson])->assertForbidden();
})->with(['teacher', 'student']);

it('gives a 404 on a lesson of another organisation', function () {
    $other = inAnotherOrganization(fn () => Lesson::factory()->for(Course::factory()->for(Organization::factory()))->create());

    $this->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.exercise.edit', $other))
        ->assertNotFound();
});

it('checks the rights again on every action', function () {
    $form = filledExerciseForm();

    $this->course->update(['owner_id' => User::factory()->create()->id]);

    $form->call('save')->assertForbidden();
    expect(Exercise::query()->exists())->toBeFalse();
});

// Saving

it('creates the exercise of the lesson with its tests in order', function () {
    filledExerciseForm()
        ->set('language', 'javascript')
        ->set('timeLimitMs', 1500)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    $exercise = Exercise::query()->sole();

    expect($exercise->lesson_id)->toBe($this->lesson->id)
        ->and($exercise->organization_id)->toBe($this->organization->id)
        ->and($exercise->language)->toBe(CodeLanguage::JavaScript)
        ->and($exercise->time_limit_ms)->toBe(1500)
        ->and($exercise->solution_code)->toContain('print(a + b)')
        ->and($exercise->tests->pluck('name')->all())->toBe(['Petits nombres', 'Grands nombres'])
        ->and($exercise->tests->pluck('position')->all())->toBe([1, 2])
        ->and($exercise->tests->pluck('is_hidden')->all())->toBe([false, true])
        ->and($exercise->content_changed_at)->not->toBeNull();
});

it('loads an existing exercise into the form', function () {
    $exercise = Exercise::factory()->for($this->lesson)->create(['statement' => 'Énoncé existant']);
    ExerciseTest::factory()->hidden()->for($exercise)->create(['position' => 1, 'name' => 'Caché', 'expected_stdout' => "secret\n"]);

    exerciseForm()
        ->assertSet('statement', 'Énoncé existant')
        ->assertSet('solutionCode', $exercise->solution_code)
        ->assertSet('tests.0.name', 'Caché')
        ->assertSet('tests.0.is_hidden', true);
});

it('validates the exercise', function (array $changes, string $error) {
    $form = filledExerciseForm();

    foreach ($changes as $property => $value) {
        $form->set($property, $value);
    }

    $form->call('save')->assertHasErrors($error);
    expect(Exercise::query()->exists())->toBeFalse();
})->with([
    'no statement' => [['statement' => ''], 'statement'],
    'no solution' => [['solutionCode' => ''], 'solutionCode'],
    'unknown language' => [['language' => 'cobol'], 'language'],
    'time limit too high' => [['timeLimitMs' => 60000], 'timeLimitMs'],
    'memory too low' => [['memoryLimitMb' => 1], 'memoryLimitMb'],
    'no test' => [['tests' => []], 'tests'],
    'test without expected output' => [['tests.0.expected_stdout' => ''], 'tests.0.expected_stdout'],
    'solution over the sandbox limit' => [['solutionCode' => str_repeat('é', 40 * 1024)], 'solutionCode'],
]);

it('refuses more tests than fit in the grading time budget', function () {
    $tests = array_map(fn (int $i) => [
        'id' => null, 'name' => "Test {$i}", 'stdin' => '', 'expected_stdout' => "{$i}\n", 'is_hidden' => false,
    ], range(1, 6));

    // 10 s + 3 s of start-up per test: 75 s fit 5 tests.
    filledExerciseForm()->set('timeLimitMs', 10000)->set('tests', $tests)
        ->call('save')
        ->assertHasErrors('tests');

    filledExerciseForm()->set('timeLimitMs', 2000)->set('tests', $tests)
        ->call('save')
        ->assertHasNoErrors();
});

it('updates tests in place, so the students keep their results', function () {
    filledExerciseForm()->call('save');
    $exercise = Exercise::query()->sole();
    [$first, $second] = $exercise->tests->all();

    $submission = Submission::factory()->for($exercise)->create();
    $result = $submission->results()->create(['exercise_test_id' => $first->id, 'passed' => true]);

    // Rename the first test, drop the second, add a new one.
    exerciseForm()
        ->set('tests.0.name', 'Renommé')
        ->call('removeTest', 1)
        ->call('addTest')
        ->set('tests.1.expected_stdout', "0\n")
        ->call('save')
        ->assertHasNoErrors();

    $tests = $exercise->tests()->get();

    expect($tests)->toHaveCount(2)
        ->and($tests[0]->id)->toBe($first->id)
        ->and($tests[0]->name)->toBe('Renommé')
        ->and($tests[1]->id)->not->toBe($second->id)
        ->and(ExerciseTest::query()->whereKey($second->id)->exists())->toBeFalse()
        ->and($result->fresh())->not->toBeNull();
});

it('reorders tests', function () {
    filledExerciseForm()->call('save');

    exerciseForm()->call('moveTest', 1, -1)->call('save');

    expect(Exercise::query()->sole()->tests->pluck('name')->all())->toBe(['Grands nombres', 'Petits nombres']);
});

it('never edits a test of another exercise, whatever id the browser sends', function () {
    [$foreignExercise, $foreign] = inAnotherOrganization(function () {
        $exercise = Exercise::factory()->for(Lesson::factory()->for(Course::factory()->for(Organization::factory())))->create();

        return [$exercise, ExerciseTest::factory()->for($exercise)->create(['position' => 1, 'name' => 'Pas à vous', 'expected_stdout' => "x\n"])];
    });

    filledExerciseForm()->set('tests.0.id', $foreign->id)->call('save')->assertHasNoErrors();

    $foreign->refresh();

    expect($foreign->name)->toBe('Pas à vous')
        ->and($foreign->exercise_id)->toBe($foreignExercise->id)
        ->and(Exercise::query()->where('lesson_id', $this->lesson->id)->sole()->tests)->toHaveCount(2);
});

// Running the reference solution

it('queues the saved reference solution as a reference run', function () {
    Queue::fake();

    filledExerciseForm()->call('saveAndRun')->assertHasNoErrors();

    $run = Submission::query()->sole();

    expect($run->is_reference)->toBeTrue()
        ->and($run->user_id)->toBe($this->teacher->id)
        ->and($run->code)->toBe("a, b = map(int, input().split())\nprint(a + b)\n")
        ->and($run->status)->toBe(SubmissionStatus::Queued);

    Queue::assertPushed(RunSubmission::class, fn (RunSubmission $job) => $job->submission->is($run));
});

it('lets a teacher create an exercise whose reference solution passes all tests', function () {
    fakeReferenceOutputs(["3\n", "424243\n"]);

    gradeReferenceRun(filledExerciseForm()->call('saveAndRun')->assertSee('En attente d’un exécuteur'))
        ->assertSee('2 / 2 tests réussis')
        ->assertSee('La solution réussit tous les tests');

    $exercise = Exercise::query()->sole();

    expect($exercise->isSolutionVerified())->toBeTrue()
        ->and($exercise->latestReferenceRun->status)->toBe(SubmissionStatus::Passed)
        // A reference run validates no lesson.
        ->and(DB::table('lesson_completions')->count())->toBe(0);
});

it('shows the teacher why the solution fails, hidden tests included', function () {
    fakeReferenceOutputs(["3\n", "243\n"]);

    gradeReferenceRun(filledExerciseForm()->call('saveAndRun'))
        ->assertSee('1 / 2 tests réussis')
        ->assertSee('Grands nombres')
        ->assertSee('424243')
        ->assertSee('243')
        ->assertDontSee('La solution réussit tous les tests');

    expect(Exercise::query()->sole()->isSolutionVerified())->toBeFalse();
});

it('marks a passing solution as outdated once the tests change', function () {
    fakeReferenceOutputs(["3\n", "424243\n"]);
    gradeReferenceRun(filledExerciseForm()->call('saveAndRun'));

    $this->travel(1)->seconds();

    exerciseForm()
        ->set('tests.1.expected_stdout', "999\n")
        ->call('save')
        ->assertSee('L’exercice a changé depuis')
        ->assertDontSee('La solution réussit tous les tests');

    expect(Exercise::query()->sole()->isSolutionVerified())->toBeFalse();
});

it('keeps a passing solution verified when saving without changes', function () {
    fakeReferenceOutputs(["3\n", "424243\n"]);
    gradeReferenceRun(filledExerciseForm()->call('saveAndRun'));

    $this->travel(1)->seconds();
    exerciseForm()->call('save');

    expect(Exercise::query()->sole()->isSolutionVerified())->toBeTrue();
});

it('saves nothing when a reference run is still pending, and says so', function () {
    Queue::fake();
    filledExerciseForm()->call('saveAndRun');

    // A second tab: the button there is not disabled.
    exerciseForm()->set('statement', 'Énoncé modifié dans un autre onglet.')->call('saveAndRun')
        ->assertHasErrors('code')
        ->assertSee('rien n’a été enregistré');

    expect(Exercise::query()->sole()->statement)->toBe('Affichez la somme de deux entiers.')
        ->and(Submission::query()->count())->toBe(1);
});

it('runs one reference run at a time and counts it in the quota', function () {
    Queue::fake();
    filledExerciseForm()->call('saveAndRun');

    exerciseForm()->call('saveAndRun')->assertHasErrors('code');

    Submission::query()->update(['status' => SubmissionStatus::Passed]);
    $this->organization->update(['code_runs_quota_monthly' => 1]);

    exerciseForm()->call('saveAndRun')->assertHasErrors('code');
    expect(Submission::query()->count())->toBe(1);
});

it('keeps reference runs out of the student editor', function () {
    fakeReferenceOutputs(["3\n", "424243\n"]);
    gradeReferenceRun(filledExerciseForm()->call('saveAndRun'));
    $exercise = Exercise::query()->sole();

    // The teacher previews the student side: the starter code, not the solution.
    Livewire::test(ExerciseEditor::class, ['exercise' => $exercise])
        ->assertSet('code', "a, b = map(int, input().split())\n")
        ->assertSet('submissionId', null)
        ->assertDontSee('print(a + b)');
});

it('does not break when a limit field is emptied', function (string $property, string $column, int $default) {
    // Livewire keeps the previous value of an emptied number field; the save must not crash.
    filledExerciseForm()->set($property, '')->call('save')->assertOk();

    expect(Exercise::query()->sole()->{$column})->toBe($default);
})->with([
    ['timeLimitMs', 'time_limit_ms', 2000],
    ['memoryLimitMb', 'memory_limit_mb', 128],
]);

it('does not complete the lesson when a reference run passes', function () {
    // Enrolled, so only is_reference keeps the passing run from completing the lesson.
    $this->course->students()->attach($this->teacher);
    $exercise = Exercise::factory()->for($this->lesson)->create();

    Submission::factory()->for($exercise)->for($this->teacher)->create(['is_reference' => true, 'status' => SubmissionStatus::Passed]);
    expect($this->teacher->completedLessons()->count())->toBe(0);

    Submission::factory()->for($exercise)->for($this->teacher)->create(['status' => SubmissionStatus::Passed]);
    expect($this->teacher->completedLessons()->count())->toBe(1);
});

it('links the lesson editor to its exercise', function () {
    $this->get(route('teaching.lessons.edit', $this->lesson))
        ->assertOk()
        ->assertSee('Ajouter un exercice')
        ->assertSee(route('lessons.exercise.edit', $this->lesson));

    $exercise = Exercise::factory()->for($this->lesson)->create();
    ExerciseTest::factory()->count(2)->sequence(['position' => 1], ['position' => 2])->for($exercise)->create();

    $this->get(route('teaching.lessons.edit', $this->lesson))
        ->assertOk()
        ->assertSee('Modifier l’exercice')
        ->assertSee('2 tests · Python');
});
