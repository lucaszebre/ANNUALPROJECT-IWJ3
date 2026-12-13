<section class="mt-6" aria-label="Résultats de recherche">
    <label for="global-search" class="sr-only">Rechercher un cours ou une notion</label>
    <input
        id="global-search"
        type="search"
        wire:model.live.debounce.300ms="search"
        placeholder="Ex. : fonction récursive"
        class="h-14 w-full rounded-tile border border-primary bg-white px-5 text-base text-ink shadow-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
    >

    @if ($term === '')
        <p class="mt-5 text-sm text-muted">Saisissez un cours, un mot ou une expression pour lancer la recherche.</p>
    @else
        <div class="mt-8 space-y-8">
            <section aria-labelledby="course-results-heading">
                <h2 id="course-results-heading" class="text-title-sm">Cours</h2>
                @if ($courses->isEmpty())
                    <p class="mt-3 text-sm text-muted">Aucun cours correspondant.</p>
                @else
                    <ul class="mt-3 divide-y divide-line rounded-panel border border-line bg-white">
                        @foreach ($courses as $course)
                            <li wire:key="course-result-{{ $course->id }}">
                                <a
                                    href="{{ $course->status === \App\Enums\CourseStatus::Published ? route('courses.show', $course) : route('teaching.courses.edit', $course) }}"
                                    class="block px-4 py-4 transition-colors hover:bg-canvas"
                                >
                                    <span class="font-semibold">{{ $course->title }}</span>
                                    <span class="mt-1 block text-xs text-muted">{{ $course->status === \App\Enums\CourseStatus::Published ? 'Cours' : 'Votre cours' }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section aria-labelledby="transcript-results-heading">
                <h2 id="transcript-results-heading" class="text-title-sm">Dans les transcriptions</h2>
                @if ($segments->isEmpty())
                    <p class="mt-3 text-sm text-muted">Aucun passage correspondant.</p>
                @else
                    <ol class="mt-3 space-y-3">
                        @foreach ($segments as $segment)
                            @php
                                $highlighted = str_replace(
                                    ['__MATCH_START__', '__MATCH_END__'],
                                    ['<mark class="rounded bg-amber-100 px-0.5">', '</mark>'],
                                    e($segment->highlighted_text),
                                );
                                $lesson = $segment->video->lesson;
                            @endphp
                            <li wire:key="transcript-result-{{ $segment->id }}">
                                <a
                                    href="{{ route('lessons.show', $lesson) }}?t={{ $segment->start_ms / 1000 }}"
                                    class="block rounded-panel border border-line bg-white p-4 transition-colors hover:border-primary hover:bg-canvas"
                                >
                                    <span class="text-xs font-semibold text-primary">{{ $lesson->course->title }} · {{ $lesson->title }}</span>
                                    <span class="mt-2 block text-xs text-muted">{{ gmdate('H:i:s', intdiv($segment->start_ms, 1000)) }}</span>
                                    <span class="mt-1 block text-sm leading-relaxed">{!! $highlighted !!}</span>
                                </a>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        </div>
    @endif
</section>
