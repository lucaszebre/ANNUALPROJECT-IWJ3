<?php

namespace App\Http\Requests;

use App\Enums\PlaybackEventType;
use App\Models\Video;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A batch of playback events sent by the player (resources/js/playback-tracker.js).
 */
class StorePlaybackEventsRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Video $video */
        $video = $this->route('video');

        return Gate::allows('view', $video->lesson);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Video $video */
        $video = $this->route('video');

        return [
            'playback_session' => ['required', 'uuid'],
            'events' => ['required', 'array', 'min:1', 'max:'.config('videos.playback_events_per_request')],
            'events.*.event' => ['required', Rule::enum(PlaybackEventType::class)],
            // Far past the end of the video (known once transcoded) is a forged event. A few seconds
            // past it is not: the HLS stream can be slightly longer than the rounded duration.
            'events.*.position' => ['required', 'integer', 'min:0', 'max:'.(($video->duration_seconds ?? 86_400) + 5)],
            // The browser's clock: an event kept in the queue a long time, or from the future, is refused.
            'events.*.at' => ['required', 'date', 'after:-1 day', 'before:+5 minutes'],
        ];
    }
}
