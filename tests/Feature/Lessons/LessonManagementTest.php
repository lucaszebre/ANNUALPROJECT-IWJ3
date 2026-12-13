<?php

use App\Actions\Lessons\DeleteLesson;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\CurrentOrganization;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
});

it('adds a lesson at the end of the course', function () {
    Lesson::factory()->count(2)->for($this->course)->create();

    $this->actingAs($this->teacher)
        ->post(route('lessons.store', $this->course), ['title' => 'Les tableaux', 'content' => '# Bonjour'])
        ->assertSessionHasNoErrors();

    expect(Lesson::where('title', 'Les tableaux')->sole())
        ->position->toBe(3)
        ->organization_id->toBe($this->organization->id);
});

it('requires a title', function () {
    $this->actingAs($this->teacher)
        ->post(route('lessons.store', $this->course), ['title' => ''])
        ->assertSessionHasErrors('title');
});

it('edits a lesson', function () {
    $lesson = Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)
        ->put(route('lessons.update', $lesson), ['title' => 'Nouveau titre', 'content' => 'Texte'])
        ->assertSessionHasNoErrors();

    expect($lesson->refresh())->title->toBe('Nouveau titre')->content->toBe('Texte');
});

it('forbids another teacher and a student to edit the lessons', function () {
    $lesson = Lesson::factory()->for($this->course)->create();

    $otherTeacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($otherTeacher)->create();
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();

    foreach ([$otherTeacher, $student] as $user) {
        $this->actingAs($user)->post(route('lessons.store', $this->course), ['title' => 'Intrus'])->assertForbidden();
        $this->actingAs($user)->put(route('lessons.update', $lesson), ['title' => 'Intrus'])->assertForbidden();
        $this->actingAs($user)->delete(route('lessons.destroy', $lesson))->assertForbidden();
    }

    expect(Lesson::count())->toBe(1);
});

it('lets an admin of the organisation add a lesson to any course', function () {
    $admin = User::factory()->create();
    Membership::factory()->admin()->for($this->organization)->for($admin)->create();

    $this->actingAs($admin)
        ->post(route('lessons.store', $this->course), ['title' => 'Ajout admin'])
        ->assertSessionHasNoErrors();

    expect($this->course->lessons()->count())->toBe(1);
});

it('does not find a lesson of another organisation', function () {
    $foreign = Lesson::factory()->for(Course::factory()->for(Organization::factory()))->create();

    $this->actingAs($this->teacher)
        ->put(route('lessons.update', $foreign), ['title' => 'Piraté'])
        ->assertNotFound();
});

it('closes the gap in the positions after a deletion', function () {
    [$first, $second, $third] = Lesson::factory()->count(3)->for($this->course)->create();

    $this->actingAs($this->teacher)->delete(route('lessons.destroy', $second))->assertSessionHasNoErrors();

    expect($this->course->lessons()->pluck('position', 'id')->all())
        ->toBe([$first->id => 1, $third->id => 2]);
});

it('refuses to delete the last lesson of a published course', function () {
    $course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    $lesson = Lesson::factory()->for($course)->create();

    $this->actingAs($this->teacher)
        ->delete(route('lessons.destroy', $lesson))
        ->assertSessionHasErrors('lesson');

    expect(Lesson::whereKey($lesson->id)->exists())->toBeTrue();
});

it('deletes the last lesson of a draft course', function () {
    $lesson = Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)->delete(route('lessons.destroy', $lesson))->assertSessionHasNoErrors();

    expect(Lesson::count())->toBe(0);
});

it('deletes with the current position when the lesson was moved after it was loaded', function () {
    [$first, $second, $third] = Lesson::factory()->count(3)->for($this->course)->create();
    // A reorder moves $third to the front; the loaded $third still says position 3.
    $this->actingAs($this->teacher)
        ->put(route('lessons.reorder', $this->course), ['lessons' => [$third->id, $first->id, $second->id]])
        ->assertSessionHasNoErrors();

    app(CurrentOrganization::class)->within(
        $this->organization->id,
        fn () => app(DeleteLesson::class)->handle($third),
    );

    // With the stale position, nothing would shift and position 1 would stay empty.
    expect($this->course->lessons()->orderBy('position')->pluck('position', 'id')->all())
        ->toBe([$first->id => 1, $second->id => 2]);
});
