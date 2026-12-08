{{-- Teacher page of a lesson's exercise (#29). The teacher dashboard (#19) links here. --}}
<x-layouts.app :title="'Exercice · '.$lesson->title" active="teaching">
    <div class="page-x py-10">
        <div class="mx-auto flex max-w-[960px] flex-col gap-8 pt-4 sm:pt-8">
            <div>
                <p class="text-2xs font-semibold text-primary uppercase">{{ $lesson->course->title }}</p>
                <h1 class="mt-5 text-title leading-[1.22] tracking-[-0.03em] sm:text-[40px]">Exercice de « {{ $lesson->title }} »</h1>
                <p class="mt-5 text-body-lg text-muted">Le code des étudiants s’exécute dans un conteneur isolé, sans réseau, et est corrigé par ces tests.</p>
            </div>

            <livewire:exercise-form :lesson="$lesson" />
        </div>
    </div>
</x-layouts.app>
