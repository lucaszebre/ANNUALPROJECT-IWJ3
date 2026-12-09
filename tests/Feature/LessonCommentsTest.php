<?php

use App\Enums\CommentStatus;
use App\Livewire\Lessons\CommentModeration;
use App\Livewire\Lessons\LessonComments;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\CurrentOrganization;
use Livewire\Livewire;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    app(CurrentOrganization::class)->set($this->organization->id);
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($this->student)->create();

    $this->course = Course::factory()->published()->for($this->organization)->create([
        'owner_id' => $this->teacher->id,
    ]);
    $this->lesson = Lesson::factory()->for($this->course)->create();
    $this->student->enrolledCourses()->attach($this->course);
});

it('creates and renders comments as escaped text', function () {
    $payload = '<script>alert(1)</script>';

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', $payload)
        ->call('postComment')
        ->assertHasNoErrors()
        ->assertSee($payload)
        ->assertDontSee('<script>alert(1)</script>', false);

    expect(Comment::query()->sole()->body)->toBe($payload);
});

it('stores comments flagged by the filter as hidden', function () {
    config(['comments.banned_words' => ['bannedword']]);

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', 'This contains bannedword.')
        ->call('postComment')
        ->assertHasNoErrors()
        ->assertDontSee('This contains bannedword.');

    expect(Comment::query()->sole()->status)->toBe(CommentStatus::Hidden);
});

it('rate limits comment submissions per user and lesson', function () {
    $component = Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson]);

    foreach (range(1, 5) as $number) {
        $component->set('body', "Commentaire {$number}")
            ->call('postComment')
            ->assertHasNoErrors();
    }

    $component->set('body', 'Commentaire en trop')
        ->call('postComment')
        ->assertHasErrors('body');

    expect($this->lesson->comments()->count())->toBe(5);
});

it('lets the course teacher reply to a top-level comment only', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create();

    Livewire::actingAs($this->teacher)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('replyingTo', $comment->id)
        ->set('replyBody', 'Voici une précision.')
        ->call('reply', $comment->id)
        ->assertHasNoErrors()
        ->assertSee('Voici une précision.');

    expect($comment->replies()->sole()->parent_id)->toBe($comment->id);
});

it('does not let a student reply or a teacher reply to a reply', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create();
    $reply = Comment::factory()->replyTo($comment)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('replyBody', 'Réponse non autorisée')
        ->call('reply', $comment->id)
        ->assertForbidden();

    Livewire::actingAs($this->teacher)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('replyBody', 'Réponse imbriquée')
        ->call('reply', $reply->id)
        ->assertForbidden();
});

it('allows users to soft delete only their own comments', function () {
    $own = Comment::factory()->for($this->lesson)->for($this->student)->create();
    $hiddenOwn = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'status' => CommentStatus::Hidden,
    ]);
    $other = Comment::factory()->for($this->lesson)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('deleteComment', $own->id)
        ->call('deleteComment', $hiddenOwn->id)
        ->assertHasNoErrors();

    expect(Comment::withTrashed()->findOrFail($own->id)->trashed())->toBeTrue()
        ->and(Comment::withTrashed()->findOrFail($hiddenOwn->id)->trashed())->toBeTrue();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('deleteComment', $other->id)
        ->assertForbidden();
});

it('records a report once for another user comment', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('report', $comment->id)
        ->assertHasNoErrors();

    expect($comment->refresh()->status)->toBe(CommentStatus::Visible);

    expect(CommentReport::query()->sole())
        ->reason->toBe('spam')
        ->user_id->toBe($this->student->id);

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('report', $comment->id)
        ->assertHasErrors('report');
});

it('allows a student to report a teacher reply', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create();
    $reply = Comment::factory()->replyTo($comment)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('report', $reply->id)
        ->assertHasNoErrors();

    expect($reply->reports()->sole()->user_id)->toBe($this->student->id);
});

it('paginates top-level comments', function () {
    foreach (range(1, 11) as $number) {
        Comment::factory()->for($this->lesson)->create([
            'body' => sprintf('Entrée %02d', $number),
        ]);
    }

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->assertSee('Entrée 11')
        ->assertDontSee('Entrée 01')
        ->call('gotoPage', 2)
        ->assertSee('Entrée 01');
});

it('allows the course owner and organisation admins to open moderation', function () {
    $hidden = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'À examiner',
        'status' => CommentStatus::Hidden,
    ]);

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee($hidden->body);

    $admin = User::factory()->create();
    Membership::factory()->admin()->for($this->organization)->for($admin)->create();
    Livewire::actingAs($admin)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee($hidden->body);

    $otherTeacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($otherTeacher)->create();
    Livewire::actingAs($otherTeacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertForbidden();

    Livewire::actingAs($this->student)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertForbidden();
});

it('lets moderators approve, hide, delete, and resolve comment reports', function () {
    $hidden = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Commentaire filtré',
        'status' => CommentStatus::Hidden,
    ]);
    $reported = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Commentaire signalé',
    ]);
    $report = CommentReport::factory()->for($reported)->for($this->teacher)->create();

    $moderation = Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee($hidden->body)
        ->assertSee($reported->body)
        ->call('approve', $hidden->id)
        ->assertHasNoErrors()
        ->assertDontSee($hidden->body);

    expect($hidden->refresh()->status)->toBe(CommentStatus::Visible)
        ->and($reported->refresh()->status)->toBe(CommentStatus::Visible);

    $moderation->call('keepHidden', $reported->id)
        ->assertHasNoErrors()
        ->assertSee($reported->body);

    expect($reported->refresh()->status)->toBe(CommentStatus::Hidden);

    $moderation->call('deleteComment', $reported->id)
        ->assertHasNoErrors()
        ->assertDontSee($reported->body);

    expect(Comment::withTrashed()->findOrFail($reported->id)->trashed())->toBeTrue()
        ->and($report->refresh()->resolved_at)->not->toBeNull();
});

it('removes a visible reported comment from the queue when its reports are resolved', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Commentaire à valider',
    ]);
    CommentReport::factory()->for($comment)->for($this->teacher)->create();

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee($comment->body)
        ->call('resolveReports', $comment->id)
        ->assertHasNoErrors()
        ->assertDontSee($comment->body);

    expect($comment->refresh()->status)->toBe(CommentStatus::Visible);
});
