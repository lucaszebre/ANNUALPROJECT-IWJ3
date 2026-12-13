<?php

use App\Enums\CompletionSource;
use App\Enums\SubmissionStatus;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\SubmissionResult;
use App\Models\User;
use App\Models\Video;
use App\Support\CourseAnalytics;
use Illuminate\Support\Facades\DB;

function analyticsMember(Organization $organization, ?string $role = null): User
{
    $user = User::factory()->create();
    $factory = Membership::factory()->for($organization)->for($user);
    ($role === null ? $factory : $factory->{$role}())->create();

    return $user;
}

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = analyticsMember($this->organization, 'teacher');
    $this->course = Course::factory()->published()->for($this->organization)->create([
        'owner_id' => $this->teacher->id,
        'title' => 'Débuter en Python',
    ]);
    $this->lesson = Lesson::factory()->for($this->course)->create(['position' => 1, 'title' => 'Les fonctions']);
    $this->exercise = Exercise::factory()->for($this->lesson)->create();
    $this->test = ExerciseTest::factory()->for($this->exercise)->create(['position' => 1, 'name' => '1 2']);

    $this->student = analyticsMember($this->organization);
    $this->course->students()->attach($this->student);
});

function analyticsSubmit(Exercise $exercise, User $user, SubmissionStatus $status, ?ExerciseTest $test = null): Submission
{
    $submission = Submission::factory()->for($exercise)->for($user)->create(['status' => $status]);

    if ($test) {
        SubmissionResult::factory()->for($submission)->create([
            'exercise_test_id' => $test->id,
            'passed' => $status === SubmissionStatus::Passed,
        ]);
    }

    return $submission;
}

it('computes failure rates over the enrolled students’ graded submissions only', function () {
    analyticsSubmit($this->exercise, $this->student, SubmissionStatus::Failed, $this->test);
    analyticsSubmit($this->exercise, $this->student, SubmissionStatus::Passed, $this->test);
    analyticsSubmit($this->exercise, $this->student, SubmissionStatus::Error);
    // Not enrolled: the teacher trying their own exercise is not a student failing it.
    analyticsSubmit($this->exercise, $this->teacher, SubmissionStatus::Failed, $this->test);

    [$row] = (new CourseAnalytics($this->course))->exercises();

    expect($row)
        ->graded->toBe(2)
        ->failed->toBe(1)
        ->errors->toBe(1)
        ->students->toBe(1)
        ->students_passed->toBe(1)
        ->failure_rate->toBe(0.5)
        ->average_attempts->toBe(2.0)
        ->and($row['tests'][0])->runs->toBe(2)->failed->toBe(1)->failure_rate->toBe(0.5);
});

it('leaves the teacher’s reference runs out, even when they are enrolled in their own course', function () {
    $this->course->students()->attach($this->teacher);
    analyticsSubmit($this->exercise, $this->student, SubmissionStatus::Passed, $this->test);
    analyticsSubmit($this->exercise, $this->teacher, SubmissionStatus::Failed, $this->test)->update(['is_reference' => true]);

    $analytics = new CourseAnalytics($this->course);
    [$row] = $analytics->exercises();

    expect($row)
        ->graded->toBe(1)
        ->failed->toBe(0)
        ->failure_rate->toBe(0.0)
        ->and($row['tests'][0])->runs->toBe(1)->failed->toBe(0)
        ->and($analytics->summary()['graded_submissions'])->toBe(1);
});

it('computes the completion of each lesson over the enrolled students', function () {
    $second = Lesson::factory()->for($this->course)->create(['position' => 2]);
    $other = analyticsMember($this->organization);
    $this->course->students()->attach($other);

    DB::table('lesson_completions')->insert([
        ['user_id' => $this->student->id, 'lesson_id' => $this->lesson->id, 'source' => CompletionSource::Manual->value, 'created_at' => now(), 'updated_at' => now()],
        ['user_id' => $other->id, 'lesson_id' => $this->lesson->id, 'source' => CompletionSource::Manual->value, 'created_at' => now(), 'updated_at' => now()],
        ['user_id' => $this->student->id, 'lesson_id' => $second->id, 'source' => CompletionSource::Manual->value, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $analytics = new CourseAnalytics($this->course);

    expect(collect($analytics->completion())->pluck('rate')->all())->toBe([1.0, 0.5])
        ->and($analytics->summary()['average_completion'])->toBe(0.75);
});

it('shows the teacher the analytics of their course', function () {
    analyticsSubmit($this->exercise, $this->student, SubmissionStatus::Failed, $this->test);
    $video = Video::factory()->ready()->for($this->lesson)->create(['duration_seconds' => 20]);
    DB::table('video_retention_stats')->insert([
        ['video_id' => $video->id, 'bucket_start_seconds' => 0, 'viewers' => 4, 'created_at' => now(), 'updated_at' => now()],
        ['video_id' => $video->id, 'bucket_start_seconds' => 10, 'viewers' => 1, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $this->actingAs($this->teacher)
        ->get(route('teaching.analytics'))
        ->assertOk()
        ->assertSee('Débuter en Python')
        ->assertSee('Décrochage de la vidéo « Les fonctions »')
        ->assertSee('25 % des spectateurs atteignent 0:10, la dernière partie de la vidéo')
        ->assertSee('sur les 180 derniers jours')
        ->assertSee('Taux d’échec par test');
});

it('lets an admin open any course of the organisation', function () {
    $this->actingAs(analyticsMember($this->organization, 'admin'))
        ->get(route('teaching.analytics', ['course' => $this->course]))
        ->assertOk()
        ->assertSee('Débuter en Python');
});

it('does not show another teacher’s course', function () {
    $this->actingAs(analyticsMember($this->organization, 'teacher'))
        ->get(route('teaching.analytics', ['course' => $this->course]))
        ->assertForbidden();
});

it('does not show a course of another organisation', function () {
    $other = Organization::factory()->create();
    $course = Course::factory()->for($other)->create(['owner_id' => analyticsMember($other, 'teacher')->id]);

    $this->actingAs($this->teacher)
        ->get(route('teaching.analytics', ['course' => $course]))
        ->assertNotFound();
});

it('does not let a student see analytics', function () {
    $this->actingAs($this->student)
        ->get(route('teaching.analytics'))
        ->assertForbidden();
});

it('answers not found for a malformed course id', function () {
    $this->actingAs($this->teacher)
        ->get(route('teaching.analytics', ['course' => 'abc']))
        ->assertNotFound();
});

it('opens on the course with the most students', function () {
    Course::factory()->published()->for($this->organization)->create([
        'owner_id' => $this->teacher->id,
        'title' => 'Algorithmique',
    ]);

    $this->actingAs($this->teacher)
        ->get(route('teaching.analytics'))
        ->assertOk()
        ->assertViewHas('course', fn (Course $course) => $course->is($this->course));
});
