<?php

use App\Enums\CourseStatus;
use App\Enums\VideoStatus;
use App\Models\Category;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Video;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->for($this->organization)->create([
        'owner_id' => $this->teacher->id,
        'title' => 'Découvrir PHP',
    ]);
});

// Not memberOf(): CourseManagementTest already declares it, and Pest loads every file.
function teachingMember(Organization $organization, string $role = 'student'): User
{
    $user = User::factory()->create();
    $factory = Membership::factory()->for($organization)->for($user);
    ($role === 'student' ? $factory : $factory->{$role}())->create();

    return $user;
}

// --- My courses -------------------------------------------------------------

it('lists the teacher’s own courses only', function () {
    Course::factory()->for($this->organization)->create([
        'owner_id' => teachingMember($this->organization, 'teacher')->id,
        'title' => 'Le cours d’un collègue',
    ]);

    $this->actingAs($this->teacher)
        ->get(route('teaching'))
        ->assertOk()
        ->assertSee('Découvrir PHP')
        ->assertDontSee('Le cours d’un collègue');
});

it('lists every course of the organisation to an admin', function () {
    Course::factory()->for($this->organization)->create([
        'owner_id' => teachingMember($this->organization, 'teacher')->id,
        'title' => 'Le cours d’un collègue',
    ]);

    $this->actingAs(teachingMember($this->organization, 'admin'))
        ->get(route('teaching'))
        ->assertOk()
        ->assertSee('Découvrir PHP')
        ->assertSee('Le cours d’un collègue');
});

it('shows the category of each course', function () {
    $this->course->update([
        'category_id' => Category::factory()->for($this->organization)->create(['name' => 'Back-end'])->id,
    ]);
    Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);

    $this->actingAs($this->teacher)
        ->get(route('teaching'))
        ->assertSee('Back-end')
        ->assertSee('Sans catégorie');
});

it('shows an empty state to a teacher without courses', function () {
    $this->actingAs(teachingMember($this->organization, 'teacher'))
        ->get(route('teaching'))
        ->assertOk()
        ->assertSee('Aucun cours pour l’instant');
});

// --- Access -----------------------------------------------------------------

it('forbids the teacher pages to a student', function (string $route) {
    $lesson = Lesson::factory()->for($this->course)->create();
    $parameters = [
        'teaching' => [],
        'teaching.courses.create' => [],
        'teaching.courses.edit' => [$this->course],
        'teaching.lessons.edit' => [$lesson],
    ][$route];

    $this->actingAs(teachingMember($this->organization))
        ->get(route($route, $parameters))
        ->assertForbidden();
})->with(['teaching', 'teaching.courses.create', 'teaching.courses.edit', 'teaching.lessons.edit']);

it('forbids another teacher to edit the course or its lessons', function () {
    $lesson = Lesson::factory()->for($this->course)->create();
    $other = teachingMember($this->organization, 'teacher');

    $this->actingAs($other)->get(route('teaching.courses.edit', $this->course))->assertForbidden();
    $this->actingAs($other)->get(route('teaching.lessons.edit', $lesson))->assertForbidden();
});

it('does not find a course from another organisation', function () {
    $foreign = Course::factory()->create(); // its own organization

    $this->actingAs($this->teacher)
        ->get(route('teaching.courses.edit', $foreign))
        ->assertNotFound();
});

it('redirects guests to the login page', function () {
    $this->get(route('teaching'))->assertRedirect(route('login'));
});

// --- Course editor ----------------------------------------------------------

it('shows the create form', function () {
    $this->actingAs($this->teacher)
        ->get(route('teaching.courses.create'))
        ->assertOk()
        ->assertSee('Nouveau cours');
});

it('shows the one-lesson rule on a course without lessons', function () {
    $this->actingAs($this->teacher)
        ->get(route('teaching.courses.edit', $this->course))
        ->assertOk()
        ->assertSee('au moins une leçon')
        ->assertSee('Publier le cours');
});

it('lists the lessons and hides the rule once the course has one', function () {
    Lesson::factory()->for($this->course)->create(['title' => 'Les variables']);

    $this->actingAs($this->teacher)
        ->get(route('teaching.courses.edit', $this->course))
        ->assertOk()
        ->assertSee('Les variables')
        ->assertDontSee('au moins une leçon');
});

it('offers to unpublish a published course', function () {
    $this->course->update(['status' => CourseStatus::Published, 'published_at' => now()]);
    Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)
        ->get(route('teaching.courses.edit', $this->course))
        ->assertSee('Repasser en brouillon');
});

// --- Redirects of the write routes -----------------------------------------

it('opens the course editor after creating a course', function () {
    $response = $this->actingAs($this->teacher)
        ->post(route('courses.store'), ['title' => 'Nouveau cours JS']);

    $course = Course::where('title', 'Nouveau cours JS')->sole();
    $response->assertRedirect(route('teaching.courses.edit', $course));
});

it('opens the lesson editor after adding a lesson', function () {
    $response = $this->actingAs($this->teacher)
        ->post(route('lessons.store', $this->course), ['title' => 'Les boucles']);

    $response->assertRedirect(route('teaching.lessons.edit', Lesson::sole()));
});

it('goes back to the course editor after deleting a lesson', function () {
    $lesson = Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)
        ->delete(route('lessons.destroy', $lesson))
        ->assertRedirect(route('teaching.courses.edit', $this->course));
});

it('goes back to my courses after deleting a course', function () {
    $this->actingAs($this->teacher)
        ->delete(route('courses.destroy', $this->course))
        ->assertRedirect(route('teaching'));
});

// --- Lesson editor ----------------------------------------------------------

it('shows the lesson editor with its Markdown', function () {
    $lesson = Lesson::factory()->for($this->course)->create([
        'title' => 'Les tableaux',
        'content' => '# Bonjour',
    ]);

    $this->actingAs($this->teacher)
        ->get(route('teaching.lessons.edit', $lesson))
        ->assertOk()
        ->assertSee('Les tableaux')
        ->assertSee('# Bonjour')
        ->assertDontSee('@js(', false);
});

it('previews Markdown as safe HTML', function () {
    $html = $this->actingAs($this->teacher)
        ->postJson(route('teaching.markdown-preview'), [
            'content' => "# Bonjour\n\n<script>alert(1)</script>\n\n[x](javascript:alert(1))",
        ])
        ->assertOk()
        ->json('html');

    expect($html)
        ->toContain('<h1>Bonjour</h1>')
        ->not->toContain('<script')
        ->not->toContain('javascript:');
});

it('forbids the Markdown preview to a student', function () {
    $this->actingAs(teachingMember($this->organization))
        ->postJson(route('teaching.markdown-preview'), ['content' => '# Bonjour'])
        ->assertForbidden();
});

// --- Video status -----------------------------------------------------------

it('gives the transcoding status to the course owner', function () {
    $lesson = Lesson::factory()->for($this->course)->create();
    Video::factory()->for($lesson)->create(['status' => VideoStatus::Processing]);

    $this->actingAs($this->teacher)
        ->getJson(route('lessons.video.show', $lesson))
        ->assertOk()
        ->assertJson(['status' => 'processing']);
});

it('answers 404 when the lesson has no video', function () {
    $lesson = Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)
        ->getJson(route('lessons.video.show', $lesson))
        ->assertNotFound();
});

it('hides the video status from another teacher', function () {
    $lesson = Lesson::factory()->for($this->course)->create();
    Video::factory()->for($lesson)->create();

    $this->actingAs(teachingMember($this->organization, 'teacher'))
        ->getJson(route('lessons.video.show', $lesson))
        ->assertForbidden();
});

// --- Acceptance criterion: build and publish a course end-to-end -----------

it('lets a teacher build and publish a course end-to-end', function () {
    $this->actingAs($this->teacher);

    $this->post(route('courses.store'), ['title' => 'Apprendre SQL', 'description' => 'Les bases.'])
        ->assertSessionHasNoErrors();
    $course = Course::where('title', 'Apprendre SQL')->sole();

    // Publishing without a lesson is refused.
    $this->post(route('courses.publish', $course))->assertSessionHasErrors('course');
    expect($course->refresh()->status)->toBe(CourseStatus::Draft);

    $this->post(route('lessons.store', $course), ['title' => 'SELECT'])->assertSessionHasNoErrors();
    $this->post(route('lessons.store', $course), ['title' => 'JOIN'])->assertSessionHasNoErrors();

    $select = Lesson::where('title', 'SELECT')->sole();
    $join = Lesson::where('title', 'JOIN')->sole();

    $this->put(route('lessons.update', $select), ['title' => 'SELECT', 'content' => '# Lire des lignes'])
        ->assertSessionHasNoErrors();
    $this->put(route('lessons.reorder', $course), ['lessons' => [$join->id, $select->id]])
        ->assertSessionHasNoErrors();

    $this->post(route('courses.publish', $course))->assertSessionHasNoErrors();

    expect($course->refresh()->status)->toBe(CourseStatus::Published)
        ->and($course->lessons->pluck('title')->all())->toBe(['JOIN', 'SELECT']);

    $this->get(route('catalog'))->assertSee('Apprendre SQL');
});

it('explains why the last lesson of a published course cannot be deleted', function () {
    $this->course->update(['status' => CourseStatus::Published, 'published_at' => now()]);
    $lesson = Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)
        ->from(route('teaching.lessons.edit', $lesson))
        ->followingRedirects()
        ->delete(route('lessons.destroy', $lesson))
        ->assertSee('Repassez-le en brouillon');
});
