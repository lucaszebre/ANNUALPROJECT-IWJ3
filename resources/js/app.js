document.addEventListener('alpine:init', () => {
    Alpine.data('hlsLessonPlayer', () => ({
        hls: null,
        error: false,
        nativePlayback: false,
        reloadedAfterForbidden: false,
        initialTimecode: null,
        updateTimeline: null,

        async init() {
            const source = this.$el.dataset.playlist;
            const video = this.$refs.video;

            if (!source || !video) {
                this.error = true;
                return;
            }

            this.updateTimeline = () => {
                const timeline = this.$el.querySelector('[data-player-timeline]');
                if (!timeline) {
                    return;
                }

                const duration = video.duration;
                const hasDuration = Number.isFinite(duration) && duration > 0;
                if (!hasDuration) {
                    return;
                }

                timeline.hidden = false;

                timeline.querySelectorAll('[data-timecode]').forEach((marker) => {
                    const timecode = Number(marker.dataset.timecode);
                    const isWithinDuration = Number.isFinite(timecode)
                        && timecode >= 0
                        && timecode <= duration;

                    marker.hidden = !isWithinDuration;
                    if (isWithinDuration) {
                        marker.style.left = `${Math.min((timecode / duration) * 100, 100)}%`;
                    }
                });
            };
            video.addEventListener('loadedmetadata', this.updateTimeline);
            video.addEventListener('durationchange', this.updateTimeline);
            if (video.readyState >= 1) {
                this.updateTimeline();
            }

            const requestedTime = new URLSearchParams(window.location.search).get('t');
            if (requestedTime !== null && /^\d+$/.test(requestedTime)) {
                this.initialTimecode = Number(requestedTime);
                const seekToRequestedTime = () => {
                    if (Number.isFinite(video.duration)) {
                        this.seek(this.initialTimecode);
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

                // Keep native playback as a fallback if the bundled module fails.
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

        seek(seconds) {
            const video = this.$refs.video;
            const requested = Number(seconds);

            if (!Number.isFinite(requested) || requested < 0) {
                return;
            }

            video.currentTime = Number.isFinite(video.duration)
                ? Math.min(requested, video.duration)
                : requested;
            this.$el.scrollIntoView({
                behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
                block: 'center',
            });
        },

        destroy() {
            this.hls?.destroy();
            this.$refs.video?.removeEventListener('loadedmetadata', this.updateTimeline);
            this.$refs.video?.removeEventListener('durationchange', this.updateTimeline);
        },
    }));

});
