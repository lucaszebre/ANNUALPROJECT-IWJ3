<?php

use App\Actions\Courses\PublishCourse;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
});

it('refuses to publish a course without lessons', function () {
    expect(fn () => app(PublishCourse::class)->handle($this->course))
        ->toThrow(ValidationException::class);

    expect($this->course->refresh()->status)->toBe(CourseStatus::Draft);
});

it('publishes a course that has at least one lesson', function () {
    Lesson::factory()->for($this->course)->create();

    app(PublishCourse::class)->handle($this->course);

    expect($this->course->refresh())
        ->status->toBe(CourseStatus::Published)
        ->published_at->not->toBeNull();
});

it('shows the rule to the teacher who tries to publish an empty course', function () {
    $this->actingAs($this->teacher)
        ->post(route('courses.publish', $this->course))
        ->assertSessionHasErrors('course');

    expect($this->course->refresh()->status)->toBe(CourseStatus::Draft);
});

it('lets the owner publish then unpublish the course', function () {
    Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)->post(route('courses.publish', $this->course))->assertSessionHasNoErrors();
    expect($this->course->refresh()->status)->toBe(CourseStatus::Published);

    $this->actingAs($this->teacher)->delete(route('courses.unpublish', $this->course));
    expect($this->course->refresh())
        ->status->toBe(CourseStatus::Draft)
        ->published_at->toBeNull();
});

it('forbids another teacher to publish the course', function () {
    Lesson::factory()->for($this->course)->create();
    $other = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($other)->create();

    $this->actingAs($other)->post(route('courses.publish', $this->course))->assertForbidden();

    expect($this->course->refresh()->status)->toBe(CourseStatus::Draft);
});
