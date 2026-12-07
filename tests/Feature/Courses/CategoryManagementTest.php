<?php

use App\Models\Category;
use App\Models\Course;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->admin = User::factory()->create();
    Membership::factory()->admin()->for($this->organization)->for($this->admin)->create();
});

it('lets an admin create a category in their organisation', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.categories.store'), ['name' => 'Développement web'])
        ->assertSessionHasNoErrors();

    expect(Category::sole())
        ->slug->toBe('developpement-web')
        ->organization_id->toBe($this->organization->id);
});

it('forbids a teacher to manage categories', function () {
    $teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($teacher)->create();

    $this->actingAs($teacher)
        ->post(route('admin.categories.store'), ['name' => 'Développement web'])
        ->assertForbidden();
});

it('refuses two categories with the same name', function () {
    Category::factory()->for($this->organization)->create(['name' => 'Web', 'slug' => 'web']);

    $this->actingAs($this->admin)
        ->post(route('admin.categories.store'), ['name' => 'web'])
        ->assertSessionHasErrors('slug');
});

it('keeps the courses when their category is deleted', function () {
    $category = Category::factory()->for($this->organization)->create();
    $course = Course::factory()->for($this->organization)->create(['category_id' => $category->id]);

    $this->actingAs($this->admin)->delete(route('admin.categories.destroy', $category));

    expect(Category::count())->toBe(0)
        ->and($course->refresh()->category_id)->toBeNull();
});
