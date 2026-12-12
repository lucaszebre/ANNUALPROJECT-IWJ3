<?php

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    [$this->a, $this->b, $this->c] = Lesson::factory()->count(3)->for($this->course)->create();
});

it('reorders the lessons of a course', function () {
    $this->actingAs($this->teacher)
        ->put(route('lessons.reorder', $this->course), ['lessons' => [$this->c->id, $this->a->id, $this->b->id]])
        ->assertSessionHasNoErrors();

    // RefreshDatabase never commits: check the deferred unique constraint now.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($this->course->lessons()->pluck('id')->all())->toBe([$this->c->id, $this->a->id, $this->b->id])
        ->and($this->course->lessons()->pluck('position')->all())->toBe([1, 2, 3]);
});

it('refuses a list that leaves a lesson out', function () {
    $this->actingAs($this->teacher)
        ->put(route('lessons.reorder', $this->course), ['lessons' => [$this->b->id, $this->a->id]])
        ->assertSessionHasErrors('lessons');

    expect($this->course->lessons()->pluck('id')->all())->toBe([$this->a->id, $this->b->id, $this->c->id]);
});

it('refuses a lesson of another course', function () {
    $intruder = Lesson::factory()->for(Course::factory()->for($this->organization))->create();

    $this->actingAs($this->teacher)
        ->put(route('lessons.reorder', $this->course), ['lessons' => [$this->a->id, $this->b->id, $intruder->id]])
        ->assertSessionHasErrors('lessons');
});

it('refuses the same lesson twice', function () {
    $this->actingAs($this->teacher)
        ->put(route('lessons.reorder', $this->course), ['lessons' => [$this->a->id, $this->a->id, $this->b->id]])
        ->assertSessionHasErrors('lessons.0');
});

it('forbids another teacher to reorder the lessons', function () {
    $other = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($other)->create();

    $this->actingAs($other)
        ->put(route('lessons.reorder', $this->course), ['lessons' => [$this->c->id, $this->b->id, $this->a->id]])
        ->assertForbidden();
});
