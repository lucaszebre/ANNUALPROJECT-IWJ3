<x-admin.layout title="Vue d’ensemble" section="overview" :description="$organization->name">
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-card title="Membres">
            <dl class="flex flex-col gap-1.5 text-sm">
                @foreach ($members as $label => $count)
                    <div class="flex justify-between gap-3"><dt class="text-muted">{{ $label }}s</dt><dd class="font-semibold">{{ $count }}</dd></div>
                @endforeach
                <div class="flex justify-between gap-3"><dt class="text-muted">Suspendus</dt><dd class="font-semibold">{{ $suspendedCount }}</dd></div>
            </dl>
            <x-slot:actions><x-button variant="secondary" size="sm" :href="route('admin.users')">Gérer les utilisateurs</x-button></x-slot:actions>
        </x-card>

        <x-card title="Cours">
            <dl class="flex flex-col gap-1.5 text-sm">
                <div class="flex justify-between gap-3"><dt class="text-muted">Publiés</dt><dd class="font-semibold">{{ $publishedCount }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-muted">Brouillons</dt><dd class="font-semibold">{{ $draftCount }}</dd></div>
            </dl>
            <x-slot:actions><x-button variant="secondary" size="sm" :href="route('admin.courses')">Gérer les cours</x-button></x-slot:actions>
        </x-card>

        <x-card title="Modération">
            <p class="text-sm text-muted">
                <span class="text-title-sm text-ink">{{ $moderationCount }}</span>
                {{ $moderationCount > 1 ? 'commentaires à examiner' : 'commentaire à examiner' }}
            </p>
            <x-slot:actions><x-button variant="secondary" size="sm" :href="route('admin.moderation')">Ouvrir la file</x-button></x-slot:actions>
        </x-card>

        <x-card title="Quotas">
            <dl class="flex flex-col gap-1.5 text-sm">
                <div class="flex justify-between gap-3"><dt class="text-muted">Stockage vidéo</dt><dd class="font-semibold">{{ \Illuminate\Support\Number::fileSize($videoStorageUsed, precision: 1) }} / {{ \Illuminate\Support\Number::fileSize($organization->video_storage_quota_bytes) }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-muted">Exécutions de code / mois</dt><dd class="font-semibold">{{ number_format($codeRunsUsed, 0, ',', ' ') }} / {{ number_format($organization->code_runs_quota_monthly, 0, ',', ' ') }}</dd></div>
            </dl>
            <p class="text-2xs text-muted">Utilisé / limite fixée par la plateforme. Au-delà, les nouveaux envois de vidéos ou de code sont refusés.</p>
        </x-card>
    </div>
</x-admin.layout>
