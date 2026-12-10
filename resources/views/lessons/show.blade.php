<x-layouts.app :title="$lesson->title" active="learning">
    <div class="page-x py-8 sm:py-10">
        <nav aria-label="Fil d’Ariane" class="mb-6 text-sm text-muted">
            <span>Mes apprentissages</span>
            <span class="mx-2" aria-hidden="true">/</span>
            <span>{{ $course->title }}</span>
        </nav>

        <div class="mb-6">
            <p class="text-2xs font-semibold uppercase tracking-wide text-primary">{{ $course->title }}</p>
            <h1 class="mt-2 text-title-lg">{{ $lesson->title }}</h1>
            @if ($lessonNumber !== null)
                <p class="mt-2 text-sm text-muted">
                    Leçon {{ $lessonNumber }} sur {{ $lessons->count() }}
                </p>
            @endif
        </div>

        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0 space-y-6">
                <section class="overflow-hidden rounded-panel bg-dark shadow-sm" aria-label="Lecteur vidéo">
                    @if ($lesson->video && $lesson->video->status === \App\Enums\VideoStatus::Ready)
                        <div class="relative aspect-video bg-black" x-data="hlsLessonPlayer"
                            x-on:lesson-player-current-time-request.window="captureCurrentTime()"
                            x-on:lesson-player-seek.window="seek($event.detail.seconds)"
                            data-playlist="{{ $lesson->video->playlistUrl() }}"
                            data-lesson-player>
                            <video x-ref="video" data-lesson-video class="h-full w-full" controls playsinline preload="metadata" aria-label="Vidéo de la leçon">
                                @if (\Illuminate\Support\Facades\Route::has('videos.subtitles') && $lesson->video->transcript_status === \App\Enums\TranscriptStatus::Ready)
                                    <track kind="subtitles" label="Sous-titres"
                                        src="{{ route('videos.subtitles', $lesson->video) }}"
                                        srclang="{{ $lesson->video->language->value }}">
                                @endif
                            </video>
                            <div class="pointer-events-none absolute inset-x-4 bottom-24 z-10">
                                @can('create', [\App\Models\Comment::class, $lesson])
                                    <div class="flex justify-start">
                                        <button type="button" x-on:click="$dispatch('lesson-player-current-time-request')"
                                            class="pointer-events-auto rounded-field bg-black/75 px-3 py-2 text-xs font-semibold text-white shadow hover:bg-black/90">
                                            Commenter à l’instant actuel
                                        </button>
                                    </div>
                                @endcan
                            </div>
                            @if ($markers->isNotEmpty())
                                @php($videoDuration = $lesson->video->duration_seconds)
                                <div data-player-timeline
                                    class="pointer-events-none absolute inset-x-4 bottom-12 z-10"
                                    @if ($videoDuration === null || $videoDuration <= 0) hidden @endif>
                                    <p class="sr-only">Repères des commentaires sur la vidéo</p>
                                    <div class="relative h-8" role="group" aria-label="Repères des commentaires sur la vidéo">
                                        <div class="absolute inset-x-0 top-1/2 h-1 -translate-y-1/2 rounded-full bg-black/40 shadow"></div>
                                        @foreach ($markers as $timecode => $timecodedComments)
                                            @php($seconds = (int) $timecode)
                                            @php($position = $videoDuration > 0 ? min(($seconds / $videoDuration) * 100, 100) : 0)
                                            <button type="button"
                                                data-timecode="{{ $seconds }}"
                                                style="left: {{ $position }}%"
                                                x-on:click="$dispatch('lesson-player-seek', { seconds: {{ $seconds }} })"
                                                class="pointer-events-auto absolute top-1/2 h-5 w-5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-primary shadow"
                                                aria-label="Aller à {{ gmdate($seconds >= 3600 ? 'H:i:s' : 'i:s', $seconds) }}{{ $timecodedComments->count() > 1 ? ' ('.$timecodedComments->count().' commentaires)' : '' }}">
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                            <div
                                class="absolute right-3 top-3"
                                x-show="!nativePlayback"
                                x-cloak
                            >
                                <label for="video-quality" class="sr-only">Qualité vidéo</label>
                                <select id="video-quality" x-ref="quality" x-on:change="changeQuality" class="max-w-32 rounded-field border border-white/30 bg-black/80 px-2 py-1.5 text-xs text-white" aria-label="Qualité vidéo">
                                    <option value="-1">Automatique</option>
                                </select>
                            </div>
                            <p x-cloak x-show="error" role="status" class="absolute inset-x-4 top-4 rounded-card bg-black/80 p-3 text-sm text-white">La vidéo ne peut pas être lue pour le moment.</p>
                        </div>
                    @elseif ($lesson->video && $lesson->video->status === \App\Enums\VideoStatus::Failed)
                        <div class="flex aspect-video items-center justify-center px-6 text-center text-sm text-white">
                            Le traitement de cette vidéo a échoué. Merci de contacter votre enseignant.
                        </div>
                    @elseif ($lesson->video)
                        <div class="flex aspect-video items-center justify-center px-6 text-center text-sm text-white">La vidéo est en cours de préparation. Elle sera disponible ici dès que le traitement sera terminé.</div>
                    @else
                        <div class="flex aspect-video items-center justify-center px-6 text-center text-sm text-white/70">Cette leçon ne contient pas de vidéo.</div>
                    @endif
                </section>

                <section class="rounded-panel border border-line bg-white p-5 sm:p-8">
                    <h2 class="text-title-sm">Contenu de la leçon</h2>
                    @if ($markdown)
                        <article class="prose prose-slate mt-5 max-w-none prose-headings:font-display prose-a:text-primary prose-code:rounded prose-code:bg-canvas prose-code:px-1 prose-pre:overflow-x-auto">{!! $markdown !!}</article>
                    @else
                        <p class="mt-4 text-sm text-muted">Aucun contenu textuel n’a été ajouté à cette leçon.</p>
                    @endif
                </section>

                @livewire('lessons.lesson-comments', ['lesson' => $lesson])

                @can('viewUnansweredInbox', \App\Models\Comment::class)
                    <a href="{{ route('teaching.comments.unanswered') }}"
                        class="inline-flex text-sm font-semibold text-primary hover:underline">
                        Voir les commentaires sans réponse
                    </a>
                @endcan

                @can('moderateLesson', [\App\Models\Comment::class, $lesson])
                    @livewire('lessons.comment-moderation', ['lesson' => $lesson])
                @endcan

                <div class="flex flex-col gap-3 border-t border-line pt-5 sm:flex-row sm:items-center sm:justify-between">
                    @if ($previousLesson)
                        @if (in_array($previousLesson->id, $lockedLessonIds, true))
                            <span aria-disabled="true" class="cursor-not-allowed text-sm text-muted opacity-60">
                                ← {{ $previousLesson->title }} <span class="sr-only">(leçon verrouillée)</span>
                            </span>
                        @else
                            <a href="{{ route('lessons.show', $previousLesson) }}" class="text-sm font-semibold text-primary hover:underline">← {{ $previousLesson->title }}</a>
                        @endif
                    @else
                        <span class="text-sm text-muted">Première leçon</span>
                    @endif
                    @if ($nextLesson)
                        @if (in_array($nextLesson->id, $lockedLessonIds, true))
                            <span aria-disabled="true" class="cursor-not-allowed text-sm text-muted opacity-60">
                                {{ $nextLesson->title }} → <span class="sr-only">(leçon verrouillée)</span>
                            </span>
                        @else
                            <a href="{{ route('lessons.show', $nextLesson) }}" class="text-sm font-semibold text-primary hover:underline">{{ $nextLesson->title }} →</a>
                        @endif
                    @else
                        <span class="text-sm text-muted">Dernière leçon</span>
                    @endif
                </div>
            </div>

            <aside class="rounded-panel border border-line bg-white p-5 lg:sticky lg:top-24">
                <h2 class="font-display text-lg font-bold">Dans ce cours</h2>
                <p class="mt-1 text-xs text-muted">{{ count($completedIds) }} leçon(s) terminée(s) sur {{ $lessons->count() }}</p>
                <ol class="mt-4 space-y-1">
                    @foreach ($lessons as $item)
                        <li>
                            @if (in_array($item->id, $lockedLessonIds, true))
                                <span aria-disabled="true" @class(['flex cursor-not-allowed items-start gap-3 rounded-tile px-3 py-3 text-sm opacity-60', 'text-muted' => ! $item->is($lesson)])>
                                    <span class="mt-0.5 shrink-0 text-xs" aria-hidden="true">{{ $item->position }}</span>
                                    <span>{{ $item->title }} <span class="sr-only">(leçon verrouillée)</span></span>
                                </span>
                            @else
                                <a href="{{ route('lessons.show', $item) }}"
                                    @class(['flex items-start gap-3 rounded-tile px-3 py-3 text-sm transition-colors', 'bg-soft text-primary font-semibold' => $item->is($lesson), 'text-muted hover:bg-canvas hover:text-ink' => ! $item->is($lesson)])
                                    @if ($item->is($lesson)) aria-current="step" @endif>
                                    <span class="mt-0.5 shrink-0 text-xs" aria-hidden="true">{{ in_array($item->id, $completedIds, true) ? '✓' : $item->position }}</span>
                                    <span>{{ $item->title }}</span>
                                </a>
                            @endif
                        </li>
                    @endforeach
                </ol>

                @if ($isEnrolledStudent)
                    @if (in_array($lesson->id, $completedIds, true))
                        <p class="mt-5 flex items-center gap-2 rounded-tile bg-soft px-3 py-3 text-sm font-semibold text-primary" role="status"><span aria-hidden="true">✓</span> Leçon terminée</p>
                    @else
                        <form method="POST" action="{{ route('lessons.complete', $lesson) }}" class="mt-5">
                            @csrf
                            <x-button type="submit" class="w-full">Marquer comme terminée</x-button>
                        </form>
                    @endif
                @endif
            </aside>
        </div>
    </div>
</x-layouts.app>
