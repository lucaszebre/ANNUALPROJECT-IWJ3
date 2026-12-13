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

        async init() {
            const source = this.$el.dataset.playlist;
            const video = this.$refs.video;

            if (!source || !video) {
                this.error = true;
                return;
            }

            const requestedTime = new URLSearchParams(window.location.search).get('t');

            if (requestedTime !== null && Number.isFinite(Number(requestedTime)) && Number(requestedTime) >= 0) {
                const seekToRequestedTime = () => {
                    video.currentTime = Number(requestedTime);
                };

                if (video.readyState >= 1) {
                    seekToRequestedTime();
                } else {
                    video.addEventListener('loadedmetadata', seekToRequestedTime, { once: true });
                }
            }

            this.seekTranscriptHandler = (event) => {
                const startMs = Number(event.detail?.startMs);

                if (!Number.isFinite(startMs) || startMs < 0) {
                    return;
                }

                video.currentTime = startMs / 1000;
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

        destroy() {
            if (this.seekTranscriptHandler) {
                window.removeEventListener('seek-transcript', this.seekTranscriptHandler);
            }

            this.hls?.destroy();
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
