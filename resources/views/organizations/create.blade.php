{{-- Create an organisation (#79). No mockup: styled like the organisation picker. --}}
<x-layouts.app title="Créer une organisation">
    <div class="page-x py-10">
        <div class="mx-auto max-w-[568px] pt-4 sm:pt-8">
            <p class="text-2xs font-semibold text-primary uppercase">Mon compte</p>
            <h1 class="mt-5 text-title leading-[1.22] tracking-[-0.03em] sm:text-[40px]">Créer une organisation</h1>
            <p class="mt-5 text-body-lg text-muted">Votre école, votre entreprise ou votre équipe. Vous en serez l’administrateur et pourrez inviter des enseignants et des étudiants.</p>

            <form method="POST" action="{{ route('organizations.store') }}" class="mt-10 flex flex-col gap-[34px]" novalidate>
                @csrf

                <x-input name="name" label="Nom de l’organisation" required maxlength="100" autofocus autocomplete="organization" />

                <x-button class="w-full">Créer l’organisation <span aria-hidden="true">→</span></x-button>
            </form>
        </div>
    </div>
</x-layouts.app>
