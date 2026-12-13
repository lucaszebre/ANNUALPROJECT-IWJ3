<x-layouts.app title="Recherche" active="learning">
    <div class="page-x py-8 sm:py-10">
        <div class="mx-auto max-w-4xl">
            <p class="text-2xs font-semibold uppercase tracking-wide text-primary">Recherche</p>
            <h1 class="mt-2 text-title-lg">Trouver un cours ou une notion</h1>
            <p class="mt-2 text-sm text-muted">Les résultats sont limités aux cours auxquels vous avez accès dans votre organisation.</p>

            @livewire('search.global-search')
        </div>
    </div>
</x-layouts.app>
