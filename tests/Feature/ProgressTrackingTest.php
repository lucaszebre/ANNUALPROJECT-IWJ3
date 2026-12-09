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

it('shows the enrolled courses with their progress on the learning page', function () {
    ($this->asStudent)()->post(route('lessons.complete', $this->lessons[0]));

    ($this->asStudent)()
        ->get(route('learning'))
        ->assertOk()
        ->assertSee('Python pour débuter')
        ->assertSee('1 leçon terminée sur 4')
        ->assertSee('aria-valuenow="25"', false)
        ->assertSee('Continuer');
});

it('keeps progress correct after completing, uncompleting and a teacher adding a lesson', function () {
    $percent = fn () => ($this->asStudent)()->get(route('learning'))->viewData('inProgress')
        ->merge(($this->asStudent)()->get(route('learning'))->viewData('finished'))
        ->firstWhere('id', $this->course->id)->progress_percent;

    foreach ($this->lessons as $lesson) {
        ($this->asStudent)()->post(route('lessons.complete', $lesson));
    }
    expect($percent())->toBe(100);
    ($this->asStudent)()->get(route('learning'))->assertSee('Terminés')->assertSee('Revoir le cours');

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
