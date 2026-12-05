<?php

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()
        ->published()
        ->for($this->organization)
        ->create(['owner_id' => $this->teacher->id]);

    $this->firstLesson = Lesson::factory()->for($this->course)->create([
        'content' => 'First lesson content.',
    ]);
    $this->lesson = Lesson::factory()->for($this->course)->create([
        'content' => '## Lesson content',
    ]);
    $this->lastLesson = Lesson::factory()->for($this->course)->create([
        'content' => 'Last lesson content.',
    ]);
});

it('shows lesson content and navigation to the adjacent lessons', function () {
    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('<h2>Lesson content</h2>', false)
        ->assertSee(route('lessons.show', $this->firstLesson))
        ->assertSee(route('lessons.show', $this->lastLesson));
});

it('records a student lesson completion and allows repeating the request', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $this->course->students()->attach($student);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertRedirect(route('lessons.show', $this->lesson))
        ->assertSessionHas('status', 'lesson-completed');

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertRedirect(route('lessons.show', $this->lesson));

    $this->assertDatabaseHas('lesson_completions', [
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
        'source' => 'manual',
    ]);

    expect($student->completedLessons()->whereKey($this->lesson->id)->count())->toBe(1);
});

it('does not complete a lesson from another organization', function () {
    $otherOrganization = Organization::factory()->create();
    $otherOwner = User::factory()->create();
    Membership::factory()->teacher()->for($otherOrganization)->for($otherOwner)->create();
    $otherCourse = Course::factory()
        ->published()
        ->for($otherOrganization)
        ->create(['owner_id' => $otherOwner->id]);
    $otherLesson = Lesson::factory()->for($otherCourse)->create();

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $otherLesson))
        ->assertNotFound();

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $this->teacher->id,
        'lesson_id' => $otherLesson->id,
    ]);
});

it('does not allow a student who is not enrolled to view or complete a lesson', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertForbidden();

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertForbidden();

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
    ]);
});
