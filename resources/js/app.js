import codeEditor from './code-editor';
import { trackAllPlayback } from './playback-tracker';

// Alpine comes with Livewire (@livewireScripts): register the components before it starts.
document.addEventListener('alpine:init', () => {
    Alpine.data('codeEditor', codeEditor);

    Alpine.data('hlsLessonPlayer', () => ({
        hls: null,
        error: false,
        nativePlayback: false,
        reloadedAfterForbidden: false,
        initialTimecode: null,
        updateTimeline: null,
        currentTime: 0,
        duration: 0,
        isPlaying: false,
        isMuted: false,
        captionsEnabled: false,
        controlsVisible: true,
        hideControlsTimer: null,
        lastPointerType: 'mouse',
        ignoreNextClick: false,
        lastInput: 'mouse',

        async init() {
            const source = this.$el.dataset.playlist;
            const video = this.$refs.video;

            // Controls stay while paused; they fade out a few seconds after playback starts.
            this.$watch('isPlaying', (playing) => (playing ? this.showControls() : this.keepControls()));

            if (!source || !video) {
                this.error = true;
                return;
            }

            this.updateTimeline = () => {
                this.duration = Number.isFinite(video.duration) ? video.duration : 0;
                this.currentTime = Number.isFinite(video.currentTime) ? video.currentTime : 0;
                this.isPlaying = !video.paused && !video.ended;
                this.isMuted = video.muted || video.volume === 0;

                const timeline = this.$refs.timeline;
                if (timeline) {
                    timeline.max = String(this.duration || 0);
                    timeline.value = String(this.currentTime);
                }

                this.$el.querySelectorAll('[data-timecode]').forEach((marker) => {
                    const timecode = Number(marker.dataset.timecode);
                    const valid = Number.isFinite(timecode)
                        && timecode >= 0
                        && this.duration > 0
                        && timecode <= this.duration;

                    marker.hidden = !valid;
                    if (valid) {
                        marker.style.left = `${Math.min((timecode / this.duration) * 100, 100)}%`;
                    }
                });
            };

            video.addEventListener('timeupdate', this.updateTimeline);
            video.addEventListener('loadedmetadata', this.updateTimeline);
            video.addEventListener('durationchange', this.updateTimeline);
            video.addEventListener('play', this.updateTimeline);
            video.addEventListener('pause', this.updateTimeline);
            video.addEventListener('volumechange', this.updateTimeline);
            if (video.readyState >= 1) {
                this.updateTimeline();
            }

            const requestedTime = new URLSearchParams(window.location.search).get('t');

            if (requestedTime !== null && /^\d+(\.\d+)?$/.test(requestedTime)) {
                this.initialTimecode = Number(requestedTime);

                const seekToRequestedTime = () => {
                    if (Number.isFinite(video.duration) && video.duration > 0) {
                        this.seek(this.initialTimecode, false);
                        video.removeEventListener('loadedmetadata', seekToRequestedTime);
                        video.removeEventListener('durationchange', seekToRequestedTime);
                    }
                };

                video.addEventListener('loadedmetadata', seekToRequestedTime);
                video.addEventListener('durationchange', seekToRequestedTime);

                if (video.readyState >= 1) {
                    seekToRequestedTime();
                }
            }

            this.seekTranscriptHandler = (event) => {
                const startMs = Number(event.detail?.startMs);

                if (!Number.isFinite(startMs) || startMs < 0) {
                    return;
                }

                this.seek(startMs / 1000, false);
                video.play().catch(() => {});
            };

            window.addEventListener('seek-transcript', this.seekTranscriptHandler);

            try {
                const { default: Hls } = await import('hls.js');

                if (!Hls.isSupported()) {
                    this.useNative(video, source);
                    return;
                }

                this.hls = new Hls({ enableWorker: true });

                this.hls.on(Hls.Events.MANIFEST_PARSED, () => {
                    this.populateQualities();
                });

                this.hls.on(Hls.Events.FRAG_LOADED, () => {
                    this.reloadedAfterForbidden = false;
                });

                this.hls.on(Hls.Events.ERROR, (_event, data) => {
                    console.error('[HLS] Erreur', data);

                    if (data.fatal) {
                        if (data.response?.code === 403) {
                            if (!this.reloadedAfterForbidden) {
                                this.reloadedAfterForbidden = true;
                                this.hls.loadSource(source);
                                this.hls.startLoad();
                                return;
                            }
                        } else if (data.type === Hls.ErrorTypes.NETWORK_ERROR) {
                            this.hls.startLoad();
                            return;
                        } else if (data.type === Hls.ErrorTypes.MEDIA_ERROR) {
                            this.hls.recoverMediaError();
                            return;
                        }

                        this.hls?.destroy();
                        this.hls = null;
                        this.error = true;
                    }
                });

                this.hls.attachMedia(video);
                this.hls.loadSource(source);
            } catch (error) {
                console.error('[HLS] Initialisation impossible', error);

                this.hls?.destroy();
                this.hls = null;

                this.useNative(video, source);
            }
        },

        useNative(video, source) {
            if (video.canPlayType('application/vnd.apple.mpegurl')) {
                this.nativePlayback = true;

                video.addEventListener('error', () => {
                    console.error('[HLS] Erreur native', video.error);
                    this.error = true;
                }, { once: true });

                video.src = source;
                return;
            }

            this.error = true;
        },

        populateQualities() {
            this.hls.levels.forEach((level, index) => {
                const option = document.createElement('option');
                option.value = String(index);
                option.textContent = level.height
                    ? `${level.height}p`
                    : `${Math.round(level.bitrate / 1000)} kb/s`;

                this.$refs.quality.append(option);
            });
        },

        changeQuality() {
            if (this.hls) {
                this.hls.currentLevel = Number(this.$refs.quality.value);
            }
        },

        async togglePlayback() {
            const video = this.$refs.video;
            if (video.paused) {
                try {
                    await video.play();
                } catch (error) {
                    console.error('[Player] Lecture impossible', error);
                }
            } else {
                video.pause();
            }
            this.updateTimeline?.();
        },

        seekTo(value) {
            const seconds = Number(value);
            if (!Number.isFinite(seconds) || seconds < 0 || !Number.isFinite(this.$refs.video.duration)) {
                return;
            }
            this.$refs.video.currentTime = Math.min(seconds, this.$refs.video.duration);
        },

        toggleMute() {
            this.$refs.video.muted = !this.$refs.video.muted;
            this.updateTimeline?.();
        },

        setVolume(value) {
            const volume = Number(value);

            if (!Number.isFinite(volume)) {
                return;
            }

            const video = this.$refs.video;

            video.volume = Math.max(0, Math.min(1, volume));
            video.muted = volume === 0;

            this.updateTimeline?.();
        },

        setPlaybackRate(value) {
            const rate = Number(value);

            if (!Number.isFinite(rate) || rate <= 0) {
                return;
            }

            this.$refs.video.playbackRate = rate;
        },

        toggleCaptions() {
            const tracks = this.$refs.video.textTracks;

            if (!tracks || tracks.length === 0) {
                return;
            }

            this.captionsEnabled = !this.captionsEnabled;

            for (const track of tracks) {
                if (track.kind === 'subtitles' || track.kind === 'captions') {
                    track.mode = this.captionsEnabled ? 'showing' : 'disabled';
                }
            }
        },

        async toggleFullscreen() {
            const player = this.$el;
            const video = this.$refs.video;

            try {
                if (document.fullscreenElement) {
                    await document.exitFullscreen();
                    return;
                }

                if (player.requestFullscreen) {
                    await player.requestFullscreen();
                    return;
                }

                if (typeof video.webkitEnterFullscreen === 'function') {
                    video.webkitEnterFullscreen();
                }
            } catch (error) {
                console.error('[Player] Plein écran indisponible', error);
            }
        },

        formatTime(value) {
            if (!Number.isFinite(value) || value < 0) {
                return '0:00';
            }
            const total = Math.floor(value);
            const hours = Math.floor(total / 3600);
            const minutes = Math.floor((total % 3600) / 60);
            const seconds = total % 60;
            return hours > 0
                ? `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`
                : `${minutes}:${String(seconds).padStart(2, '0')}`;
        },

        addMarker(seconds) {
            const timecode = Number(seconds);
            if (!Number.isInteger(timecode) || timecode < 0 || !this.duration || timecode > this.duration) {
                return;
            }

            const markers = this.$refs.markers;
            if (!markers) {
                return;
            }

            const existing = [...markers.querySelectorAll('[data-timecode]')]
                .find((marker) => Number(marker.dataset.timecode) === timecode);

            if (existing) {
                const count = Number(existing.dataset.commentCount || 1) + 1;
                existing.dataset.commentCount = String(count);
                existing.setAttribute('aria-label', `Aller à ${this.formatTime(timecode)} (${count} commentaires)`);
                return;
            }

            const marker = document.createElement('button');
            marker.type = 'button';
            marker.dataset.timecode = String(timecode);
            marker.dataset.commentCount = '1';
            marker.style.left = `${(timecode / this.duration) * 100}%`;
            marker.className = 'pointer-events-auto absolute top-1/2 z-20 h-4 w-4 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-primary shadow';
            marker.setAttribute('aria-label', `Aller à ${this.formatTime(timecode)}`);
            marker.addEventListener('click', () => this.seek(timecode));
            markers.append(marker);
        },

        captureCurrentTime() {
            const currentTime = this.$refs.video.currentTime;

            if (Number.isFinite(currentTime) && currentTime >= 0) {
                this.$dispatch('lesson-player-current-time', {
                    seconds: Math.floor(currentTime),
                });

                const form = document.querySelector('[data-lesson-comment-form]');
                form?.scrollIntoView({
                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
                    block: 'center',
                });
                document.querySelector('#comment-body')?.focus({ preventScroll: true });
            }
        },

        seek(seconds, shouldScroll = true) {
            const video = this.$refs.video;
            const requested = Number(seconds);

            if (!Number.isFinite(requested) || requested < 0) {
                return;
            }

            video.currentTime = Number.isFinite(video.duration)
                ? Math.min(requested, video.duration)
                : requested;

            if (shouldScroll) {
                this.$el.scrollIntoView({
                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
                    block: 'center',
                });
            }
        },

        keepControls() {
            clearTimeout(this.hideControlsTimer);
            this.controlsVisible = true;
        },

        // True while a control is in use: a speed or quality menu has the focus, a control has
        // the keyboard focus, or (with a mouse) the pointer is on a control. Touch is left out of
        // the hover check: mobile browsers keep :hover on the last control tapped.
        controlsInUse(checkHover = true) {
            const active = document.activeElement;

            return [this.$refs.controls, this.$refs.commentControls].some((element) => {
                if (!element) {
                    return false;
                }

                const menuOpen = active?.tagName === 'SELECT' && element.contains(active);
                const hovered = checkHover && this.lastPointerType !== 'touch' && element.matches(':hover');

                return menuOpen || hovered || element.matches(':has(:focus-visible)');
            });
        },

        // Shows the controls, then hides them after 2.5 s without movement while the video plays.
        // While a control is in use the timer starts again, so they hide once it no longer is.
        showControls() {
            this.keepControls();
            this.hideControlsTimer = setTimeout(() => {
                if (!this.isPlaying) {
                    return;
                }

                if (this.controlsInUse()) {
                    this.showControls();
                } else {
                    this.controlsVisible = false;
                }
            }, 2500);
        },

        onPointerDown(event) {
            this.lastPointerType = event.pointerType;
            this.lastInput = event.pointerType;
            // A tap on hidden controls only reveals them: it must not also press the control
            // under the finger (the controls are visible again when the click is dispatched).
            this.ignoreNextClick = !this.controlsVisible && event.pointerType !== 'mouse';
        },

        // A menu keeps the focus after a pick, which would keep the bar up: give the focus back
        // after a pick with the mouse or a finger. Keyboard users keep it for the arrow keys.
        releaseMenu(event) {
            if (this.lastInput !== 'keyboard') {
                event.target.blur();
            }
        },

        ignoreRevealClick(event) {
            if (this.ignoreNextClick) {
                this.ignoreNextClick = false;
                event.preventDefault();
                event.stopPropagation();
            }
        },

        // The mouse left the player: hide now, unless a control has the focus. Browsers also send
        // a mouseleave after a tap, so touch input is left out.
        hideControls() {
            if (this.lastPointerType !== 'mouse') {
                return;
            }

            clearTimeout(this.hideControlsTimer);

            if (!this.isPlaying) {
                return;
            }

            if (this.controlsInUse(false)) {
                this.showControls();
            } else {
                this.controlsVisible = false;
            }
        },

        destroy() {
            clearTimeout(this.hideControlsTimer);

            if (this.seekTranscriptHandler) {
                window.removeEventListener('seek-transcript', this.seekTranscriptHandler);
            }

            this.hls?.destroy();
            const video = this.$refs.video;
            video?.removeEventListener('timeupdate', this.updateTimeline);
            video?.removeEventListener('loadedmetadata', this.updateTimeline);
            video?.removeEventListener('durationchange', this.updateTimeline);
            video?.removeEventListener('play', this.updateTimeline);
            video?.removeEventListener('pause', this.updateTimeline);
            video?.removeEventListener('volumechange', this.updateTimeline);
        },
    }));

    const csrf = () => document.querySelector('meta[name="csrf-token"]').content;

    async function postJson(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(body),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'Une erreur est survenue.');
        }
        return data;
    }

    Alpine.data('markdownEditor', (previewUrl) => ({
        tab: 'write',
        html: '',
        loading: false,

        async preview() {
            this.tab = 'preview';
            this.loading = true;
            try {
                this.html = (await postJson(previewUrl, { content: this.$refs.source.value })).html;
            } catch {
                this.html = '<p>Aperçu indisponible.</p>';
            } finally {
                this.loading = false;
            }
        },
    }));

    Alpine.data('lessonVideoUpload', (config) => ({
        status: config.status,       // null | uploaded | processing | ready | failed
        language: 'fr',
        uploading: false,
        progress: 0,
        error: null,
        timer: null,

        init() {
            if (['uploaded', 'processing'].includes(this.status)) this.poll();
        },

        async upload(event) {
            const file = event.target.files[0];
            if (!file) return;

            this.error = null;
            this.uploading = true;
            this.progress = 0;

            try {
                // 1. Signed URL, 2. PUT straight to S3, 3. create the video + queue transcoding.
                const target = await postJson(config.uploadUrl, { mime_type: file.type, size: file.size });
                await this.put(target, file);
                this.status = (await postJson(config.storeUrl, { language: this.language })).status;
                this.poll();
            } catch (e) {
                this.error = e.message;
            } finally {
                this.uploading = false;
                event.target.value = '';
            }
        },

        put(target, file) {
            return new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest(); // fetch has no upload progress
                xhr.open(target.method, target.url);
                Object.entries(target.headers).forEach(([k, v]) => xhr.setRequestHeader(k, v));
                xhr.upload.onprogress = (e) => {
                    if (e.lengthComputable) this.progress = Math.round((e.loaded / e.total) * 100);
                };
                xhr.onload = () => (xhr.status < 300 ? resolve() : reject(new Error('Le stockage a refusé la vidéo.')));
                xhr.onerror = () => reject(new Error('Impossible de joindre le stockage.'));
                xhr.send(file);
            });
        },

        poll() {
            clearTimeout(this.timer);
            this.timer = setTimeout(async () => {
                try {
                    const response = await fetch(config.statusUrl, { headers: { Accept: 'application/json' } });
                    if (response.ok) this.status = (await response.json()).status;
                } catch {}
                if (['uploaded', 'processing'].includes(this.status)) this.poll();
            }, 5000);
        },

        destroy() {
            clearTimeout(this.timer);
        },
    }));
});

document.addEventListener('DOMContentLoaded', () => trackAllPlayback());
