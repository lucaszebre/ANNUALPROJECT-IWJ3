
<x-layouts.app :title="$lesson->title" active="learning">
    <div class="page-x py-8 sm:py-10">
        <nav aria-label="Fil d’Ariane" class="mb-6 text-sm text-muted">
            <a href="{{ route('learning') }}" class="hover:text-primary hover:underline">Mes apprentissages</a>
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

                {{-- Video player --}}
                <section class="overflow-hidden rounded-panel bg-dark shadow-sm" aria-label="Lecteur vidéo">
                    @if ($lesson->video && $lesson->video->status === \App\Enums\VideoStatus::Ready)
                        <div
                            class="relative aspect-video bg-black"
                            x-data="hlsLessonPlayer"
                            data-playlist="{{ $lesson->video->playlistUrl() }}"
                        >
                            <video
                                x-ref="video"
                                class="h-full w-full"
                                controls
                                playsinline
                                preload="metadata"
                                aria-label="Vidéo de la leçon"
                                data-playback-events-url="{{ route('videos.playback-events.store', $lesson->video) }}"
                            >
                                @if (
                                    \Illuminate\Support\Facades\Route::has('videos.subtitles')
                                    && $lesson->video->transcript_status === \App\Enums\TranscriptStatus::Ready
                                )
                                    <track
                                        kind="subtitles"
                                        label="Sous-titres"
                                        src="{{ route('videos.subtitles', $lesson->video) }}"
                                        srclang="{{ $lesson->video->language->value }}"
                                    >
                                @endif
                            </video>

                            <div
                                class="absolute bottom-16 right-3"
                                x-show="!nativePlayback"
                                x-cloak
                            >
                                <label for="video-quality" class="sr-only">Qualité vidéo</label>

                                <select
                                    id="video-quality"
                                    x-ref="quality"
                                    x-on:change="changeQuality"
                                    class="max-w-32 rounded-field border border-white/30 bg-black/80 px-2 py-1.5 text-xs text-white"
                                    aria-label="Qualité vidéo"
                                >
                                    <option value="-1">Automatique</option>
                                </select>
                            </div>

                            <p
                                x-cloak
                                x-show="error"
                                role="status"
                                class="absolute inset-x-4 top-4 rounded-card bg-black/80 p-3 text-sm text-white"
                            >
                                La vidéo ne peut pas être lue pour le moment.
                            </p>
                        </div>

                    @elseif ($lesson->video && $lesson->video->status === \App\Enums\VideoStatus::Failed)
                        <div class="flex aspect-video items-center justify-center px-6 text-center text-sm text-white">
                            Le traitement de cette vidéo a échoué. Merci de contacter votre enseignant.
                        </div>

                    @elseif ($lesson->video)
                        <div class="flex aspect-video items-center justify-center px-6 text-center text-sm text-white">
                            La vidéo est en cours de préparation. Elle sera disponible ici dès que le traitement sera terminé.
                        </div>

                    @else
                        <div class="flex aspect-video items-center justify-center px-6 text-center text-sm text-white/70">
                            Cette leçon ne contient pas de vidéo.
                        </div>
                    @endif
                </section>

                {{-- Lesson content --}}
                <section class="rounded-panel border border-line bg-white p-5 sm:p-8">
                    <h2 class="text-title-sm">Contenu de la leçon</h2>

                    @if ($markdown)
                        <x-prose as="article" class="mt-5">
                            {!! $markdown !!}
                        </x-prose>
                    @else
                        <p class="mt-4 text-sm text-muted">
                            Aucun contenu textuel n’a été ajouté à cette leçon.
                        </p>
                    @endif
                </section>

                {{-- Exercise --}}
                @if ($lesson->exercise)
                    <livewire:exercise-editor :exercise="$lesson->exercise" />
                @endif

                {{-- Quiz --}}
                @if ($canTakeQuiz && $lesson->quiz)
                    <section class="rounded-panel border border-line bg-white p-5 sm:p-8">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p class="text-2xs font-semibold uppercase tracking-wide text-primary">
                                    Évaluation
                                </p>

                                <h2 class="mt-1 text-title-sm">
                                    Quiz de la leçon
                                </h2>

                                <p class="mt-2 text-sm text-muted">
                                    {{ $lesson->quiz->questions->count() }} question(s) ·
                                    Réussite à partir de
                                    {{ $lesson->quiz->pass_threshold_percent }} %
                                </p>
                            </div>
                        </div>

                        {{-- Latest quiz attempt --}}
                        @if ($quizAttempt)
                            <div
                                class="mt-5 rounded-tile p-4 {{ $quizAttempt->passed ? 'bg-soft text-primary' : 'bg-canvas text-ink' }}"
                                role="status"
                            >
                                <p class="font-semibold">
                                    {{ $quizAttempt->passed
                                        ? 'Félicitations, quiz réussi !'
                                        : 'Quiz non réussi.' }}
                                </p>

                                <p class="mt-1 text-sm">
                                    Votre score : {{ $quizAttempt->score_percent }} %
                                </p>

                                @if ($quizAttempt->passed)
                                    @if ($isEnrolledStudent)
                                        <p class="mt-1 text-sm">
                                            Cette leçon est maintenant terminée. Vous avez validé ce quiz.
                                        </p>
                                    @else
                                        <p class="mt-1 text-sm">
                                            Quiz réussi en mode test. Votre essai ne modifie pas la progression des étudiants.
                                        </p>
                                    @endif
                                @else
                                    <p class="mt-1 text-sm">
                                        Vous pouvez réessayer pour obtenir le score nécessaire.
                                    </p>
                                @endif
                            </div>
                        @endif

                        @if ($lesson->quiz->questions->isNotEmpty())

                            {{-- Do not offer another attempt after success --}}
                            @if (! ($quizAttempt?->passed ?? false))
                                <form
                                    method="POST"
                                    action="{{ route('lessons.quiz.submit', $lesson) }}"
                                    class="mt-6 space-y-6"
                                >
                                    @csrf

                                    @foreach ($lesson->quiz->questions->sortBy('position') as $question)
                                        <fieldset class="rounded-tile border border-line p-4">
                                            <legend class="px-1 font-semibold text-ink">
                                                {{ $loop->iteration }}. {{ $question->prompt }}
                                            </legend>

                                            <p class="mb-3 mt-2 text-xs text-muted">
                                                {{ $question->multiple
                                                    ? 'Plusieurs réponses possibles'
                                                    : 'Une seule réponse possible' }}
                                            </p>

                                            <div class="space-y-3">
                                                @foreach ($question->choices as $choice)
                                                    <label class="flex cursor-pointer items-start gap-3 rounded-tile p-2 text-sm text-ink hover:bg-canvas">
                                                        <input
                                                            type="{{ $question->multiple ? 'checkbox' : 'radio' }}"
                                                            name="answers[{{ $question->id }}][]"
                                                            value="{{ $choice->id }}"
                                                            @if (! $question->multiple) required @endif
                                                            class="mt-0.5 border-line text-primary focus:ring-primary"
                                                        >

                                                        <span>{{ $choice->label }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </fieldset>
                                    @endforeach

                                    {{-- Validation errors --}}
                                    @if ($errors->any())
                                        <div
                                            class="rounded-tile border border-red-200 bg-red-50 p-4 text-sm text-red-700"
                                            role="alert"
                                        >
                                            <p class="font-semibold">
                                                Impossible de soumettre le quiz :
                                            </p>

                                            <ul class="mt-2 list-inside list-disc">
                                                @foreach ($errors->all() as $error)
                                                    <li>{{ $error }}</li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif

                                    <x-button type="submit" class="w-full">
                                        Soumettre mes réponses
                                    </x-button>
                                </form>
                            @endif

                        @else
                            <p class="mt-5 text-sm text-muted">
                                Ce quiz ne contient aucune question pour le moment.
                            </p>
                        @endif
                    </section>
                @endif

                {{-- Comments --}}
                @livewire('lessons.lesson-comments', ['lesson' => $lesson])

                @can('moderateLesson', [\App\Models\Comment::class, $lesson])
                    @livewire('lessons.comment-moderation', ['lesson' => $lesson])
                @endcan

                {{-- Previous / next lesson --}}
                <div class="flex flex-col gap-3 border-t border-line pt-5 sm:flex-row sm:items-center sm:justify-between">
                    @if ($previousLesson)
                        @if (in_array($previousLesson->id, $lockedLessonIds, true))
                            <span
                                aria-disabled="true"
                                class="cursor-not-allowed text-sm text-muted opacity-60"
                            >
                                ← {{ $previousLesson->title }}
                                <span class="sr-only">(leçon verrouillée)</span>
                            </span>
                        @else
                            <a
                                href="{{ route('lessons.show', $previousLesson) }}"
                                class="text-sm font-semibold text-primary hover:underline"
                            >
                                ← {{ $previousLesson->title }}
                            </a>
                        @endif
                    @else
                        <span class="text-sm text-muted">Première leçon</span>
                    @endif

                    @if ($nextLesson)
                        @if (in_array($nextLesson->id, $lockedLessonIds, true))
                            <span
                                aria-disabled="true"
                                class="cursor-not-allowed text-sm text-muted opacity-60"
                            >
                                {{ $nextLesson->title }} →
                                <span class="sr-only">(leçon verrouillée)</span>
                            </span>
                        @else
                            <a
                                href="{{ route('lessons.show', $nextLesson) }}"
                                class="text-sm font-semibold text-primary hover:underline"
                            >
                                {{ $nextLesson->title }} →
                            </a>
                        @endif
                    @else
                        <span class="text-sm text-muted">Dernière leçon</span>
                    @endif
                </div>
            </div>

            {{-- Course sidebar --}}
            <aside class="rounded-panel border border-line bg-white p-5 lg:sticky lg:top-24">
                <h2 class="font-display text-lg font-bold">
                    Dans ce cours
                </h2>

                <p class="mt-1 text-xs text-muted">
                    {{ count($completedIds) }} leçon(s) terminée(s)
                    sur {{ $lessons->count() }}
                </p>

                <ol class="mt-4 space-y-1">
                    @foreach ($lessons as $item)
                        <li>
                            @if (in_array($item->id, $lockedLessonIds, true))
                                <span
                                    aria-disabled="true"
                                    @class([
                                        'flex cursor-not-allowed items-start gap-3 rounded-tile px-3 py-3 text-sm opacity-60',
                                        'text-muted' => ! $item->is($lesson),
                                    ])
                                >
                                    <span class="mt-0.5 shrink-0 text-xs" aria-hidden="true">
                                        {{ $item->position }}
                                    </span>

                                    <span>
                                        {{ $item->title }}
                                        <span class="sr-only">(leçon verrouillée)</span>
                                    </span>
                                </span>
                            @else
                                <a
                                    href="{{ route('lessons.show', $item) }}"
                                    @class([
                                        'flex items-start gap-3 rounded-tile px-3 py-3 text-sm transition-colors',
                                        'bg-soft text-primary font-semibold' => $item->is($lesson),
                                        'text-muted hover:bg-canvas hover:text-ink' => ! $item->is($lesson),
                                    ])
                                    @if ($item->is($lesson)) aria-current="step" @endif
                                >
                                    <span class="mt-0.5 shrink-0 text-xs" aria-hidden="true">
                                        {{ in_array($item->id, $completedIds, true) ? '✓' : $item->position }}
                                    </span>

                                    <span>{{ $item->title }}</span>
                                </a>
                            @endif
                        </li>
                    @endforeach
                </ol>

                {{-- Progress tracking --}}
                @if ($canTrackProgress)
                    @if ($completionSource !== null)
                        <p
                            class="mt-5 flex items-center gap-2 rounded-tile bg-soft px-3 py-3 text-sm font-semibold text-primary"
                            role="status"
                        >
                            <span aria-hidden="true">✓</span>
                            Leçon terminée
                        </p>

                        @if ($completionSource === \App\Enums\CompletionSource::Manual->value)
                            <form
                                method="POST"
                                action="{{ route('lessons.uncomplete', $lesson) }}"
                                class="mt-2"
                            >
                                @csrf
                                @method('DELETE')

                                <x-button
                                    type="submit"
                                    variant="ghost"
                                    size="sm"
                                    class="w-full"
                                >
                                    Marquer comme non terminée
                                </x-button>
                            </form>
                        @endif

                    @elseif ($isEnrolledStudent && $isManualCompletion)
                        <form
                            method="POST"
                            action="{{ route('lessons.complete', $lesson) }}"
                            class="mt-5"
                        >
                            @csrf

                            <x-button type="submit" class="w-full">
                                Marquer comme terminée
                            </x-button>
                        </form>

                    @else
                        <p class="mt-5 rounded-tile bg-canvas px-3 py-3 text-sm text-muted">
                            {{ $lesson->exercise
                                ? 'Réussissez l’exercice'
                                : 'Réussissez le quiz' }}
                            pour terminer cette leçon.
                        </p>
                    @endif
                @endif
            </aside>
        </div>
    </div>
</x-layouts.app>
