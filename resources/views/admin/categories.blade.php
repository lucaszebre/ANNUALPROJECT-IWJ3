<x-admin.layout title="Catégories" section="categories" description="Les catégories classent les cours du catalogue. Supprimer une catégorie garde ses cours, sans catégorie.">
    @if ($errors->any())
        <x-alert type="error" class="mb-6">{{ $errors->first('name') ?: $errors->first('slug') }}</x-alert>
    @endif

    <form method="POST" action="{{ route('admin.categories.store') }}" class="flex flex-wrap items-end gap-3">
        @csrf
        <div class="flex min-w-64 flex-1 flex-col gap-2">
            <label for="new-category" class="text-sm font-semibold text-ink">Nouvelle catégorie</label>
            <input id="new-category" name="name" type="text" maxlength="60" required
                class="h-field w-full rounded-field border border-line bg-white px-[13px] text-sm text-ink focus:border-primary focus:ring-3 focus:ring-primary/15 focus:outline-none">
        </div>
        <x-button>Ajouter</x-button>
    </form>

    @if ($categories->isEmpty())
        <x-empty-state title="Aucune catégorie" class="mt-6">Ajoutez une première catégorie pour classer les cours.</x-empty-state>
    @else
        <ul class="mt-6 flex flex-col gap-3">
            @foreach ($categories as $category)
                <li>
                    <x-card padding="sm" class="sm:flex-row sm:items-center">
                        <form method="POST" action="{{ route('admin.categories.update', $category) }}" class="flex flex-1 flex-wrap items-center gap-3">
                            @csrf
                            @method('PUT')
                            <label for="category-{{ $category->id }}" class="sr-only">Nom de la catégorie</label>
                            <input id="category-{{ $category->id }}" name="name" type="text" maxlength="60" required value="{{ $category->name }}"
                                class="h-field min-w-48 flex-1 rounded-field border border-line bg-white px-[13px] text-sm text-ink focus:border-primary focus:ring-3 focus:ring-primary/15 focus:outline-none">
                            <span class="text-2xs text-muted">{{ trans_choice(':count cours|:count cours', $category->courses_count) }}</span>
                            <x-button variant="secondary" size="sm">Renommer<span class="sr-only"> {{ $category->name }}</span></x-button>
                        </form>
                        <form method="POST" action="{{ route('admin.categories.destroy', $category) }}"
                            x-data x-on:submit="if (! confirm(@js('Supprimer la catégorie « '.$category->name.' » ?'))) $event.preventDefault()">
                            @csrf
                            @method('DELETE')
                            <x-button variant="ghost" size="sm" class="text-error!">Supprimer<span class="sr-only"> {{ $category->name }}</span></x-button>
                        </form>
                    </x-card>
                </li>
            @endforeach
        </ul>
    @endif
</x-admin.layout>
