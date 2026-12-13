@php
    $statusLabels = [
        \App\Enums\CourseStatus::Draft->value => 'Brouillon',
        \App\Enums\CourseStatus::Published->value => 'Publié',
        \App\Enums\CourseStatus::Archived->value => 'Archivé',
    ];
@endphp

<x-admin.layout title="Cours" section="courses" description="Tous les cours de l’organisation, quel que soit leur enseignant.">
    <form method="GET" action="{{ route('admin.courses') }}" class="grid gap-3 sm:grid-cols-[1fr_auto_auto] sm:items-end">
        <x-input name="q" label="Rechercher" :value="$filters['q'] ?? ''" placeholder="Titre du cours" />
        <x-select name="status" label="Statut" :value="$filters['status'] ?? ''" :options="['' => 'Tous les statuts'] + $statusLabels" />
        <x-button variant="secondary">Filtrer</x-button>
    </form>

    @if ($courses->isEmpty())
        <x-empty-state title="Aucun cours trouvé" class="mt-6">Modifiez la recherche ou le filtre.</x-empty-state>
    @else
        <ul class="mt-6 flex flex-col gap-3">
            @foreach ($courses as $course)
                @php $bag = 'delete-'.$course->id; @endphp
                <li>
                    <x-card padding="sm" class="sm:flex-row sm:items-center">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-badge :tone="$course->status === \App\Enums\CourseStatus::Published ? 'soft' : 'canvas'">{{ $statusLabels[$course->status->value] }}</x-badge>
                                <h2 class="text-body-lg text-ink">{{ $course->title }}</h2>
                            </div>
                            <p class="mt-1 text-2xs text-muted">
                                {{ $course->owner?->name ?? 'Enseignant supprimé' }}
                                <span aria-hidden="true">·</span> {{ $course->category?->name ?? 'Sans catégorie' }}
                                <span aria-hidden="true">·</span> {{ trans_choice(':count leçon|:count leçons', $course->lessons_count) }}
                                <span aria-hidden="true">·</span> {{ trans_choice(':count inscrit|:count inscrits', $course->students_count) }}
                            </p>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            @if ($course->status === \App\Enums\CourseStatus::Published)
                                <x-button variant="secondary" size="sm" :href="route('courses.show', $course)">Voir<span class="sr-only"> {{ $course->title }}</span></x-button>
                                <form method="POST" action="{{ route('courses.unpublish', $course) }}">
                                    @csrf
                                    @method('DELETE')
                                    <x-button variant="ghost" size="sm">Dépublier<span class="sr-only"> {{ $course->title }}</span></x-button>
                                </form>
                            @endif
                            <x-button variant="secondary" size="sm" :href="route('teaching.courses.edit', $course)">Modifier<span class="sr-only"> {{ $course->title }}</span></x-button>
                            <x-button type="button" variant="ghost" size="sm" class="text-error!" x-data x-on:click="$dispatch('open-modal', '{{ $bag }}')">Supprimer…<span class="sr-only"> {{ $course->title }}</span></x-button>
                        </div>
                    </x-card>

                    {{-- Frame 42b: what is lost, and the title to type. --}}
                    <x-modal :name="$bag" title="Supprimer ce cours ?" :show="$errors->getBag($bag)->isNotEmpty()">
                        <p>
                            « {{ $course->title }} » disparaîtra du catalogue et de l’espace de ses
                            {{ trans_choice(':count inscrit|:count inscrits', $course->students_count) }}, avec ses
                            {{ trans_choice(':count leçon|:count leçons', $course->lessons_count) }}.
                        </p>
                        <form id="{{ $bag }}-form" method="POST" action="{{ route('admin.courses.destroy', $course) }}" class="mt-4">
                            @csrf
                            @method('DELETE')
                            <label for="{{ $bag }}-confirmation" class="text-sm font-semibold text-ink">Saisissez le titre du cours pour confirmer</label>
                            <input id="{{ $bag }}-confirmation" name="confirmation" type="text" autocomplete="off" required
                                @if ($errors->getBag($bag)->has('confirmation')) aria-invalid="true" aria-describedby="{{ $bag }}-error" @endif
                                class="mt-2 h-field w-full rounded-field border border-line bg-white px-[13px] text-sm text-ink focus:border-primary focus:ring-3 focus:ring-primary/15 focus:outline-none">
                            @if ($errors->getBag($bag)->has('confirmation'))
                                <p id="{{ $bag }}-error" class="mt-2 text-2xs font-semibold text-error">{{ $errors->getBag($bag)->first('confirmation') }}</p>
                            @endif
                        </form>
                        <x-slot:footer>
                            <x-button type="button" variant="ghost" x-on:click="$dispatch('close-modal', '{{ $bag }}')">Annuler</x-button>
                            <x-button form="{{ $bag }}-form" class="bg-error! hover:opacity-90">Supprimer le cours</x-button>
                        </x-slot:footer>
                    </x-modal>
                </li>
            @endforeach
        </ul>

        <div class="mt-6">{{ $courses->links() }}</div>
    @endif
</x-admin.layout>
