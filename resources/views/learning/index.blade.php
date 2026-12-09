{{-- "Mes apprentissages": the courses the student follows and their progress. --}}
<x-layouts.app title="Mes apprentissages" active="learning">
    <div class="page-x pt-9 pb-16">
        <x-badge>MES APPRENTISSAGES</x-badge>
        <h1 class="mt-6 text-[clamp(2rem,5vw,2.75rem)] leading-[1.22] tracking-[-0.03em]">Reprenez là où vous vous êtes arrêté.</h1>

        @if ($inProgress->isEmpty() && $finished->isEmpty())
            <x-empty-state title="Vous ne suivez encore aucun cours" icon="inbox" class="mt-10">
                Parcourez le catalogue pour trouver votre premier cours.
                <x-slot:action>
                    <x-button :href="route('catalog')">Voir le catalogue</x-button>
                </x-slot:action>
            </x-empty-state>
        @else
            <section aria-labelledby="learning-in-progress" class="mt-10">
                <h2 id="learning-in-progress" class="text-title-sm">En cours</h2>
                @if ($inProgress->isEmpty())
                    <p class="mt-4 text-sm text-muted">Tous vos cours sont terminés, bravo !</p>
                @else
                    <div class="mt-5 grid gap-x-6 gap-y-[14px] sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($inProgress as $course)
                            <x-learning-card :course="$course" />
                        @endforeach
                    </div>
                @endif
            </section>

            @if ($finished->isNotEmpty())
                <section aria-labelledby="learning-finished" class="mt-12">
                    <h2 id="learning-finished" class="text-title-sm">Terminés</h2>
                    <div class="mt-5 grid gap-x-6 gap-y-[14px] sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($finished as $course)
                            <x-learning-card :course="$course" />
                        @endforeach
                    </div>
                </section>
            @endif
        @endif
    </div>
</x-layouts.app>
