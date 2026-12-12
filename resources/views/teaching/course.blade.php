@php
    use App\Enums\{CourseLevel, CourseStatus, CoverTone};
    $editing = $course->exists;
@endphp

<x-layouts.app :title="$editing ? $course->title : 'Nouveau cours'" active="teaching">
    <div class="page-x pt-[30px] pb-16">
        <a href="{{ route('teaching') }}" class="text-label text-muted hover:text-ink">← Mes cours</a>
        <h1 class="mt-4 text-[clamp(2rem,5vw,3rem)] leading-[1.22]">{{ $editing ? $course->title : 'Nouveau cours' }}</h1>

        <div class="mt-9 grid gap-8 lg:grid-cols-[minmax(0,1fr)_408px]">
            {{-- Course details --}}
            <x-card title="Informations">
                <form method="POST" action="{{ $editing ? route('courses.update', $course) : route('courses.store') }}" class="flex flex-col gap-5">
                    @csrf
                    @if ($editing) @method('PUT') @endif

                    <x-input name="title" label="Titre" :value="$course->title" required maxlength="120" />
                    <x-textarea name="description" label="Description" :value="$course->description" rows="4" maxlength="5000" />
                    <x-select name="category_id" label="Catégorie" :options="$categories" :value="$course->category_id" />
                    <x-select name="level" label="Niveau" :value="$course->level?->value"
                              :options="collect(CourseLevel::cases())->mapWithKeys(fn ($l) => [$l->value => $l->label()])->all()" />
                    <div class="grid gap-5 sm:grid-cols-2">
                        <x-input name="cover_label" label="Libellé de couverture" :value="$course->cover_label" maxlength="40" hint="Par défaut : le titre." />
                        <x-select name="cover_tone" label="Couleur" :value="$course->cover_tone?->value"
                                  :options="collect(CoverTone::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" />
                    </div>
                    <x-input name="cover_code" label="Ligne de code de couverture" :value="$course->cover_code" maxlength="80" class="font-mono" />

                    <div><x-button>{{ $editing ? 'Enregistrer' : 'Créer le brouillon' }}</x-button></div>
                </form>
            </x-card>

            @if ($editing)
                <div class="flex flex-col gap-8">
                    {{-- Publication: shows the ≥1 lesson rule --}}
                    <x-card title="Publication">
                        @if ($course->status === CourseStatus::Published)
                            <p class="text-sm text-muted">Publié le {{ $course->published_at?->isoFormat('LL') }}. Visible dans le catalogue.</p>
                            <x-slot:actions>
                                <x-button variant="secondary" :href="route('courses.show', $course)">Voir la page</x-button>
                                <x-button variant="secondary" :href="route('teaching.analytics', ['course' => $course])">Statistiques</x-button>
                                <form method="POST" action="{{ route('courses.unpublish', $course) }}">
                                    @csrf @method('DELETE')
                                    <x-button variant="ghost">Repasser en brouillon</x-button>
                                </form>
                            </x-slot:actions>
                        @else
                            <p class="text-sm text-muted">Brouillon : seuls vous et les administrateurs le voyez.</p>
                            @if ($course->lessons->isEmpty())
                                <x-alert type="warning">Un cours doit contenir au moins une leçon pour être publié.</x-alert>
                            @endif
                            @error('course') <x-alert type="error">{{ $message }}</x-alert> @enderror
                            <x-slot:actions>
                                <form method="POST" action="{{ route('courses.publish', $course) }}">
                                    @csrf
                                    <x-button :disabled="$course->lessons->isEmpty()">Publier le cours</x-button>
                                </form>
                            </x-slot:actions>
                        @endif
                    </x-card>

                    <x-card title="Zone de danger">
                        <x-slot:actions>
                            <x-button type="button" variant="secondary" x-on:click="$dispatch('open-modal', 'delete-course')">Supprimer le cours</x-button>
                        </x-slot:actions>
                    </x-card>
                </div>
            @endif
        </div>

        @if ($editing)
            {{-- Lessons: list, reorder, add --}}
            <section class="mt-11" aria-labelledby="lessons-title">
                <h2 id="lessons-title" class="text-[29px] leading-[1.5]">Leçons</h2>

                @if ($course->lessons->isNotEmpty())
                    <form method="POST" action="{{ route('lessons.reorder', $course) }}" class="mt-6"
                          x-data="{
                            ids: @js($course->lessons->pluck('id')),
                            lessons: @js($course->lessons->mapWithKeys(fn ($l) => [$l->id => ['title' => $l->title, 'summary' => $l->contentSummary(), 'url' => route('teaching.lessons.edit', $l)]])),
                            dirty: false,
                            move(i, step) {
                                const j = i + step;
                                if (j < 0 || j >= this.ids.length) return;
                                this.ids.splice(j, 0, this.ids.splice(i, 1)[0]);
                                this.dirty = true;
                            },
                        }">
                        @csrf @method('PUT')
                        <ol class="flex flex-col gap-1.5">
                            <template x-for="(id, i) in ids" x-bind:key="id">
                                <li class="grid min-h-[50px] grid-cols-[44px_minmax(0,1fr)_auto] items-center gap-x-4 rounded-field border border-line bg-white px-[15px] py-2">
                                    <input type="hidden" name="lessons[]" x-bind:value="id">
                                    <span class="text-label font-semibold text-muted" x-text="String(i + 1).padStart(2, '0')"></span>
                                    <a x-bind:href="lessons[id].url" class="min-w-0">
                                        <span class="block truncate font-semibold text-ink hover:text-primary" x-text="lessons[id].title"></span>
                                        <span class="block text-2xs text-muted" x-text="lessons[id].summary || 'Vide'"></span>
                                    </a>
                                    <span class="flex gap-1">
                                        <button type="button" class="size-8 rounded-[7px] hover:bg-canvas disabled:opacity-30" x-on:click="move(i, -1)" x-bind:disabled="i === 0"
                                                x-bind:aria-label="'Monter « ' + lessons[id].title + ' »'">↑</button>
                                        <button type="button" class="size-8 rounded-[7px] hover:bg-canvas disabled:opacity-30" x-on:click="move(i, 1)" x-bind:disabled="i === ids.length - 1"
                                                x-bind:aria-label="'Descendre « ' + lessons[id].title + ' »'">↓</button>
                                    </span>
                                </li>
                            </template>
                        </ol>
                        @error('lessons') <x-alert type="error" class="mt-3">{{ $message }}</x-alert> @enderror
                        <x-button class="mt-4" x-show="dirty" x-cloak>Enregistrer l’ordre</x-button>
                    </form>
                @else
                    <x-empty-state title="Aucune leçon" class="mt-6">Ajoutez une première leçon pour pouvoir publier.</x-empty-state>
                @endif

                <form method="POST" action="{{ route('lessons.store', $course) }}" class="mt-6 flex flex-col gap-3 sm:flex-row sm:items-end">
                    @csrf
                    <x-input name="title" label="Nouvelle leçon" placeholder="Titre de la leçon" required maxlength="120" class="flex-1" id="new-lesson-title" />
                    <x-button>Ajouter</x-button>
                </form>
            </section>

            <x-modal name="delete-course" title="Supprimer ce cours ?">
                <p class="mt-4 text-sm text-muted">Le cours et ses leçons ne seront plus accessibles.</p>
                <form method="POST" action="{{ route('courses.destroy', $course) }}" class="mt-6 flex justify-end gap-3">
                    @csrf @method('DELETE')
                    <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'delete-course')">Annuler</x-button>
                    <x-button>Supprimer</x-button>
                </form>
            </x-modal>
        @endif
    </div>
</x-layouts.app>
