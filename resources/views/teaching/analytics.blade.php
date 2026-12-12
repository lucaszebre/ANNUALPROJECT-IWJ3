@php
    $percent = fn (?float $v) => $v === null ? '—' : (int) round($v * 100).' %';
@endphp

<x-layouts.app title="Statistiques" active="teaching">
    <div class="page-x pt-[30px] pb-16">
        <a href="{{ route('teaching') }}" class="text-sm text-muted hover:text-ink">← Mes cours</a>
        <h1 class="mt-3 text-[clamp(2rem,5vw,3rem)] leading-[1.22]">Statistiques</h1>
        <p class="mt-2 max-w-2xl text-muted">Où vos étudiants décrochent, échouent et s’arrêtent. Seuls les étudiants inscrits au cours sont comptés.</p>

        @if ($course === null)
            <x-empty-state title="Aucun cours pour l’instant" class="mt-9">
                Créez un cours : ses statistiques apparaîtront ici dès que des étudiants le suivront.
                <x-slot:action><x-button :href="route('teaching.courses.create')">Créer un cours</x-button></x-slot:action>
            </x-empty-state>
        @else
            {{-- One filter row, above everything it scopes --}}
            <form method="GET" action="{{ route('teaching.analytics') }}" class="mt-8 flex flex-wrap items-end gap-3" x-data>
                <x-select name="course" label="Cours" class="w-full sm:w-96" :value="$course->id"
                          :options="$courses->pluck('title', 'id')->all()" x-on:change="$el.form.submit()" />
                <noscript><x-button variant="secondary">Afficher</x-button></noscript>
            </form>

            {{-- KPI row --}}
            <dl class="mt-8 grid grid-cols-2 gap-4 lg:grid-cols-4">
                @foreach ([
                    ['Étudiants inscrits', $summary['students']],
                    ['Progression moyenne', $percent($summary['average_completion'])],
                    ['Spectateurs des vidéos', $summary['viewers']],
                    ['Soumissions corrigées', $summary['graded_submissions']],
                ] as [$label, $value])
                    <div class="flex flex-col-reverse gap-1 rounded-card border border-line bg-white p-5">
                        <dt class="text-label text-muted">{{ $label }}</dt>
                        <dd class="font-display text-title font-semibold text-ink">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>

            {{-- Drop-off per video --}}
            <section class="mt-12" aria-labelledby="retention-heading">
                <h2 id="retention-heading" class="text-title-sm">Décrochage par vidéo</h2>
                <p class="mt-1 text-sm text-muted">Part des étudiants inscrits qui regardent encore à chaque moment, sur les {{ config('videos.playback_events_retention_days') }} derniers jours. Recalculé toutes les 10 minutes.</p>

                @forelse ($retention as $video)
                    <x-card class="mt-5" :title="$video['lesson']->title">
                        @if ($video['points'] === [])
                            <p class="text-sm text-muted">Pas de données : aucun étudiant inscrit n’a regardé cette vidéo sur les {{ config('videos.playback_events_retention_days') }} derniers jours, ou elle vient d’être vue et la courbe sera calculée dans les 10 minutes.</p>
                        @else
                            <p class="-mt-2 text-label text-muted">{{ trans_choice(':count spectateur|:count spectateurs', $video['viewers']) }}</p>
                            <x-analytics.retention-chart :points="$video['points']" :duration="$video['duration']"
                                                         :label="'Décrochage de la vidéo « '.$video['lesson']->title.' »'" />
                        @endif
                    </x-card>
                @empty
                    <p class="mt-5 rounded-card border border-dashed border-line bg-white p-5 text-sm text-muted">Aucune vidéo prête dans ce cours.</p>
                @endforelse
            </section>

            {{-- Failure rate per exercise and per test --}}
            <section class="mt-12" aria-labelledby="exercises-heading">
                <h2 id="exercises-heading" class="text-title-sm">Exercices</h2>
                <p class="mt-1 text-sm text-muted">Taux d’échec des soumissions corrigées. Les erreurs du bac à sable ne sont pas comptées comme des échecs.</p>

                @forelse ($exercises as $row)
                    <x-card class="mt-5" :title="$row['lesson']->title">
                        @if ($row['graded'] === 0)
                            <p class="text-sm text-muted">Aucune soumission corrigée pour l’instant.</p>
                        @else
                            <dl class="-mt-2 flex flex-wrap gap-x-6 gap-y-1 text-label text-muted">
                                <div><dt class="inline">Taux d’échec :</dt> <dd class="inline font-semibold text-ink">{{ $percent($row['failure_rate']) }}</dd></div>
                                <div><dt class="inline">Réussi par :</dt> <dd class="inline font-semibold text-ink">{{ $row['students_passed'] }} / {{ $row['students'] }} étudiant(s)</dd></div>
                                <div><dt class="inline">Tentatives par étudiant :</dt> <dd class="inline font-semibold text-ink">{{ number_format($row['average_attempts'], 1, ',', ' ') }}</dd></div>
                                @if ($row['errors'] > 0)
                                    <div><dt class="inline">Erreurs du bac à sable :</dt> <dd class="inline font-semibold text-ink">{{ $row['errors'] }}</dd></div>
                                @endif
                            </dl>

                            <h4 class="text-label font-semibold text-ink">Taux d’échec par test</h4>
                            <ul class="flex flex-col gap-3">
                                @foreach ($row['tests'] as $test)
                                    <x-analytics.meter :label="$test['test']->name.($test['test']->is_hidden ? ' (caché)' : '')" :value="$test['failure_rate']"
                                                       :detail="$test['failed'].' échec(s) sur '.$test['runs'].' exécution(s)'" />
                                @endforeach
                            </ul>
                        @endif
                    </x-card>
                @empty
                    <p class="mt-5 rounded-card border border-dashed border-line bg-white p-5 text-sm text-muted">Ce cours n’a pas d’exercice.</p>
                @endforelse
            </section>

            {{-- Completion per lesson --}}
            <section class="mt-12" aria-labelledby="completion-heading">
                <h2 id="completion-heading" class="text-title-sm">Progression par leçon</h2>
                <p class="mt-1 text-sm text-muted">Part des étudiants inscrits qui ont terminé chaque leçon.</p>

                @if ($summary['students'] === 0)
                    <p class="mt-5 rounded-card border border-dashed border-line bg-white p-5 text-sm text-muted">Aucun étudiant inscrit pour l’instant.</p>
                @else
                    <x-card class="mt-5">
                        <ul class="flex flex-col gap-3">
                            @foreach ($completion as $row)
                                <x-analytics.meter :label="$loop->iteration.'. '.$row['lesson']->title" :value="$row['rate']"
                                                   :detail="$row['completed'].' étudiant(s) sur '.$summary['students']" />
                            @endforeach
                        </ul>
                    </x-card>
                @endif
            </section>
        @endif
    </div>
</x-layouts.app>
