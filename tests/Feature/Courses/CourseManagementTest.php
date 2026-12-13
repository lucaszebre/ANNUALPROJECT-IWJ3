<?php

use App\Enums\CourseStatus;
use App\Models\Category;
use App\Models\Course;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();
});

function memberOf(Organization $organization, string $role = 'student'): User
{
    $user = User::factory()->create();
    $factory = Membership::factory()->for($organization)->for($user);
    ($role === 'student' ? $factory : $factory->{$role}())->create();

    return $user;
}

it('creates a draft course owned by the teacher, in the current organisation', function () {
    $this->actingAs($this->teacher)
        ->post(route('courses.store'), ['title' => 'Découvrir PHP', 'status' => 'published'])
        ->assertSessionHasNoErrors();

    $course = Course::sole();
    expect($course)
        ->owner_id->toBe($this->teacher->id)
        ->organization_id->toBe($this->organization->id)
        ->slug->toBe('decouvrir-php')
        ->status->toBe(CourseStatus::Draft); // the "status" field of the form is ignored
});

it('gives a unique slug to two courses with the same title', function () {
    $this->actingAs($this->teacher);
    $this->post(route('courses.store'), ['title' => 'Découvrir PHP']);
    $this->post(route('courses.store'), ['title' => 'Découvrir PHP']);

    expect(Course::pluck('slug')->sort()->values()->all())->toBe(['decouvrir-php', 'decouvrir-php-2']);
});

it('forbids a student to create a course', function () {
    $this->actingAs(memberOf($this->organization))
        ->post(route('courses.store'), ['title' => 'Découvrir PHP'])
        ->assertForbidden();

    expect(Course::count())->toBe(0);
});

it('refuses a category of another organisation', function () {
    $foreign = Category::factory()->for(Organization::factory())->create();

    $this->actingAs($this->teacher)
        ->post(route('courses.store'), ['title' => 'Découvrir PHP', 'category_id' => $foreign->id])
        ->assertSessionHasErrors('category_id');
});

it('lets only the owner or an admin edit a course', function () {
    $course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);

    $this->actingAs(memberOf($this->organization, 'teacher'))
        ->put(route('courses.update', $course), ['title' => 'Piraté'])
        ->assertForbidden();

    $this->actingAs(memberOf($this->organization, 'admin'))
        ->put(route('courses.update', $course), ['title' => 'Revu par l’admin'])
        ->assertSessionHasNoErrors();

    expect($course->refresh()->title)->toBe('Revu par l’admin');
});

it('does not find a course of another organisation', function () {
    $foreign = Course::factory()->for(Organization::factory())->create();

    $this->actingAs($this->teacher)
        ->put(route('courses.update', $foreign), ['title' => 'Piraté'])
        ->assertNotFound();
});

it('soft deletes a course', function () {
    $course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);

    $this->actingAs($this->teacher)->delete(route('courses.destroy', $course));

    expect($course->refresh()->trashed())->toBeTrue();
});
