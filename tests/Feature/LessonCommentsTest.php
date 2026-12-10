<?php

use App\Enums\CommentStatus;
use App\Livewire\Lessons\CommentModeration;
use App\Livewire\Lessons\LessonComments;
use App\Livewire\Teaching\UnansweredComments;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Video;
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

it('hides executable markup for review and renders it escaped to moderators', function () {
    $payload = '<script>alert(1)</script>';

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', $payload)
        ->call('postComment')
        ->assertHasNoErrors()
        ->assertDontSee($payload);

    $comment = Comment::query()->sole();

    expect($comment->body)->toBe($payload)
        ->and($comment->status)->toBe(CommentStatus::Hidden);

    Livewire::actingAs($this->teacher)
        ->test(CommentModeration::class, ['lesson' => $this->lesson])
        ->assertSee($payload)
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

it('stores a nullable timecode including zero', function () {
    Video::factory()->ready()->for($this->lesson)->create(['duration_seconds' => 600]);

    foreach ([null, 0, 15] as $seconds) {
        $component = Livewire::actingAs($this->student)
            ->test(LessonComments::class, ['lesson' => $this->lesson])
            ->set('body', 'Question '.$seconds);

        if ($seconds !== null) {
            $component->set('timecodeSeconds', $seconds);
        }

        $component->call('postComment')->assertHasNoErrors();

        if ($seconds !== null) {
            $component->assertDispatched('comment-marker-added', seconds: $seconds);
        }

        expect(Comment::query()->where('body', 'Question '.$seconds)->sole()->timecode_seconds)
            ->toBe($seconds);
    }
});

it('rejects negative and out-of-range timecodes', function (int $seconds) {
    Video::factory()->ready()->for($this->lesson)->create(['duration_seconds' => 600]);

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', 'Question hors durée')
        ->set('timecodeSeconds', $seconds)
        ->call('postComment')
        ->assertHasErrors('timecodeSeconds');

    expect(Comment::query()->count())->toBe(0);
})->with([-1, 601]);

it('allows a regular comment without video but rejects a submitted timecode', function () {
    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', 'Question générale')
        ->call('postComment')
        ->assertHasNoErrors();

    expect(Comment::query()->sole()->timecode_seconds)->toBeNull();

    Livewire::actingAs($this->student)
        ->test(LessonComments::class, ['lesson' => $this->lesson])
        ->set('body', 'Question avec timecode')
        ->set('timecodeSeconds', 1)
        ->call('postComment')
        ->assertHasErrors('timecodeSeconds');

    expect(Comment::query()->count())->toBe(1);
});

it('shows only unanswered visible comments in the course teacher inbox', function () {
    $comment = Comment::factory()->for($this->lesson)->for($this->student)->create([
        'body' => 'Question sans réponse',
        'timecode_seconds' => 15,
    ]);

    Livewire::actingAs($this->teacher)
        ->test(UnansweredComments::class)
        ->assertSee('Question sans réponse')
        ->assertSee('00:15')
        ->assertSee(route('lessons.show', [
            'lesson' => $this->lesson,
            't' => 15,
            'comment' => $comment->id,
        ]).'#comment-'.$comment->id);

    $comment->replies()->create([
        'organization_id' => $this->organization->id,
        'lesson_id' => $this->lesson->id,
        'user_id' => $this->teacher->id,
        'body' => 'Réponse visible',
        'status' => CommentStatus::Visible,
    ]);

    Livewire::actingAs($this->teacher)
        ->test(UnansweredComments::class)
        ->assertDontSee('Question sans réponse');
});

it('does not show comments from another organization in the inbox', function () {
    $otherOrganization = Organization::factory()->create();
    $otherComment = app(CurrentOrganization::class)->within($otherOrganization->id, function () use ($otherOrganization) {
        $course = Course::factory()->published()->for($otherOrganization)->create([
            'owner_id' => $this->teacher->id,
        ]);
        $lesson = Lesson::factory()->for($course)->create();

        return Comment::factory()->for($lesson)->create([
            'body' => 'Commentaire autre organisation',
        ]);
    });

    Livewire::actingAs($this->teacher)
        ->test(UnansweredComments::class)
        ->assertDontSee($otherComment->body);
});

it('does not allow a student to open the unanswered comments inbox', function () {
    Livewire::actingAs($this->student)
        ->test(UnansweredComments::class)
        ->assertForbidden();
});

it('renders the unanswered comments route for a teacher', function () {
    $this->actingAs($this->teacher)
        ->get(route('teaching.comments.unanswered'))
        ->assertOk()
        ->assertSee('Commentaires sans réponse');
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

    expect(CommentReport::query()->sole())
        ->reason->toBe('Contenu inapproprié')
        ->user_id->toBe($this->student->id);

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
        ->set('reportDetails', 'Ce message divulgue des informations personnelles.')
        ->call('report')
        ->assertHasNoErrors();

    expect($comment->reports()->sole()->reason)
        ->toBe('Autre — Ce message divulgue des informations personnelles.');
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

    expect($reply->reports()->sole())
        ->user_id->toBe($this->student->id)
        ->reason->toBe('Spam ou publicité');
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
        ->assertSee($reported->body);

    expect($reported->refresh()->status)->toBe(CommentStatus::Hidden);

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
