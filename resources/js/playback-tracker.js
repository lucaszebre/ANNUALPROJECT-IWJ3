/**
 * Playback events for the teacher's drop-off curve (#36, #37).
 *
 * Any <video data-playback-events-url="…"> is tracked: play, pause, seek, ended, and a heartbeat
 * every 10 s while it plays. Events wait in a queue and leave in one request every 30 s, and with
 * `keepalive` when the page is hidden or left, so playback never waits for the network. Analytics
 * are best effort: a failed request is dropped, never retried in a loop.
 */

const HEARTBEAT_MS = 10_000;
const FLUSH_MS = 30_000;
const MAX_EVENTS_PER_REQUEST = 100; // config('videos.playback_events_per_request')

export function trackPlayback(video, url) {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const playbackSession = crypto.randomUUID();
    let queue = [];
    let heartbeat = null;

    const record = (event) => {
        queue.push({
            event,
            position: Math.max(0, Math.floor(video.currentTime)),
            at: new Date().toISOString(),
        });
    };

    const flush = (keepalive = false) => {
        while (queue.length > 0) {
            const events = queue.splice(0, MAX_EVENTS_PER_REQUEST);

            fetch(url, {
                method: 'POST',
                keepalive,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ playback_session: playbackSession, events }),
            }).catch(() => {});
        }
    };

    const stopHeartbeat = () => {
        clearInterval(heartbeat);
        heartbeat = null;
    };

    video.addEventListener('play', () => {
        record('play');
        stopHeartbeat();
        heartbeat = setInterval(() => record('heartbeat'), HEARTBEAT_MS);
    });

    video.addEventListener('pause', () => {
        // The browser fires pause just before ended: ended is the event that matters then.
        if (!video.ended) {
            record('pause');
        }
        stopHeartbeat();
    });

    video.addEventListener('seeked', () => record('seek'));

    video.addEventListener('ended', () => {
        record('ended');
        stopHeartbeat();
        flush();
    });

    const timer = setInterval(() => flush(), FLUSH_MS);
    const onHidden = () => {
        if (document.visibilityState === 'hidden') {
            flush(true);
        }
    };
    const onPageHide = () => flush(true);

    document.addEventListener('visibilitychange', onHidden);
    window.addEventListener('pagehide', onPageHide);

    return () => {
        flush(true);
        stopHeartbeat();
        clearInterval(timer);
        document.removeEventListener('visibilitychange', onHidden);
        window.removeEventListener('pagehide', onPageHide);
    };
}

export function trackAllPlayback(root = document) {
    root.querySelectorAll('video[data-playback-events-url]').forEach((video) => {
        trackPlayback(video, video.dataset.playbackEventsUrl);
    });
}
