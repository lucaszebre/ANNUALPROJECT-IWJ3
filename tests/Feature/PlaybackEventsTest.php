<?php

use App\Enums\PlaybackEventType;
use App\Enums\VideoStatus;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\PlaybackEvent;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    $lesson = Lesson::factory()->for($this->course)->create();
    $this->video = Video::factory()->ready()->for($lesson)->create([
        'organization_id' => $this->organization->id,
        'duration_seconds' => 600,
    ]);

    $this->student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($this->student)->create();
    $this->course->students()->attach($this->student);

    $this->session = (string) Str::uuid();
});

function sendPlaybackEvents(Video $video, array $events, ?string $session = null): TestResponse
{
    return test()
        ->withSession(['current_organization_id' => $video->organization_id])
        ->postJson(route('videos.playback-events.store', $video), [
            'playback_session' => $session ?? test()->session,
            'events' => $events,
        ]);
}

function playbackEvent(string $event, int $position, ?string $at = null): array
{
    return ['event' => $event, 'position' => $position, 'at' => $at ?? now()->toIso8601String()];
}

it('records a batch of events of an enrolled student in one request', function () {
    $this->actingAs($this->student);

    sendPlaybackEvents($this->video, [
        playbackEvent('play', 0),
        playbackEvent('heartbeat', 10),
        playbackEvent('seek', 120),
        playbackEvent('pause', 130),
    ])->assertNoContent();

    $events = PlaybackEvent::query()->orderBy('id')->get();

    expect($events)->toHaveCount(4)
        ->and($events->pluck('event')->all())->toBe([
            PlaybackEventType::Play, PlaybackEventType::Heartbeat, PlaybackEventType::Seek, PlaybackEventType::Pause,
        ])
        ->and($events->pluck('position_seconds')->all())->toBe([0, 10, 120, 130])
        ->and($events->first())
        ->user_id->toBe($this->student->id)
        ->video_id->toBe($this->video->id)
        ->organization_id->toBe($this->organization->id)
        ->playback_session->toBe($this->session);
});

it('keeps the time of the event, but never stores one in the future', function () {
    $this->freezeTime();
    $this->actingAs($this->student);

    sendPlaybackEvents($this->video, [
        playbackEvent('play', 0, now()->subMinutes(2)->toIso8601String()),
        playbackEvent('heartbeat', 10, now()->addMinutes(3)->toIso8601String()),
    ])->assertNoContent();

    expect(PlaybackEvent::query()->orderBy('id')->pluck('occurred_at')->map->toIso8601String()->all())
        ->toBe([now()->subMinutes(2)->toIso8601String(), now()->toIso8601String()]);
});

it('refuses invalid events and stores none of the batch', function (array $event, string $field) {
    $this->actingAs($this->student);

    sendPlaybackEvents($this->video, [playbackEvent('play', 0), $event])
        ->assertUnprocessable()
        ->assertJsonValidationErrors("events.1.{$field}");

    expect(PlaybackEvent::query()->count())->toBe(0);
})->with([
    'unknown type' => [fn () => playbackEvent('rewind', 0), 'event'],
    'negative position' => [fn () => playbackEvent('seek', -1), 'position'],
    'far past the end' => [fn () => playbackEvent('seek', 606), 'position'],
    'two days old' => [fn () => playbackEvent('play', 0, now()->subDays(2)->toIso8601String()), 'at'],
    'in an hour' => [fn () => playbackEvent('play', 0, now()->addHour()->toIso8601String()), 'at'],
]);

it('keeps a position just past the end, stored as the end (HLS can be longer than the rounded duration)', function () {
    $this->actingAs($this->student);

    sendPlaybackEvents($this->video, [playbackEvent('ended', 601)])->assertNoContent();

    expect(PlaybackEvent::query()->sole()->position_seconds)->toBe(600);
});

it('refuses an empty or too large batch, and a session that is not a uuid', function () {
    $this->actingAs($this->student);

    sendPlaybackEvents($this->video, [])->assertJsonValidationErrors('events');
    sendPlaybackEvents($this->video, array_fill(0, 101, playbackEvent('heartbeat', 1)))->assertJsonValidationErrors('events');
    sendPlaybackEvents($this->video, [playbackEvent('play', 0)], 'abc')->assertJsonValidationErrors('playback_session');
});

it('lets the player send as many events per request as the server accepts', function () {
    preg_match('/const MAX_EVENTS_PER_REQUEST = (\d+);/', file_get_contents(resource_path('js/playback-tracker.js')), $match);

    expect((int) ($match[1] ?? 0))->toBe(config('videos.playback_events_per_request'));
});

it('does not record the course owner checking the video', function () {
    $this->actingAs($this->teacher);

    sendPlaybackEvents($this->video, [playbackEvent('play', 0)])->assertNoContent();

    expect(PlaybackEvent::query()->count())->toBe(0);
});

it('refuses a student who is not enrolled', function () {
    $other = User::factory()->create();
    Membership::factory()->for($this->organization)->for($other)->create();
    $this->actingAs($other);

    sendPlaybackEvents($this->video, [playbackEvent('play', 0)])->assertForbidden();
});

it('answers 404 for a video that is not transcoded yet', function () {
    $this->video->update(['status' => VideoStatus::Processing]);
    $this->actingAs($this->student);

    sendPlaybackEvents($this->video, [playbackEvent('play', 0)])->assertNotFound();
});

it('refuses a request without the CSRF token', function () {
    $this->actingAs($this->student);
    $this->app->instance('env', 'local'); // the check is skipped while running tests

    try {
        $this->withMiddleware(PreventRequestForgery::class)
            ->withHeader('Sec-Fetch-Site', 'cross-site')
            ->withSession(['current_organization_id' => $this->organization->id])
            ->postJson(route('videos.playback-events.store', $this->video), [
                'playback_session' => $this->session,
                'events' => [playbackEvent('play', 0)],
            ])
            ->assertStatus(419);
    } finally {
        $this->app->instance('env', 'testing');
    }

    expect(PlaybackEvent::query()->count())->toBe(0);
});

it('prunes the events older than the retention, not the recent ones', function () {
    config(['videos.playback_events_retention_days' => 180]);
    $old = PlaybackEvent::factory()->for($this->video)->create(['occurred_at' => now()->subDays(181)]);
    $recent = PlaybackEvent::factory()->for($this->video)->create(['occurred_at' => now()->subDays(179)]);

    Artisan::call('model:prune', ['--model' => [PlaybackEvent::class]]);

    expect(PlaybackEvent::query()->pluck('id')->all())->toBe([$recent->id]);
    $this->assertModelMissing($old);
});

it('prunes the old events every night', function () {
    $events = collect(Schedule::events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'model:prune'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('30 3 * * *');
});
