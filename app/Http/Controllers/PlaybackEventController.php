<?php

namespace App\Http\Controllers;

use App\Enums\VideoStatus;
use App\Http\Requests\StorePlaybackEventsRequest;
use App\Models\Lesson;
use App\Models\PlaybackEvent;
use App\Models\Video;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Records the play, pause, seek, heartbeat and ended events of a student watching a video: the
 * data behind the teacher's drop-off curve (#37). The player sends them in batches, so a whole
 * batch is one insert.
 */
class PlaybackEventController extends Controller
{
    public function store(StorePlaybackEventsRequest $request, Video $video): Response
    {
        abort_unless($video->status === VideoStatus::Ready, 404);

        /** @var Lesson $lesson */
        $lesson = $video->lesson;

        // The course owner and admins can watch to check the video: that is not a student dropping off.
        if ($request->user()->can('update', $lesson->course)) {
            return response()->noContent();
        }

        $now = now();

        /** @var list<array{event: string, position: int, at: string}> $events */
        $events = $request->validated('events');

        $rows = array_map(fn (array $event) => [
            'organization_id' => $video->organization_id,
            'video_id' => $video->id,
            'user_id' => $request->user()->id,
            'playback_session' => $request->validated('playback_session'),
            'event' => $event['event'],
            'position_seconds' => $video->duration_seconds === null ? $event['position'] : min($event['position'], $video->duration_seconds),
            // Accepted up to 5 minutes ahead (clock drift), but never stored in the future.
            'occurred_at' => Carbon::parse($event['at'])->min($now),
            'created_at' => $now,
            'updated_at' => $now,
        ], $events);

        PlaybackEvent::query()->insert($rows);

        return response()->noContent();
    }
}
