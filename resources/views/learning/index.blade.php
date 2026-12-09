{{-- "Mes apprentissages" (Figma "10 · Mes apprentissages"): the courses the student follows and their progress. --}}
<x-layouts.app title="Mes apprentissages" active="learning">
    <div class="page-x pt-10 pb-10">
        <p class="text-2xs font-semibold leading-[1.55] text-primary">MES APPRENTISSAGES</p>
        <h1 class="mt-6 text-[clamp(2rem,5vw,2.5rem)] leading-[1.22] tracking-[-0.03em]">Un bon jour pour apprendre.</h1>
        <p class="mt-5 text-body-lg leading-[1.55] text-muted">
            Bonjour {{ Str::before(auth()->user()->name, ' ') }}.
            {{ $featured ? 'Reprenez votre cours, là où vous l’avez laissé.' : ($courses->isEmpty() ? 'Choisissez un cours pour commencer.' : 'Tous vos cours sont terminés, bravo !') }}
        </p>

        @if ($courses->isEmpty())
            <x-empty-state title="Vous ne suivez encore aucun cours" class="mt-10">
                Parcourez le catalogue pour trouver votre premier cours.
                <x-slot:action>
                    <x-button :href="route('catalog')">Voir le catalogue</x-button>
                </x-slot:action>
            </x-empty-state>
        @else
            <div class="mt-8 flex flex-wrap gap-4">
                @if ($inProgressCount)
                    <x-badge>{{ $inProgressCount }} cours en cours</x-badge>
                @endif
                @if ($finishedCount)
                    <x-badge>{{ trans_choice(':count cours terminé|:count cours terminés', $finishedCount) }}</x-badge>
                @endif
            </div>

            @if ($featured)
                <div class="mt-12 grid items-stretch gap-8 lg:grid-cols-[minmax(0,1fr)_408px]">
                    {{-- Figma "Reprendre votre cours" --}}
                    <section aria-labelledby="featured-course" class="flex min-h-[318px] flex-col rounded-[18px] bg-dark p-7">
                        <p class="text-2xs font-semibold leading-[1.55] text-lime">CONTINUER À APPRENDRE</p>
                        <h2 id="featured-course" class="mt-7 text-[clamp(1.75rem,4vw,2.125rem)] leading-[1.22] tracking-[-0.03em] text-white">{{ $featured->title }}</h2>
                        @if ($currentLesson)
                            <p class="mt-4 text-lg leading-[1.55] text-code-muted">
                                {{ $currentLesson->title }} · Leçon {{ str_pad($currentLessonNumber, 2, '0', STR_PAD_LEFT) }} sur {{ $featured->lessons_count }}
                            </p>
                        @endif
                        <x-progress-bar tone="dark" :percent="$featured->progress_percent" :label="'Progression dans '.$featured->title" class="mt-8" />
                        <div class="mt-5 flex flex-1 flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                            <p class="self-start text-sm leading-[1.55] text-code-muted">
                                {{ trans_choice('{0} Aucune leçon terminée|{1} 1 leçon terminée|[2,*] :count leçons terminées', $featured->completed_lessons_count) }} · {{ $featured->progress_percent }} %
                            </p>
                            <x-button variant="secondary" :href="route('courses.start', $featured)" class="sm:w-[278px]">
                                {{ $featured->completed_lessons_count ? 'Reprendre ma leçon' : 'Commencer le cours' }} →
                            </x-button>
                        </div>
                    </section>

                    {{-- Figma "Cartes / Vos prochaines activités" --}}
                    <section aria-labelledby="next-activities" class="rounded-[14px] border border-line bg-white p-[23px]">
                        <h2 id="next-activities" class="text-2xl leading-[1.55]">Ne perdez plus le fil.</h2>
                        @if ($nextActivities->isNotEmpty())
                            <ul class="mt-7 flex flex-col gap-4">
                                @foreach ($nextActivities as $activity)
                                    <li>
                                        <x-button variant="secondary" :href="route('lessons.show', $activity)" class="w-full">
                                            {{ $activity->exercise ? 'Exercice' : 'Quiz' }} · {{ $activity->title }}
                                        </x-button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <p class="mt-8 text-[15px] leading-[1.55] text-muted">Reprenez au bon timecode, posez une question sur le passage qui bloque et voyez vos progrès.</p>
                    </section>
                </div>
            @endif

            @if ($others->isNotEmpty())
                <section aria-labelledby="other-courses" class="mt-16">
                    <div class="flex flex-wrap items-baseline justify-between gap-4">
                        <h2 id="other-courses" class="text-[28px] leading-[1.55]">{{ $featured ? 'Vos autres cours' : 'Vos cours' }}</h2>
                        @if ($featured)
                            <a href="{{ route('courses.show', $featured) }}#programme" class="text-sm font-semibold text-primary hover:underline">Voir ma progression →</a>
                        @endif
                    </div>
                    <div class="mt-6 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($others as $course)
                            <x-learning-card :course="$course" />
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($organization)
                <p class="mt-14 text-label leading-[1.55] text-muted">Votre progression est enregistrée automatiquement dans votre organisation : {{ $organization->name }}.</p>
            @endif
        @endif
    </div>
</x-layouts.app>
