<?php

use App\Enums\PlaybackEventType;
use App\Jobs\AggregateVideoRetention;
use App\Models\PlaybackEvent;
use App\Models\User;
use App\Models\Video;
use App\Support\VideoRetention;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * A playback event of $user, enrolled in the video's course unless $enrolled is false.
 */
function retentionWatch(Video $video, User $user, PlaybackEventType $event, int $position, array $extra = [], bool $enrolled = true): void
{
    if ($enrolled) {
        DB::table('enrollments')->insertOrIgnore([
            'user_id' => $user->id,
            'course_id' => DB::table('lessons')->where('id', $video->lesson_id)->value('course_id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    PlaybackEvent::factory()->create([
        'video_id' => $video->id,
        'user_id' => $user->id,
        'event' => $event,
        'position_seconds' => $position,
        ...$extra,
    ]);
}

function retentionCurve(Video $video): array
{
    return DB::table('video_retention_stats')->where('video_id', $video->id)
        ->orderBy('bucket_start_seconds')->pluck('viewers', 'bucket_start_seconds')->all();
}

beforeEach(function () {
    $this->video = Video::factory()->ready()->create(['duration_seconds' => 40]);
});

it('counts each viewer up to the furthest point they watched', function () {
    [$all, $half, $start, $skipper] = User::factory()->count(4)->create();

    retentionWatch($this->video, $all, PlaybackEventType::Play, 0);
    retentionWatch($this->video, $all, PlaybackEventType::Heartbeat, 10);
    retentionWatch($this->video, $all, PlaybackEventType::Heartbeat, 20);
    retentionWatch($this->video, $all, PlaybackEventType::Ended, 40);

    retentionWatch($this->video, $half, PlaybackEventType::Play, 0);
    retentionWatch($this->video, $half, PlaybackEventType::Pause, 14);

    retentionWatch($this->video, $start, PlaybackEventType::Play, 0);

    // A seek is where the viewer jumped to, not what they watched.
    retentionWatch($this->video, $skipper, PlaybackEventType::Play, 0);
    retentionWatch($this->video, $skipper, PlaybackEventType::Seek, 35);

    VideoRetention::rebuild($this->video, now());

    expect(retentionCurve($this->video))->toBe([0 => 4, 10 => 2, 20 => 1, 30 => 1]);
});

it('counts only the students enrolled in the course', function () {
    $student = User::factory()->create();
    retentionWatch($this->video, $student, PlaybackEventType::Pause, 14);

    // The teacher previewing their video, and a student of another course, watch it all.
    $teacher = User::query()->findOrFail(DB::table('courses')->where('id', DB::table('lessons')->where('id', $this->video->lesson_id)->value('course_id'))->value('owner_id'));
    retentionWatch($this->video, $teacher, PlaybackEventType::Ended, 40, enrolled: false);
    $outsider = User::factory()->create();
    retentionWatch(Video::factory()->ready()->create(), $outsider, PlaybackEventType::Play, 0);
    retentionWatch($this->video, $outsider, PlaybackEventType::Ended, 40, enrolled: false);

    VideoRetention::rebuild($this->video, now());

    expect(retentionCurve($this->video))->toBe([0 => 1, 10 => 1, 20 => 0, 30 => 0]);
});

it('counts a viewer once across several playback sessions', function () {
    $user = User::factory()->create();

    retentionWatch($this->video, $user, PlaybackEventType::Heartbeat, 10, ['playback_session' => fake()->uuid()]);
    retentionWatch($this->video, $user, PlaybackEventType::Heartbeat, 30, ['playback_session' => fake()->uuid()]);

    VideoRetention::rebuild($this->video, now());

    expect(retentionCurve($this->video))->toBe([0 => 1, 10 => 1, 20 => 1, 30 => 1]);
});

it('replaces the previous curve, and removes it once the events are pruned', function () {
    retentionWatch($this->video, User::factory()->create(), PlaybackEventType::Heartbeat, 20);

    VideoRetention::rebuild($this->video, now());
    VideoRetention::rebuild($this->video, now());
    expect(retentionCurve($this->video))->toHaveCount(4);

    PlaybackEvent::query()->delete();
    VideoRetention::rebuild($this->video, now());
    expect(retentionCurve($this->video))->toBe([]);
});

it('queues a rebuild only for the videos watched since their last one', function () {
    $fresh = $this->video;
    $done = Video::factory()->ready()->create(['duration_seconds' => 40]);
    $pruned = Video::factory()->ready()->create(['duration_seconds' => 40]);
    $user = User::factory()->create();

    retentionWatch($fresh, $user, PlaybackEventType::Heartbeat, 10);
    retentionWatch($done, $user, PlaybackEventType::Heartbeat, 10, ['created_at' => now()->subHour()]);
    VideoRetention::rebuild($done, now());
    DB::table('video_retention_stats')->insert(['video_id' => $pruned->id, 'bucket_start_seconds' => 0, 'viewers' => 1, 'created_at' => now(), 'updated_at' => now()]);

    Queue::fake();
    $this->artisan('analytics:aggregate-retention')->assertSuccessful();

    Queue::assertPushed(AggregateVideoRetention::class, 2);
    Queue::assertPushed(AggregateVideoRetention::class, fn ($job) => $job->video->is($fresh));
    Queue::assertPushed(AggregateVideoRetention::class, fn ($job) => $job->video->is($pruned));
});

it('builds the curve from the queued job', function () {
    retentionWatch($this->video, User::factory()->create(), PlaybackEventType::Ended, 40);

    AggregateVideoRetention::dispatchSync($this->video);

    expect(retentionCurve($this->video))->toBe([0 => 1, 10 => 1, 20 => 1, 30 => 1]);
});
