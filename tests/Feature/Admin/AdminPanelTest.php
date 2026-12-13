<?php

use App\Enums\CommentStatus;
use App\Enums\CourseStatus;
use App\Enums\MemberRole;
use App\Livewire\Lessons\CommentModeration;
use App\Models\Category;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Models\Video;
use App\Support\CurrentOrganization;
use Livewire\Livewire;

beforeEach(function () {
    $this->organization = Organization::factory()->create(['name' => 'École Démo']);
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->admin = adminPanelMember($this->organization, 'admin', 'Alice Admin');
    $this->teacher = adminPanelMember($this->organization, 'teacher', 'Théo Teacher');
    $this->student = adminPanelMember($this->organization, 'student', 'Sam Student');

    $this->course = Course::factory()->published()->for($this->organization)->create([
        'owner_id' => $this->teacher->id,
        'title' => 'Découvrir Python',
    ]);
});

function adminPanelMember(Organization $organization, string $role, ?string $name = null): User
{
    $user = User::factory()->create($name ? ['name' => $name] : []);
    $factory = Membership::factory()->for($organization)->for($user);
    ($role === 'student' ? $factory : $factory->{$role}())->create();

    return $user;
}

function membershipOf(User $user, Organization $organization): Membership
{
    return Membership::query()->where('organization_id', $organization->id)->where('user_id', $user->id)->sole();
}

// --- Access -----------------------------------------------------------------

dataset('admin pages', ['admin', 'admin.users', 'admin.courses', 'admin.moderation', 'admin.categories']);

it('opens every admin page to an admin', function (string $route) {
    $this->actingAs($this->admin)->get(route($route))->assertOk();
})->with('admin pages');

it('refuses the admin pages to teachers and students', function (string $route) {
    $this->actingAs($this->teacher)->get(route($route))->assertForbidden();
    $this->actingAs($this->student)->get(route($route))->assertForbidden();
})->with('admin pages');

it('sends visitors to the login page', function () {
    $this->get(route('admin'))->assertRedirect(route('login'));
});

it('refuses the admin actions to a teacher', function () {
    $membership = membershipOf($this->student, $this->organization);

    $this->actingAs($this->teacher)
        ->put(route('admin.users.role', $membership->id), ['role' => 'admin'])
        ->assertForbidden();
    $this->actingAs($this->teacher)
        ->post(route('admin.users.suspend', $membership->id))
        ->assertForbidden();
    $this->actingAs($this->teacher)
        ->delete(route('admin.courses.destroy', $this->course), ['confirmation' => 'Découvrir Python'])
        ->assertForbidden();

    expect($membership->fresh()->role)->toBe(MemberRole::Student)
        ->and($membership->fresh()->suspended_at)->toBeNull()
        ->and($this->course->fresh()->trashed())->toBeFalse();
});

it('shows the admin link in the header to admins only', function () {
    $this->actingAs($this->admin)->get(route('teaching'))->assertSee('href="'.route('admin').'"', false);
    $this->actingAs($this->teacher)->get(route('teaching'))->assertDontSee('href="'.route('admin').'"', false);
});

// --- Overview ---------------------------------------------------------------

it('shows the organisation figures and quotas', function () {
    $this->organization->update(['code_runs_quota_monthly' => 2500]);

    $this->actingAs($this->admin)
        ->get(route('admin'))
        ->assertOk()
        ->assertSee('École Démo')
        ->assertSee('Exécutions de code / mois')
        ->assertSee('2 500');
});

it('shows how much of each quota the organisation has used', function () {
    $this->organization->update(['video_storage_quota_bytes' => 10 * 1024 ** 3, 'code_runs_quota_monthly' => 2500]);
    $lesson = Lesson::factory()->for($this->course)->create();
    Video::factory()->for($lesson)->create(['size_bytes' => (int) (1.5 * 1024 ** 3)]);
    // Another organisation's video does not count.
    Video::factory()->create(['size_bytes' => 3 * 1024 ** 3]);
    $exercise = Exercise::factory()->for($lesson)->create();
    Submission::factory()->count(3)->for($exercise)->create(['organization_id' => $this->organization->id]);

    $this->actingAs($this->admin)
        ->get(route('admin'))
        ->assertOk()
        ->assertSeeInOrder(['Stockage vidéo', '1.5 GB / 10 GB'])
        ->assertSeeInOrder(['Exécutions de code / mois', '3 / 2 500']);
});

// --- Users ------------------------------------------------------------------

it('lists the members of the organisation only', function () {
    adminPanelMember(Organization::factory()->create(), 'student', 'Olga Other');

    $this->actingAs($this->admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee(['Alice Admin', 'Théo Teacher', 'Sam Student'])
        ->assertDontSee('Olga Other');
});

it('filters the members by name, role and status', function () {
    membershipOf($this->student, $this->organization)->update(['suspended_at' => now()]);

    $this->actingAs($this->admin)->get(route('admin.users', ['q' => 'théo']))
        ->assertSee('Théo Teacher')->assertDontSee('Sam Student');

    $this->actingAs($this->admin)->get(route('admin.users', ['role' => 'student']))
        ->assertSee('Sam Student')->assertDontSee('Théo Teacher');

    $this->actingAs($this->admin)->get(route('admin.users', ['status' => 'suspended']))
        ->assertSee('Sam Student')->assertDontSee('Théo Teacher');
});

it('lets an admin change the role of a member', function () {
    $membership = membershipOf($this->student, $this->organization);

    $this->actingAs($this->admin)
        ->from(route('admin.users'))
        ->put(route('admin.users.role', $membership->id), ['role' => 'teacher'])
        ->assertRedirect(route('admin.users'))
        ->assertSessionHas('toast');

    expect($membership->fresh()->role)->toBe(MemberRole::Teacher);
});

it('shows how many courses each member teaches in the organisation', function () {
    Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    Course::factory()->for(Organization::factory())->create(['owner_id' => $this->teacher->id]);

    $this->actingAs($this->admin)
        ->get(route('admin.users'))
        ->assertSee('2 cours') // Découvrir Python and the draft, not the other organisation's
        ->assertSee('ne pourra plus modifier ses 2 cours', false);
});

it('warns that a demoted teacher’s courses are left to the admins', function () {
    $membership = membershipOf($this->teacher, $this->organization);

    $this->actingAs($this->admin)
        ->put(route('admin.users.role', $membership->id), ['role' => 'student'])
        ->assertSessionHas('toast', [
            'type' => 'warning',
            'message' => 'Théo Teacher est maintenant Étudiant. Son cours ne peut plus être modifié que par un administrateur.',
        ]);

    expect($membership->fresh()->role)->toBe(MemberRole::Student);
});

it('rejects an unknown role', function () {
    $membership = membershipOf($this->student, $this->organization);

    $this->actingAs($this->admin)
        ->put(route('admin.users.role', $membership->id), ['role' => 'owner'])
        ->assertSessionHasErrors('role');

    expect($membership->fresh()->role)->toBe(MemberRole::Student);
});

it('does not let an admin change their own role or suspend themselves', function () {
    $own = membershipOf($this->admin, $this->organization);

    $this->actingAs($this->admin)
        ->put(route('admin.users.role', $own->id), ['role' => 'student'])
        ->assertForbidden();
    $this->actingAs($this->admin)
        ->post(route('admin.users.suspend', $own->id))
        ->assertForbidden();

    expect($own->fresh()->role)->toBe(MemberRole::Admin)
        ->and($own->fresh()->suspended_at)->toBeNull();
});

it('gives a 404 for a member of another organisation', function () {
    $other = Organization::factory()->create();
    $membership = membershipOf(adminPanelMember($other, 'student'), $other);

    $this->actingAs($this->admin)
        ->put(route('admin.users.role', $membership->id), ['role' => 'admin'])
        ->assertNotFound();
    $this->actingAs($this->admin)
        ->post(route('admin.users.suspend', $membership->id))
        ->assertNotFound();

    expect($membership->fresh()->role)->toBe(MemberRole::Student);
});

it('suspends a member, who then loses access to the organisation', function () {
    $membership = membershipOf($this->student, $this->organization);

    $this->actingAs($this->admin)
        ->post(route('admin.users.suspend', $membership->id))
        ->assertSessionHas('toast');

    expect($membership->fresh()->suspended_at)->not->toBeNull()
        ->and($this->student->fresh()->roleIn($this->organization->id))->toBeNull();

    $this->actingAs($this->student)
        ->get(route('learning'))
        ->assertRedirect(route('organizations.select'));

    // The organisation is no longer offered after login either.
    $this->actingAs($this->student)
        ->post(route('organizations.select.store'), ['organization_id' => $this->organization->id])
        ->assertNotFound();
});

it('keeps the access of a suspended member to their other organisations', function () {
    $other = Organization::factory()->create();
    Membership::factory()->for($other)->for($this->student)->create();
    membershipOf($this->student, $this->organization)->update(['suspended_at' => now()]);

    $this->actingAs($this->student)
        ->withSession(['current_organization_id' => $other->id])
        ->get(route('learning'))
        ->assertOk();
});

it('reactivates a suspended member', function () {
    $membership = membershipOf($this->student, $this->organization);
    $membership->update(['suspended_at' => now()]);

    $this->actingAs($this->admin)
        ->delete(route('admin.users.reactivate', $membership->id))
        ->assertSessionHas('toast');

    expect($membership->fresh()->suspended_at)->toBeNull();

    $this->actingAs($this->student)->get(route('learning'))->assertOk();
});

it('takes the admin rights away from a suspended admin', function () {
    $otherAdmin = adminPanelMember($this->organization, 'admin');
    membershipOf($otherAdmin, $this->organization)->update(['suspended_at' => now()]);

    $this->actingAs($otherAdmin)->get(route('admin.users'))->assertRedirect(route('organizations.select'));
});

// --- Courses ----------------------------------------------------------------

it('lists every course of the organisation with its teacher', function () {
    $colleague = adminPanelMember($this->organization, 'teacher', 'Clara Colleague');
    Course::factory()->for($this->organization)->create(['owner_id' => $colleague->id, 'title' => 'Brouillon de Clara']);
    Course::factory()->published()->for(Organization::factory())->create(['title' => 'Cours d’ailleurs']);

    $this->actingAs($this->admin)
        ->get(route('admin.courses'))
        ->assertOk()
        ->assertSee(['Découvrir Python', 'Théo Teacher', 'Brouillon de Clara', 'Clara Colleague'])
        ->assertDontSee('Cours d’ailleurs');
});

it('filters the courses by status and title', function () {
    Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id, 'title' => 'Brouillon caché']);

    $this->actingAs($this->admin)->get(route('admin.courses', ['status' => 'draft']))
        ->assertSee('Brouillon caché')->assertDontSee('Découvrir Python');

    $this->actingAs($this->admin)->get(route('admin.courses', ['q' => 'python']))
        ->assertSee('Découvrir Python')->assertDontSee('Brouillon caché');
});

it('lets an admin unpublish a colleague’s course', function () {
    $this->actingAs($this->admin)
        ->from(route('admin.courses'))
        ->delete(route('courses.unpublish', $this->course))
        ->assertRedirect(route('admin.courses'));

    expect($this->course->fresh()->status)->toBe(CourseStatus::Draft);
});

it('deletes a course only once its title is typed', function () {
    $this->actingAs($this->admin)
        ->from(route('admin.courses'))
        ->delete(route('admin.courses.destroy', $this->course), ['confirmation' => 'Découvrir'])
        ->assertRedirect(route('admin.courses'))
        ->assertSessionHasErrorsIn("delete-{$this->course->id}", 'confirmation');

    expect($this->course->fresh()->trashed())->toBeFalse();

    $this->actingAs($this->admin)
        ->delete(route('admin.courses.destroy', $this->course), ['confirmation' => 'Découvrir Python'])
        ->assertRedirect(route('admin.courses'))
        ->assertSessionHas('toast');

    expect($this->course->fresh()->trashed())->toBeTrue();
});

it('gives a 404 when deleting a course of another organisation', function () {
    $course = Course::factory()->for(Organization::factory())->create(['title' => 'Ailleurs']);

    $this->actingAs($this->admin)
        ->delete(route('admin.courses.destroy', $course), ['confirmation' => 'Ailleurs'])
        ->assertNotFound();

    expect(Course::withoutGlobalScopes()->find($course->id)->trashed())->toBeFalse();
});

// --- Moderation -------------------------------------------------------------

it('shows the comments to review in every course of the organisation', function () {
    app(CurrentOrganization::class)->set($this->organization->id);
    $lesson = Lesson::factory()->for($this->course)->create(['title' => 'Les boucles']);

    $reported = Comment::factory()->for($lesson)->for($this->student)->create(['body' => 'Commentaire signalé']);
    CommentReport::factory()->for($reported)->for($this->teacher)->create(['reason' => 'spam']);
    Comment::factory()->for($lesson)->for($this->student)->create(['body' => 'Masqué par le filtre', 'status' => CommentStatus::Hidden]);
    Comment::factory()->for($lesson)->for($this->student)->create(['body' => 'Commentaire sans souci']);

    $deletedCourse = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    Comment::factory()->for(Lesson::factory()->for($deletedCourse))->create(['body' => 'Cours supprimé', 'status' => CommentStatus::Hidden]);
    $deletedCourse->delete();

    Livewire::actingAs($this->admin)
        ->test(CommentModeration::class)
        ->assertSee(['Commentaire signalé', 'Masqué par le filtre', 'Découvrir Python', 'Les boucles'])
        ->assertDontSee('Commentaire sans souci')
        ->assertDontSee('Cours supprimé')
        ->call('keepHidden', $reported->id)
        ->assertDontSee('Commentaire signalé');

    expect($reported->fresh()->status)->toBe(CommentStatus::Hidden)
        ->and($reported->reports()->whereNull('resolved_at')->exists())->toBeFalse();
});

it('refuses the organisation-wide moderation queue to a teacher', function () {
    app(CurrentOrganization::class)->set($this->organization->id);

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class)
        ->assertForbidden();
});

// --- Categories -------------------------------------------------------------

it('lists the categories with their number of courses', function () {
    app(CurrentOrganization::class)->set($this->organization->id);
    $category = Category::factory()->for($this->organization)->create(['name' => 'Back-end']);
    $this->course->update(['category_id' => $category->id]);

    $this->actingAs($this->admin)
        ->get(route('admin.categories'))
        ->assertOk()
        ->assertSee('Back-end')
        ->assertSee('1 cours');
});

it('creates a category from the admin page', function () {
    $this->actingAs($this->admin)
        ->from(route('admin.categories'))
        ->post(route('admin.categories.store'), ['name' => 'Data'])
        ->assertRedirect(route('admin.categories'))
        ->assertSessionHas('toast', 'Catégorie créée.');

    expect(Category::withoutGlobalScopes()->where('name', 'Data')->exists())->toBeTrue();
});
