<?php

use App\Enums\CourseStatus;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Submission;
use App\Models\User;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->published()->for($this->organization)
        ->create(['owner_id' => $this->teacher->id, 'title' => 'Python pour débuter']);
    $this->lessons = Lesson::factory()->count(4)->for($this->course)->create();

    $this->student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($this->student)->create();
    $this->course->students()->attach($this->student);

    $this->asStudent = fn () => $this->actingAs($this->student)
        ->withSession(['current_organization_id' => $this->organization->id]);
});

it('undoes a manual completion', function () {
    $lesson = $this->lessons[0];

    ($this->asStudent)()->post(route('lessons.complete', $lesson));
    ($this->asStudent)()->get(route('lessons.show', $lesson))->assertSee('Marquer comme non terminée');

    ($this->asStudent)()
        ->delete(route('lessons.uncomplete', $lesson))
        ->assertRedirect(route('lessons.show', $lesson));

    $this->assertDatabaseMissing('lesson_completions', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id]);
    ($this->asStudent)()->get(route('lessons.show', $lesson))->assertSee('Marquer comme terminée');
});

it('keeps a completion earned by passing an exercise when undoing', function () {
    $lesson = $this->lessons[0];
    $exercise = Exercise::factory()->for($lesson)->create();
    Submission::factory()->for($exercise)->for($this->student)->create(['status' => SubmissionStatus::Passed]);

    ($this->asStudent)()->delete(route('lessons.uncomplete', $lesson))->assertForbidden();

    $this->assertDatabaseHas('lesson_completions', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id, 'source' => 'exercise']);
});

it('completes a lesson when a submission passes, not when it fails', function () {
    $lesson = $this->lessons[1];
    $exercise = Exercise::factory()->for($lesson)->create();

    $submission = Submission::factory()->for($exercise)->for($this->student)->create();
    $submission->update(['status' => SubmissionStatus::Failed]);
    $this->assertDatabaseMissing('lesson_completions', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id]);

    $submission->update(['status' => SubmissionStatus::Passed]);
    $this->assertDatabaseHas('lesson_completions', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id, 'source' => 'exercise']);
});

it('completes a lesson when a quiz attempt passes, not when it fails', function () {
    $lesson = $this->lessons[2];
    $quiz = Quiz::factory()->for($lesson)->create();

    QuizAttempt::factory()->for($quiz)->for($this->student)->create(['score_percent' => 40, 'passed' => false]);
    $this->assertDatabaseMissing('lesson_completions', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id]);

    QuizAttempt::factory()->for($quiz)->for($this->student)->create(['score_percent' => 90, 'passed' => true]);
    $this->assertDatabaseHas('lesson_completions', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id, 'source' => 'quiz']);
});

it('does not record a completion for a user who is not enrolled', function () {
    $exercise = Exercise::factory()->for($this->lessons[0])->create();
    Submission::factory()->for($exercise)->for($this->teacher)->create(['status' => SubmissionStatus::Passed]);

    $this->assertDatabaseMissing('lesson_completions', ['user_id' => $this->teacher->id]);
});

it('does not let a student mark an exercise or quiz lesson complete by hand', function () {
    $exerciseLesson = $this->lessons[0];
    Exercise::factory()->for($exerciseLesson)->create();
    $quizLesson = $this->lessons[1];
    Quiz::factory()->for($quizLesson)->create();

    ($this->asStudent)()->get(route('lessons.show', $exerciseLesson))
        ->assertOk()
        ->assertDontSee('Marquer comme terminée')
        ->assertSee('Réussissez l’exercice pour terminer cette leçon.');

    ($this->asStudent)()->post(route('lessons.complete', $exerciseLesson))->assertForbidden();
    ($this->asStudent)()->post(route('lessons.complete', $quizLesson))->assertForbidden();

    $this->assertDatabaseMissing('lesson_completions', ['user_id' => $this->student->id]);
});

it('features the course in progress on the learning page', function () {
    // An apostrophe is escaped in the page: the factory's random company names sometimes have one.
    $this->organization->update(['name' => "L'École du code"]);
    ($this->asStudent)()->post(route('lessons.complete', $this->lessons[0]));

    ($this->asStudent)()
        ->get(route('learning'))
        ->assertOk()
        ->assertViewHas('featured', fn ($course) => $course->is($this->course))
        ->assertSee('CONTINUER À APPRENDRE')
        ->assertSee('Python pour débuter')
        ->assertSee($this->lessons[1]->title.' · Leçon 02 sur 4')
        ->assertSee('1 leçon terminée · 25 %')
        ->assertSee('aria-valuenow="25"', false)
        ->assertSee('Reprendre ma leçon')
        ->assertSee('1 cours en cours')
        ->assertSee('Votre progression est enregistrée automatiquement dans votre organisation : '.$this->organization->name);
});

it('features the course completed most recently and lists the others as cards', function () {
    $other = Course::factory()->published()->for($this->organization)
        ->create(['owner_id' => $this->teacher->id, 'title' => 'SQL et PostgreSQL']);
    $otherLessons = Lesson::factory()->count(2)->for($other)->create();
    $other->students()->attach($this->student);

    $this->travel(-1)->days();
    ($this->asStudent)()->post(route('lessons.complete', $this->lessons[0]));
    $this->travelBack();
    ($this->asStudent)()->post(route('lessons.complete', $otherLessons[0]));

    ($this->asStudent)()->get(route('learning'))
        ->assertViewHas('featured', fn ($course) => $course->is($other))
        ->assertViewHas('others', fn ($others) => $others->pluck('id')->all() === [$this->course->id])
        ->assertSee('Vos autres cours')
        ->assertSee('1 / 4 leçons · 25 %')
        ->assertSee('2 cours en cours');
});

it('suggests the next exercises and quizzes of the featured course', function () {
    Exercise::factory()->for($this->lessons[1])->create();
    Quiz::factory()->for($this->lessons[2])->create();
    $this->lessons[3]->prerequisites()->attach($this->lessons[2]);
    Exercise::factory()->for($this->lessons[3])->create();

    ($this->asStudent)()->get(route('learning'))
        ->assertSee('Exercice · '.$this->lessons[1]->title)
        ->assertSee('Quiz · '.$this->lessons[2]->title)
        ->assertDontSee('Exercice · '.$this->lessons[3]->title);
});

it('keeps progress correct after completing, uncompleting and a teacher adding a lesson', function () {
    $percent = fn () => ($this->asStudent)()->get(route('learning'))->viewData('courses')
        ->firstWhere('id', $this->course->id)->progress_percent;

    foreach ($this->lessons as $lesson) {
        ($this->asStudent)()->post(route('lessons.complete', $lesson));
    }
    expect($percent())->toBe(100);
    ($this->asStudent)()->get(route('learning'))
        ->assertViewHas('featured', null)
        ->assertSee('1 cours terminé')
        ->assertSee('4 / 4 leçons · Terminé');

    ($this->asStudent)()->delete(route('lessons.uncomplete', $this->lessons[3]));
    expect($percent())->toBe(75);

    Lesson::factory()->for($this->course)->create();
    expect($percent())->toBe(60);

    ($this->asStudent)()->get(route('courses.show', $this->course))->assertSee('60 %');
});

it('shows an empty state when the student follows no course', function () {
    $this->course->students()->detach($this->student);

    ($this->asStudent)()->get(route('learning'))
        ->assertOk()
        ->assertSee('Vous ne suivez encore aucun cours')
        ->assertSee(route('catalog'));
});

it('only lists published courses of the current organisation', function () {
    $draft = Course::factory()->for($this->organization)
        ->create(['owner_id' => $this->teacher->id, 'status' => CourseStatus::Draft, 'title' => 'Brouillon secret']);
    $draft->students()->attach($this->student);

    $other = Organization::factory()->create();
    Membership::factory()->for($other)->for($this->student)->create();
    $otherCourse = Course::factory()->published()->for($other)
        ->create(['owner_id' => $this->teacher->id, 'title' => 'Cours ailleurs']);
    $otherCourse->students()->attach($this->student);

    ($this->asStudent)()->get(route('learning'))
        ->assertOk()
        ->assertSee('Python pour débuter')
        ->assertDontSee('Brouillon secret')
        ->assertDontSee('Cours ailleurs');
});

it('requires a signed-in user for the learning page', function () {
    $this->get(route('learning'))->assertRedirect(route('login'));
});
