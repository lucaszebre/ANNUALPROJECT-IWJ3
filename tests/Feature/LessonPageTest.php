<?php

use App\Enums\CourseStatus;
use App\Enums\TranscriptStatus;
use App\Enums\VideoStatus;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Video;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()
        ->published()
        ->for($this->organization)
        ->create(['owner_id' => $this->teacher->id]);

    $this->firstLesson = Lesson::factory()->for($this->course)->create([
        'content' => 'First lesson content.',
    ]);
    $this->lesson = Lesson::factory()->for($this->course)->create([
        'content' => '## Lesson content',
    ]);
    $this->lastLesson = Lesson::factory()->for($this->course)->create([
        'content' => 'Last lesson content.',
    ]);
});

it('shows lesson content and navigation to the adjacent lessons', function () {
    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertViewHas('lessonNumber', 2)
        ->assertViewHas('previousLesson', $this->firstLesson)
        ->assertViewHas('nextLesson', $this->lastLesson)
        ->assertSee('<h2>Lesson content</h2>', false)
        ->assertSee('Modération des commentaires')
        ->assertSee(route('lessons.show', $this->firstLesson))
        ->assertSee(route('lessons.show', $this->lastLesson));
});

it('shows comments on the lesson page to an enrolled student', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $this->course->students()->attach($student);
    Comment::factory()->for($this->lesson)->for($student)->create([
        'body' => '<script>alert(1)</script>',
    ]);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('Commentaires')
        ->assertDontSee('Modération des commentaires')
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('opens a requested comment on its page and seeks to its timecode', function () {
    Video::factory()->ready()->for($this->lesson)->create(['duration_seconds' => 600]);
    $target = null;

    foreach (range(1, 11) as $number) {
        $createdAt = now()->subMinutes(12 - $number);
        $comment = Comment::factory()->for($this->lesson)->create([
            'body' => "Question {$number}",
            'timecode_seconds' => 15,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        if ($number === 1) {
            $target = $comment;
        }
    }

    $response = $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', [
            'lesson' => $this->lesson,
            't' => 15,
            'comment' => $target->id,
        ]))
        ->assertOk()
        ->assertSee('Question 1')
        ->assertSee('id="comment-'.$target->id.'"', false)
        ->assertSee('data-lesson-video', false)
        ->assertSee('Aller à 00:15 (11 commentaires)')
        ->assertSee('data-player-timeline', false)
        ->assertSee('data-timecode="15"', false)
        ->assertSee('style="left: 2.5%"', false);

    $html = $response->getContent();
    expect(strpos($html, 'data-player-timeline'))
        ->toBeGreaterThan(strpos($html, 'data-lesson-player'))
        ->toBeLessThan(strpos($html, 'id="lesson-comments-heading"'));
});

it('ignores malformed comment query parameters on the lesson page', function (string $comment) {
    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', [
            'lesson' => $this->lesson,
            'comment' => $comment,
        ]))
        ->assertOk();
})->with([
    'invalid text' => 'abc',
    'SQL injection-like text' => "1'or'1",
]);

it('redirects guests to login before showing lesson comments', function () {
    $this->get(route('lessons.show', $this->lesson))
        ->assertRedirect(route('login'));
});

it('records a student lesson completion and allows repeating the request', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $this->course->students()->attach($student);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertRedirect(route('lessons.show', $this->lesson))
        ->assertSessionMissing('status');

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertRedirect(route('lessons.show', $this->lesson));

    $this->assertDatabaseHas('lesson_completions', [
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
        'source' => 'manual',
    ]);

    expect($student->completedLessons()->whereKey($this->lesson->id)->count())->toBe(1);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('Leçon terminée');
});

it('does not let a student open or complete a locked lesson', function () {
    $this->lesson->prerequisites()->attach($this->firstLesson);

    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $this->course->students()->attach($student);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertRedirect(route('courses.show', $this->course).'#programme');

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertForbidden();

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
    ]);
});

it('renders locked lessons as disabled in the sidebar and adjacent navigation', function () {
    $this->lesson->prerequisites()->attach($this->firstLesson);

    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $this->course->students()->attach($student);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->firstLesson))
        ->assertOk()
        ->assertSee('aria-disabled="true"', false)
        ->assertSee('(leçon verrouillée)')
        ->assertDontSee('href="'.route('lessons.show', $this->lesson).'"', false);
});

it('does not let course staff mark a lesson complete', function () {
    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertDontSee('Marquer comme terminée');

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertForbidden();

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $this->teacher->id,
        'lesson_id' => $this->lesson->id,
    ]);
});

it('returns not found when the lesson course is soft deleted', function () {
    $this->course->delete();

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertNotFound();
});

it('preserves an exercise completion when manually completing a lesson', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $this->course->students()->attach($student);

    DB::table('lesson_completions')->insert([
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
        'source' => 'exercise',
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ]);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertRedirect(route('lessons.show', $this->lesson));

    $this->assertDatabaseHas('lesson_completions', [
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
        'source' => 'exercise',
    ]);
});

it('does not complete a lesson from another organization', function () {
    $otherOrganization = Organization::factory()->create();
    $otherOwner = User::factory()->create();
    Membership::factory()->teacher()->for($otherOrganization)->for($otherOwner)->create();
    $otherCourse = Course::factory()
        ->published()
        ->for($otherOrganization)
        ->create(['owner_id' => $otherOwner->id]);
    $otherLesson = Lesson::factory()->for($otherCourse)->create();

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $otherLesson))
        ->assertNotFound();

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $this->teacher->id,
        'lesson_id' => $otherLesson->id,
    ]);
});

it('does not allow a student who is not enrolled to view or complete a lesson', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertForbidden();

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->post(route('lessons.complete', $this->lesson))
        ->assertForbidden();

    $this->assertDatabaseMissing('lesson_completions', [
        'user_id' => $student->id,
        'lesson_id' => $this->lesson->id,
    ]);
});

it('returns not found when viewing a lesson from another organization', function () {
    $otherOrganization = Organization::factory()->create();
    $otherOwner = User::factory()->create();

    Membership::factory()
        ->teacher()
        ->for($otherOrganization)
        ->for($otherOwner)
        ->create();

    $otherCourse = Course::factory()
        ->published()
        ->for($otherOrganization)
        ->create(['owner_id' => $otherOwner->id]);

    $otherLesson = Lesson::factory()->for($otherCourse)->create();

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $otherLesson))
        ->assertNotFound();
});

it('does not allow an enrolled student to view a draft course lesson', function () {
    $draftCourse = Course::factory()
        ->for($this->organization)
        ->create([
            'owner_id' => $this->teacher->id,
            'status' => CourseStatus::Draft,
        ]);

    $draftLesson = Lesson::factory()->for($draftCourse)->create();

    $student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($student)->create();
    $draftCourse->students()->attach($student);

    $this->actingAs($student)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $draftLesson))
        ->assertForbidden();
});

it('tracks playback of a ready video for the drop-off curve', function () {
    $video = Video::factory()->ready()->for($this->lesson)->create();

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('data-playback-events-url="'.route('videos.playback-events.store', $video).'"', false);
});

it('shows a preparation message for a video being processed', function () {
    Video::factory()->for($this->lesson)->create([
        'status' => VideoStatus::Processing,
    ]);

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('La vidéo est en cours de préparation.');
});

it('renders the WebVTT track in the lesson player once transcription is ready', function () {
    $video = Video::factory()->ready()->for($this->lesson)->create([
        'transcript_status' => TranscriptStatus::Ready,
    ]);

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('<track kind="subtitles"', false)
        ->assertSee(route('videos.subtitles', $video), false);
});

it('shows a failure message for a failed video', function () {
    Video::factory()->for($this->lesson)->create([
        'status' => VideoStatus::Failed,
    ]);

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSee('Le traitement de cette vidéo a échoué. Merci de contacter votre enseignant.')
        ->assertDontSee('La vidéo est en cours de préparation.');
});

it('does not render unsafe HTML from lesson markdown', function () {
    $this->lesson->update([
        'content' => '<script>alert("xss")</script>'."\n\n".
            '<img src=x onerror=alert(1)>',
    ]);

    $this->actingAs($this->teacher)
        ->withSession(['current_organization_id' => $this->organization->id])
        ->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertDontSee('<script>', false)
        ->assertDontSee('<img', false)
        ->assertDontSee('onerror=', false);
});
