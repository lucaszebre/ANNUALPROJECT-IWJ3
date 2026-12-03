document.addEventListener('alpine:init', () => {
    Alpine.data('hlsLessonPlayer', () => ({
        hls: null,
        error: false,

        async init() {
            const source = this.$el.dataset.playlist;
            const video = this.$refs.video;

            // Safari and iOS provide native HLS playback.
            if (video.canPlayType('application/vnd.apple.mpegurl')) {
                video.src = source;
                video.addEventListener('error', () => { this.error = true; }, { once: true });
                return;
            }

            try {
                const { default: Hls } = await import('https://cdn.jsdelivr.net/npm/hls.js@1.6.13/+esm');
                if (!Hls.isSupported()) {
                    this.error = true;
                    return;
                }

                this.hls = new Hls({ enableWorker: true });
                this.hls.loadSource(source);
                this.hls.attachMedia(video);
                this.hls.on(Hls.Events.MANIFEST_PARSED, () => this.populateQualities());
                this.hls.on(Hls.Events.ERROR, (_event, data) => {
                    if (data.fatal) {
                        this.error = true;
                        this.hls.destroy();
                        this.hls = null;
                    }
                });
            } catch {
                this.error = true;
            }
        },

        populateQualities() {
            this.hls.levels.forEach((level, index) => {
                const option = document.createElement('option');
                option.value = String(index);
                option.textContent = level.height ? `${level.height}p` : `${Math.round(level.bitrate / 1000)} kb/s`;
                this.$refs.quality.append(option);
            });
        },

        changeQuality() {
            if (this.hls) this.hls.currentLevel = Number(this.$refs.quality.value);
        },

        destroy() {
            this.hls?.destroy();
        },
    }));
});
