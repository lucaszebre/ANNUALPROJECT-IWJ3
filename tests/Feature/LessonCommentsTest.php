<?php

use App\Enums\CommentStatus;
use App\Enums\CourseStatus;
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
use Illuminate\Support\Facades\Gate;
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

it('allows code examples and renders markup escaped for moderators', function () {
    $payload = '<script>alert(1)</script>';

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', $payload)
        ->call('postComment')
        ->assertHasNoErrors()
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

    $comment = Comment::query()->sole();

    expect($comment->body)->toBe($payload)
        ->and($comment->status)->toBe(CommentStatus::Visible);

    Livewire::actingAs($this->teacher)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertDontSee($payload, false);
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

it('does not let an author delete a comment on a lesson they can no longer see', function () {
    $comment = Comment::factory()->create([
        'lesson_id' => $this->lesson->id,
        'user_id' => $this->student->id,
    ]);

    expect(Gate::forUser($this->student)->allows('delete', $comment))->toBeTrue();

    // LessonPolicy::view returns a Response: a bare `&& view()` would always be true.
    $this->course->update(['status' => CourseStatus::Draft, 'published_at' => null]);

    expect(Gate::forUser($this->student)->allows('delete', $comment->fresh()))->toBeFalse();
});

it('hides a deleted comment without replies but keeps a placeholder for a deleted thread parent', function () {
    $standalone = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Commentaire sans réponse',
    ]);
    $parent = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Question avec réponse',
    ]);
    $reply = Comment::factory()->replyTo($parent)->for($this->teacher)->create([
        'body' => 'Réponse conservée',
    ]);

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('deleteComment', $standalone->id)
        ->call('deleteComment', $parent->id)
        ->assertHasNoErrors()
        ->assertDontSee('Commentaire sans réponse')
        ->assertSee('Ce commentaire a été supprimé.')
        ->assertSee($reply->body);
});

it('records a report once for another user comment', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('startReport', $comment->id)
        ->assertSee('Motif du signalement')
        ->set('reportReason', 'inappropriate')
        ->call('report')
        ->assertHasNoErrors();

    expect($comment->refresh()->status)->toBe(CommentStatus::Visible);

    $report = CommentReport::query()->sole();

    expect($report->reason)->toBe('inappropriate')
        ->and($report->user_id)->toBe($this->student->id);

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('startReport', $comment->id)
        ->set('reportReason', 'spam')
        ->call('report')
        ->assertHasErrors('report');
});

it('allows a reporter to add optional details when choosing other', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('startReport', $comment->id)
        ->set('reportReason', 'other')
        ->set('reportDetails', str_repeat('x', 500))
        ->call('report')
        ->assertHasNoErrors();

    expect($comment->reports()->sole()->reason)
        ->toBe('other')
        ->and($comment->reports()->sole()->details)->toBe(str_repeat('x', 500));
});

it('requires a valid reason when submitting a report', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('startReport', $comment->id)
        ->set('reportReason', 'unknown')
        ->call('report')
        ->assertHasErrors('reportReason');

    expect($comment->reports()->count())->toBe(0);
});

it('allows a student to report a teacher reply', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create();
    $reply = Comment::factory()->replyTo($comment)->for($this->teacher)->create();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('startReport', $reply->id)
        ->set('reportReason', 'spam')
        ->call('report')
        ->assertHasNoErrors();

    $report = $reply->reports()->sole();

    expect($report->user_id)->toBe($this->student->id)
        ->and($report->reason)->toBe('spam');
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

it('keeps the current pagination page after comment and moderation events', function () {
    foreach (range(1, 11) as $number) {
        Comment::factory()->for($this->lesson)->for($this->student)->create([
            'body' => sprintf('Commentaire %02d', $number),
        ]);
    }

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->call('gotoPage', 2)
        ->assertSet('paginators.page', 2)
        ->call('deleteComment', Comment::query()->where('body', 'Commentaire 01')->value('id'))
        ->assertSet('paginators.page', 2);

    foreach (range(1, 11) as $number) {
        Comment::factory()->for($this->lesson)->for($this->student)->create([
            'body' => sprintf('À modérer %02d', $number),
            'status' => CommentStatus::Hidden,
        ]);
    }

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->call('gotoPage', 2, 'moderationPage')
        ->assertSet('paginators.moderationPage', 2)
        ->call('keepHidden', Comment::query()->where('body', 'À modérer 01')->value('id'))
        ->assertSet('paginators.moderationPage', 2);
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

it('lets moderators approve, hide, and delete comments with open reports', function () {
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
        ->assertDontSee($reported->body);

    expect($reported->refresh()->status)->toBe(CommentStatus::Hidden)
        ->and($report->refresh()->resolved_at)->not->toBeNull();

    $moderation->call('deleteComment', $reported->id)
        ->assertHasNoErrors()
        ->assertDontSee($reported->body);

    expect(Comment::withTrashed()->findOrFail($reported->id)->trashed())->toBeTrue()
        ->and($report->refresh()->resolved_at)->not->toBeNull();
});

it('ignores a report without changing the visible comment', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Commentaire à valider',
    ]);
    CommentReport::factory()->for($comment)->for($this->teacher)->create();

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee($comment->body)
        ->call('ignoreReports', $comment->id)
        ->assertHasNoErrors()
        ->assertDontSee($comment->body);

    expect($comment->refresh()->status)->toBe(CommentStatus::Visible)
        ->and($comment->reports()->sole()->resolved_at)->not->toBeNull();
});

it('keeps an automatically hidden comment in moderation after its reports are ignored', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Commentaire masqué et signalé',
        'status' => CommentStatus::Hidden,
    ]);
    $report = CommentReport::factory()->for($comment)->for($this->teacher)->create();

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee('Ignorer les signalements')
        ->call('ignoreReports', $comment->id)
        ->assertHasNoErrors()
        ->assertSee($comment->body)
        ->assertDontSee('Ignorer les signalements');

    expect($comment->refresh()->status)->toBe(CommentStatus::Hidden)
        ->and($report->refresh()->resolved_at)->not->toBeNull();
});

it('does not offer replies on a deleted comment thread', function () {
    $parent = Comment::factory()->for($this->lesson)->for($this->student)->create();
    Comment::factory()->replyTo($parent)->for($this->teacher)->create();
    $parent->delete();

    Livewire::actingAs($this->teacher)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->assertSee('Ce commentaire a été supprimé.')
        ->assertDontSee('wire:click="startReply')
        ->call('startReply', $parent->id)
        ->assertNotFound();
});
