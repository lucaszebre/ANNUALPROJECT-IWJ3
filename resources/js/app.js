document.addEventListener('alpine:init', () => {
    Alpine.data('hlsLessonPlayer', () => ({
        hls: null,
        error: false,

        async init() {
            const source = this.$el.dataset.playlist;
            const video = this.$refs.video;

            if (!source || !video) {
                console.error('[HLS] Source ou élément vidéo introuvable');
                this.error = true;
                return;
            }

            try {
                const { default: Hls } = await import(
                    'https://cdn.jsdelivr.net/npm/hls.js@1.6.13/+esm'
                );

                if (Hls.isSupported()) {
                    this.hls = new Hls({ enableWorker: true });

                    this.hls.on(Hls.Events.MANIFEST_PARSED, () => {
                        console.log('[HLS] Manifeste chargé');
                        this.populateQualities();
                    });

                    this.hls.on(Hls.Events.ERROR, (_event, data) => {
                        console.error('[HLS] Erreur', data);

                        if (data.fatal) {
                            this.error = true;
                            this.hls?.destroy();
                            this.hls = null;
                        }
                    });

                    this.hls.attachMedia(video);
                    this.hls.loadSource(source);
                    return;
                }

                if (video.canPlayType('application/vnd.apple.mpegurl')) {
                    video.addEventListener('error', () => {
                        console.error('[HLS] Erreur native', video.error);
                        this.error = true;
                    }, { once: true });

                    video.src = source;
                    return;
                }

                throw new Error('Aucun lecteur HLS compatible');
            } catch (error) {
                console.error('[HLS] Initialisation impossible', error);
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
