<x-layouts.app title="Mes cours" active="teaching">
    <div class="page-x pt-[30px] pb-16">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-[clamp(2rem,5vw,3rem)] leading-[1.22]">Mes cours</h1>
            <div class="flex flex-wrap gap-3">
                <x-button variant="secondary" :href="route('teaching.analytics')">Statistiques</x-button>
                <x-button :href="route('teaching.courses.create')">Nouveau cours</x-button>
            </div>
        </div>

        @if ($courses->isEmpty())
            <x-empty-state title="Aucun cours pour l’instant" class="mt-9">
                Créez votre premier cours, ajoutez-y des leçons puis publiez-le.
                <x-slot:action><x-button :href="route('teaching.courses.create')">Créer un cours</x-button></x-slot:action>
            </x-empty-state>
        @else
            <ul class="mt-9 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($courses as $course)
                    <li>
                        <x-card>
                            <x-course-cover :course="$course" />
                            <div class="flex items-center gap-2">
                                <x-badge :tone="$course->status === \App\Enums\CourseStatus::Published ? 'soft' : 'canvas'">
                                    {{ $course->status === \App\Enums\CourseStatus::Published ? 'Publié' : 'Brouillon' }}
                                </x-badge>
                                <span class="text-2xs text-muted">
                                    {{ $course->category?->name ?? 'Sans catégorie' }}
                                    <span aria-hidden="true">·</span>
                                    {{ trans_choice(':count leçon|:count leçons', $course->lessons_count) }}
                                </span>
                            </div>
                            <h2 class="text-body-lg text-ink">{{ $course->title }}</h2>
                            <x-slot:actions>
                                <x-button variant="secondary" :href="route('teaching.courses.edit', $course)">Modifier</x-button>
                            </x-slot:actions>
                        </x-card>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-layouts.app>
