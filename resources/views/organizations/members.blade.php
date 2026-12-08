{{--
    Members and invitations of the current organisation, for its admins (#79).
    No mockup: styled like the account pages. Role changes come with the admin panel (#41).
--}}
<x-layouts.app title="Membres" active="admin">
    <div class="page-x py-10">
        <div class="mx-auto flex max-w-[800px] flex-col gap-10 pt-4 sm:pt-8">
            <div>
                <p class="text-2xs font-semibold text-primary uppercase">Administration</p>
                <h1 class="mt-5 text-title leading-[1.22] tracking-[-0.03em] sm:text-[40px]">Membres</h1>
                <p class="mt-5 text-body-lg text-muted">Invitez des personnes par email. Le lien est valable {{ \App\Models\Invitation::VALID_FOR_DAYS }} jours et ne sert qu’une fois.</p>
            </div>

            <x-card title="Inviter un membre">
                <form method="POST" action="{{ route('organization.invitations.store') }}" class="flex flex-col gap-5 sm:flex-row sm:items-start" novalidate>
                    @csrf

                    <x-input name="email" type="email" label="Adresse email" required autocomplete="off" class="sm:flex-1" />
                    <x-select name="role" label="Rôle" :options="$roles" value="student" required class="sm:w-48" />

                    <x-button class="sm:mt-[30px]">Inviter</x-button>
                </form>
            </x-card>

            <section aria-labelledby="invitations-title" class="flex flex-col gap-4">
                <h2 id="invitations-title" class="text-body-lg font-semibold text-ink">Invitations en attente</h2>

                @forelse ($invitations as $invitation)
                    <div
                        data-link="{{ $invitation->url() }}"
                        class="flex flex-col gap-3 rounded-card border border-line bg-white p-4 sm:flex-row sm:items-center"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-ink">{{ $invitation->email }}</p>
                            <p class="mt-1 text-2xs text-muted">
                                {{ $invitation->role->label() }} · expire le {{ $invitation->expires_at->translatedFormat('j F Y') }}
                            </p>
                        </div>

                        <div class="flex gap-3">
                            <x-button
                                type="button"
                                variant="secondary"
                                size="sm"
                                x-data
                                x-on:click="navigator.clipboard.writeText($el.closest('[data-link]').dataset.link).then(() => $dispatch('toast', { type: 'success', message: 'Lien copié.' }))"
                            >Copier le lien</x-button>

                            <form method="POST" action="{{ route('organization.invitations.destroy', $invitation) }}">
                                @csrf
                                @method('DELETE')
                                <x-button variant="ghost" size="sm">Annuler<span class="sr-only"> l’invitation de {{ $invitation->email }}</span></x-button>
                            </form>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-muted">Aucune invitation en attente.</p>
                @endforelse
            </section>

            <section aria-labelledby="members-title" class="flex flex-col gap-4">
                <h2 id="members-title" class="text-body-lg font-semibold text-ink">Membres ({{ $memberships->count() }})</h2>

                <ul class="divide-y divide-line rounded-card border border-line bg-white">
                    @foreach ($memberships as $membership)
                        <li class="flex items-center gap-3 p-4">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold text-ink">{{ $membership->user->name }}</p>
                                <p class="truncate text-2xs text-muted">{{ $membership->user->email }}</p>
                            </div>
                            <x-badge :tone="$membership->role === \App\Enums\MemberRole::Admin ? 'soft' : 'canvas'">{{ $membership->role->label() }}</x-badge>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>
    </div>
</x-layouts.app>
