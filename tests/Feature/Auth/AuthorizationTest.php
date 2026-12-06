<?php

use App\Enums\CommentStatus;
use App\Enums\MemberRole;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

function authorizeInOrganization(User $user, Organization $organization): void
{
    test()->actingAs($user);
    app(CurrentOrganization::class)->set($organization->getKey());
}

it('prevents a teacher from editing another teacher course', function () {
    $organization = Organization::factory()->create();
    $teacher = User::factory()->create();
    $owner = User::factory()->create();
    Membership::factory()->for($organization)->for($teacher)->create(['role' => MemberRole::Teacher]);
    Membership::factory()->for($organization)->for($owner)->create(['role' => MemberRole::Teacher]);
    $course = Course::factory()->for($organization)->for($owner, 'owner')->create();

    authorizeInOrganization($teacher, $organization);

    expect(Gate::forUser($teacher)->allows('update', $course))->toBeFalse();
});

it('allows an administrator to edit another teachers course', function () {
    $organization = Organization::factory()->create();
    $admin = User::factory()->create();
    $owner = User::factory()->create();
    Membership::factory()->for($organization)->for($admin)->create(['role' => MemberRole::Admin]);
    Membership::factory()->for($organization)->for($owner)->create(['role' => MemberRole::Teacher]);
    $course = Course::factory()->for($organization)->for($owner, 'owner')->create();

    authorizeInOrganization($admin, $organization);

    expect(Gate::forUser($admin)->allows('update', $course))->toBeTrue();
});

it('allows a teacher to edit their own course', function () {
    $organization = Organization::factory()->create();
    $teacher = User::factory()->create();
    Membership::factory()->for($organization)->for($teacher)->create(['role' => MemberRole::Teacher]);
    $course = Course::factory()->for($organization)->for($teacher, 'owner')->create();

    authorizeInOrganization($teacher, $organization);

    expect(Gate::forUser($teacher)->allows('update', $course))->toBeTrue();
});

it('does not use a role from another organization', function () {
    $selected = Organization::factory()->create();
    $other = Organization::factory()->create();
    $teacher = User::factory()->create();
    Membership::factory()->for($other)->for($teacher)->create(['role' => MemberRole::Teacher]);
    $course = Course::factory()->for($selected)->for($teacher, 'owner')->create();

    authorizeInOrganization($teacher, $selected);

    expect(Gate::forUser($teacher)->allows('update', $course))->toBeFalse();
});

it('prevents lesson and comment access across organizations', function () {
    $selected = Organization::factory()->create();
    $foreign = Organization::factory()->create();
    $student = User::factory()->create();
    Membership::factory()->for($selected)->for($student)->create(['role' => MemberRole::Student]);
    Membership::factory()->for($foreign)->for($student)->create(['role' => MemberRole::Student]);

    $course = Course::factory()->published()->for($foreign)->create();
    $lesson = Lesson::factory()->for($course)->create();
    $comment = Comment::factory()->for($lesson)->for($student, 'user')->create();
    $course->students()->attach($student);

    authorizeInOrganization($student, $selected);

    expect(Gate::forUser($student)->allows('view', $lesson))->toBeFalse()
        ->and(Gate::forUser($student)->allows('view', $comment))->toBeFalse()
        ->and(Gate::forUser($student)->allows('create', [Comment::class, $lesson]))->toBeFalse();
});

it('allows lesson and comment creation in the selected organization', function () {
    $organization = Organization::factory()->create();
    $student = User::factory()->create();
    Membership::factory()->for($organization)->for($student)->create(['role' => MemberRole::Student]);
    $course = Course::factory()->published()->for($organization)->create();
    $lesson = Lesson::factory()->for($course)->create();
    $course->students()->attach($student);

    authorizeInOrganization($student, $organization);

    expect(Gate::forUser($student)->allows('view', $lesson))->toBeTrue()
        ->and(Gate::forUser($student)->allows('create', [Comment::class, $lesson]))->toBeTrue();
});

it('does not allow students to comment on drafts or courses they are not enrolled in', function () {
    $organization = Organization::factory()->create();
    $student = User::factory()->create();
    Membership::factory()->for($organization)->for($student)->create(['role' => MemberRole::Student]);

    $draftCourse = Course::factory()->for($organization)->create();
    $draftLesson = Lesson::factory()->for($draftCourse)->create();
    $draftCourse->students()->attach($student);

    $publishedCourse = Course::factory()->published()->for($organization)->create();
    $publishedLesson = Lesson::factory()->for($publishedCourse)->create();
    $publishedCourse->students()->attach($student);

    authorizeInOrganization($student, $organization);

    expect(Gate::forUser($student)->allows('view', $draftCourse))->toBeFalse()
        ->and(Gate::forUser($student)->allows('create', [Comment::class, $draftLesson]))->toBeFalse()
        ->and(Gate::forUser($student)->allows('create', [Comment::class, $publishedLesson]))->toBeTrue();
});

it('allows an enrolled teacher to view a colleague published course and its lessons', function () {
    $organization = Organization::factory()->create();
    $teacher = User::factory()->create();
    $colleague = User::factory()->create();
    Membership::factory()->teacher()->for($organization)->for($teacher)->create();
    Membership::factory()->teacher()->for($organization)->for($colleague)->create();

    $course = Course::factory()->published()->for($organization)->for($colleague, 'owner')->create();
    $lesson = Lesson::factory()->for($course)->create();
    $course->students()->attach($teacher);

    authorizeInOrganization($teacher, $organization);

    expect(Gate::forUser($teacher)->allows('view', $course))->toBeTrue()
        ->and(Gate::forUser($teacher)->allows('view', $lesson))->toBeTrue();
});

it('prevents lesson updates and deletion outside the selected organization', function () {
    $selected = Organization::factory()->create();
    $foreign = Organization::factory()->create();
    $admin = User::factory()->create();
    Membership::factory()->for($selected)->for($admin)->create(['role' => MemberRole::Admin]);
    Membership::factory()->for($foreign)->for($admin)->create(['role' => MemberRole::Admin]);
    $course = Course::factory()->for($foreign)->create();
    $lesson = Lesson::factory()->for($course)->create();

    authorizeInOrganization($admin, $selected);

    expect(Gate::forUser($admin)->allows('update', $lesson))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('delete', $lesson))->toBeFalse();
});

it('prevents updating or moderating comments outside the selected organization', function () {
    $selected = Organization::factory()->create();
    $foreign = Organization::factory()->create();
    $student = User::factory()->create();
    Membership::factory()->for($selected)->for($student)->create(['role' => MemberRole::Student]);
    Membership::factory()->for($foreign)->for($student)->create(['role' => MemberRole::Student]);
    $course = Course::factory()->published()->for($foreign)->create();
    $lesson = Lesson::factory()->for($course)->create();
    $comment = Comment::factory()->for($lesson)->for($student, 'user')->create();

    authorizeInOrganization($student, $selected);

    expect(Gate::forUser($student)->allows('update', $comment))->toBeFalse()
        ->and(Gate::forUser($student)->allows('delete', $comment))->toBeFalse()
        ->and(Gate::forUser($student)->allows('moderate', $comment))->toBeFalse();
});

it('limits teacher comment moderation to their own courses', function () {
    $organization = Organization::factory()->create();
    $teacher = User::factory()->create();
    $colleague = User::factory()->create();
    Membership::factory()->teacher()->for($organization)->for($teacher)->create();
    Membership::factory()->teacher()->for($organization)->for($colleague)->create();

    $ownCourse = Course::factory()->for($organization)->for($teacher, 'owner')->create();
    $ownLesson = Lesson::factory()->for($ownCourse)->create();
    $ownComment = Comment::factory()->for($ownLesson)->create();

    $colleagueCourse = Course::factory()->for($organization)->for($colleague, 'owner')->create();
    $colleagueLesson = Lesson::factory()->for($colleagueCourse)->create();
    $colleagueComment = Comment::factory()->for($colleagueLesson)->create();

    authorizeInOrganization($teacher, $organization);

    expect(Gate::forUser($teacher)->allows('moderate', $ownComment))->toBeTrue()
        ->and(Gate::forUser($teacher)->allows('moderate', $colleagueComment))->toBeFalse();
});

it('checks a users organization role with one membership query per course authorization', function () {
    $organization = Organization::factory()->create();
    $teacher = User::factory()->create();
    Membership::factory()->teacher()->for($organization)->for($teacher)->create();
    $course = Course::factory()->for($organization)->for($teacher, 'owner')->create();

    authorizeInOrganization($teacher, $organization);

    $membershipQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$membershipQueries): void {
        if (str_contains(strtolower($query->sql), 'memberships')) {
            $membershipQueries++;
        }
    });

    expect(Gate::forUser($teacher)->allows('update', $course))->toBeTrue()
        ->and($membershipQueries)->toBe(1);
});

it('hides hidden comments from their authors and prevents moderation from editing comment bodies', function () {
    $organization = Organization::factory()->create();
    $teacher = User::factory()->create();
    $student = User::factory()->create();
    Membership::factory()->teacher()->for($organization)->for($teacher)->create();
    Membership::factory()->for($organization)->for($student)->create(['role' => MemberRole::Student]);
    $course = Course::factory()->published()->for($organization)->for($teacher, 'owner')->create();
    $lesson = Lesson::factory()->for($course)->create();
    $course->students()->attach($student);
    $comment = Comment::factory()->for($lesson)->for($student, 'user')->create();

    authorizeInOrganization($student, $organization);

    expect(Gate::forUser($student)->allows('view', $comment))->toBeTrue()
        ->and(Gate::forUser($student)->allows('update', $comment))->toBeTrue();

    $comment->status = CommentStatus::Hidden;

    expect(Gate::forUser($student)->allows('view', $comment))->toBeFalse()
        ->and(Gate::forUser($student)->allows('update', $comment))->toBeFalse();

    $comment->status = CommentStatus::Visible;
    $comment->update(['status' => CommentStatus::Hidden]);

    expect(Gate::forUser($student)->allows('view', $comment))->toBeFalse()
        ->and(Gate::forUser($student)->allows('update', $comment))->toBeFalse();

    $comment->update(['status' => CommentStatus::Visible]);
    authorizeInOrganization($teacher, $organization);

    expect(Gate::forUser($teacher)->allows('moderate', $comment))->toBeTrue()
        ->and(Gate::forUser($teacher)->allows('update', $comment))->toBeFalse();
});
