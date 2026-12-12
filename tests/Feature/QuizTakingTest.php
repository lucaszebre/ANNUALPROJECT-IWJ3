<?php

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizChoice;
use App\Models\QuizQuestion;
use App\Models\User;

beforeEach(function () {
    $this->organization = Organization::factory()->create();

    $this->teacher = User::factory()->create();

    Membership::factory()
        ->teacher()
        ->for($this->organization)
        ->for($this->teacher)
        ->create();

    $this->course = Course::factory()
        ->published()
        ->for($this->organization)
        ->create([
            'owner_id' => $this->teacher->id,
        ]);

    $this->lesson = Lesson::factory()
        ->for($this->course)
        ->create();

    $this->student = User::factory()->create();

    Membership::factory()
        ->for($this->organization)
        ->for($this->student)
        ->create();

    $this->course->students()->attach($this->student);

    $this->quiz = Quiz::factory()
        ->for($this->lesson)
        ->create([
            'pass_threshold_percent' => 70,
        ]);

    $this->question = QuizQuestion::factory()
        ->for($this->quiz)
        ->create([
            'position' => 1,
            'multiple' => false,
        ]);

    $this->correctChoice = QuizChoice::factory()
        ->for($this->question)
        ->correct()
        ->create([
            'label' => 'Bonne réponse',
        ]);

    $this->wrongChoice = QuizChoice::factory()
        ->for($this->question)
        ->create([
            'label' => 'Mauvaise réponse',
        ]);

    $this->asStudent = fn () => $this->actingAs($this->student)
        ->withSession([
            'current_organization_id' => $this->organization->id,
        ]);
});

it('displays the quiz to an enrolled student without exposing correct answers', function () {
    ($this->asStudent)()
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('Quiz de la leçon')
        ->assertSee('Bonne réponse')
        ->assertSee('Mauvaise réponse')
        ->assertDontSee('is_correct');
});

it('records a successful attempt and completes the lesson', function () {
    ($this->asStudent)()
        ->post(route('lessons.quiz.submit', $this->lesson), [
            'answers' => [
                $this->question->id => [
                    $this->correctChoice->id,
                ],
            ],
        ])
        ->assertRedirect(route('lessons.show', $this->lesson))
        ->assertSessionHas('quiz_result.score', 100)
        ->assertSessionHas('quiz_result.passed', true);

    $this->assertDatabaseHas('quiz_attempts', [
        'quiz_id' => $this->quiz->id,
        'user_id' => $this->student->id,
        'score_percent' => 100,
        'passed' => true,
    ]);

    $this->assertDatabaseHas('lesson_completions', [
        'user_id' => $this->student->id,
        'lesson_id' => $this->lesson->id,
        'source' => 'quiz',
    ]);
});

it('records a failed attempt without completing the lesson', function () {
    ($this->asStudent)()
        ->post(route('lessons.quiz.submit', $this->lesson), [
            'answers' => [
                $this->question->id => [
                    $this->wrongChoice->id,
                ],
            ],
        ])
        ->assertRedirect(route('lessons.show', $this->lesson))
        ->assertSessionHas('quiz_result.score', 0)
        ->assertSessionHas('quiz_result.passed', false);

    $this->assertDatabaseHas('quiz_attempts', [
        'quiz_id' => $this->quiz->id,
        'user_id' => $this->student->id,
        'score_percent' => 0,
        'passed' => false,
    ]);

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $this->student->id,
        'lesson_id' => $this->lesson->id,
    ]);
});

it('rejects a choice belonging to another question', function () {
    $secondQuestion = QuizQuestion::factory()
        ->for($this->quiz)
        ->create([
            'position' => 2,
        ]);

    $foreignChoice = QuizChoice::factory()
        ->for($secondQuestion)
        ->correct()
        ->create();

    $secondChoice = QuizChoice::factory()
        ->for($secondQuestion)
        ->create([
            'label' => 'Autre choix',
        ]);

    ($this->asStudent)()
        ->from(route('lessons.show', $this->lesson))
        ->post(route('lessons.quiz.submit', $this->lesson), [
            'answers' => [
                $this->question->id => [$foreignChoice->id],
                $secondQuestion->id => [$secondChoice->id],
            ],
        ])
        ->assertSessionHasErrors('answers');

    expect(QuizAttempt::count())->toBe(0);
});

it('rejects a submission with a missing answer', function () {
    ($this->asStudent)()
        ->from(route('lessons.show', $this->lesson))
        ->post(route('lessons.quiz.submit', $this->lesson), [
            'answers' => [],
        ])
        ->assertSessionHasErrors('answers');

    expect(QuizAttempt::count())->toBe(0);
});

it('does not allow a student who is not enrolled to submit a quiz', function () {
    $this->course->students()->detach($this->student);

    ($this->asStudent)()
        ->post(route('lessons.quiz.submit', $this->lesson), [
            'answers' => [
                $this->question->id => [
                    $this->correctChoice->id,
                ],
            ],
        ])
        ->assertForbidden();

    expect(QuizAttempt::count())->toBe(0);
});

it('does not pass a quiz when the exact score is below the threshold despite rounding', function () {
    $this->quiz->update([
        'pass_threshold_percent' => 67,
    ]);

    // Create two additional questions.
    $secondQuestion = QuizQuestion::factory()
        ->for($this->quiz)
        ->create([
            'position' => 2,
            'multiple' => false,
        ]);

    $thirdQuestion = QuizQuestion::factory()
        ->for($this->quiz)
        ->create([
            'position' => 3,
            'multiple' => false,
        ]);

    $secondCorrectChoice = QuizChoice::factory()
        ->for($secondQuestion)
        ->correct()
        ->create();

    $thirdWrongChoice = QuizChoice::factory()
        ->for($thirdQuestion)
        ->create();

    ($this->asStudent)()
        ->post(route('lessons.quiz.submit', $this->lesson), [
            'answers' => [
                $this->question->id => [
                    $this->correctChoice->id,
                ],
                $secondQuestion->id => [
                    $secondCorrectChoice->id,
                ],
                $thirdQuestion->id => [
                    $thirdWrongChoice->id,
                ],
            ],
        ])
        ->assertRedirect(route('lessons.show', $this->lesson))
        ->assertSessionHas('quiz_result.score', 67)
        ->assertSessionHas('quiz_result.passed', false);

    $this->assertDatabaseHas('quiz_attempts', [
        'quiz_id' => $this->quiz->id,
        'user_id' => $this->student->id,
        'score_percent' => 67,
        'passed' => false,
    ]);

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $this->student->id,
        'lesson_id' => $this->lesson->id,
    ]);
});
