document.addEventListener('alpine:init', () => {
    Alpine.data('hlsLessonPlayer', () => ({
        hls: null,
        error: false,
        nativePlayback: false,

        async init() {
            const source = this.$el.dataset.playlist;
            const video = this.$refs.video;

            if (!source || !video) {
                this.error = true;
                return;
            }

            try {
                const { default: Hls } = await import('hls.js');

                if (Hls.isSupported()) {
                    this.hls = new Hls({
                        enableWorker: true,
                    });

                    this.hls.on(Hls.Events.MANIFEST_PARSED, () => {
                        this.populateQualities();
                    });

                    this.hls.on(Hls.Events.ERROR, (_event, data) => {
                        console.error('[HLS] Erreur', data);

                        if (data.fatal) {
                            this.hls?.destroy();
                            this.hls = null;
                            this.error = true;
                        }
                    });

                    this.hls.attachMedia(video);
                    this.hls.loadSource(source);

                    return;
                }

                this.useNative(video, source);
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

        destroy() {
            this.hls?.destroy();
        },
    }));
});
