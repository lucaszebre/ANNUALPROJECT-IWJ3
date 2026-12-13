<x-admin.layout title="Utilisateurs" section="users" description="Les membres de votre organisation : changez leur rôle ou suspendez leur accès. Un compte suspendu garde ses données mais ne peut plus ouvrir l’organisation.">
    <form method="GET" action="{{ route('admin.users') }}" class="grid gap-3 sm:grid-cols-[1fr_auto_auto_auto] sm:items-end">
        <x-input name="q" label="Rechercher" :value="$filters['q'] ?? ''" placeholder="Nom ou e-mail" />
        <x-select name="role" label="Rôle" :value="$filters['role'] ?? ''" :options="['' => 'Tous les rôles'] + $roles" />
        <x-select name="status" label="Statut" :value="$filters['status'] ?? ''" :options="['' => 'Tous', 'active' => 'Actifs', 'suspended' => 'Suspendus']" />
        <x-button variant="secondary">Filtrer</x-button>
    </form>

    @if ($memberships->isEmpty())
        <x-empty-state title="Aucun membre trouvé" class="mt-6">Modifiez la recherche ou les filtres.</x-empty-state>
    @else
        <ul class="mt-6 flex flex-col gap-3">
            @foreach ($memberships as $membership)
                <li>
                    <x-card padding="sm" class="sm:flex-row sm:items-center">
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 font-semibold text-ink">
                                {{ $membership->user->name }}
                                @if ($membership->user_id === auth()->id())
                                    <x-badge tone="canvas">Vous</x-badge>
                                @endif
                                @if ($membership->user->owned_courses_count > 0)
                                    <x-badge tone="canvas">{{ trans_choice(':count cours|:count cours', $membership->user->owned_courses_count) }}</x-badge>
                                @endif
                                @if ($membership->isSuspended())
                                    <x-badge tone="canvas">Suspendu depuis le {{ $membership->suspended_at->format('d/m/Y') }}</x-badge>
                                @endif
                            </p>
                            <p class="truncate text-2xs text-muted">{{ $membership->user->email }}</p>
                        </div>

                        @can('update', $membership)
                            {{-- A student cannot edit courses: warn before demoting the teacher of some (only admins could edit them). --}}
                            <form method="POST" action="{{ route('admin.users.role', $membership->id) }}" class="flex items-end gap-2"
                                @if ($membership->user->owned_courses_count > 0)
                                    x-data x-on:submit="if ($el.querySelector('select').value === 'student' && ! confirm(@js($membership->user->name.' ne pourra plus modifier '.trans_choice('son cours|ses :count cours', $membership->user->owned_courses_count).' : seuls les administrateurs le pourront. Continuer ?'))) $event.preventDefault()"
                                @endif
                            >
                                @csrf
                                @method('PUT')
                                <x-select :name="'role'" :id="'role-'.$membership->id" :value="$membership->role->value" :options="$roles" class="w-44">
                                </x-select>
                                <x-button variant="secondary" size="sm" class="h-field!">Changer<span class="sr-only"> le rôle de {{ $membership->user->name }}</span></x-button>
                            </form>

                            @if ($membership->isSuspended())
                                <form method="POST" action="{{ route('admin.users.reactivate', $membership->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <x-button variant="ghost" size="sm">Réactiver<span class="sr-only"> {{ $membership->user->name }}</span></x-button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('admin.users.suspend', $membership->id) }}"
                                    x-data x-on:submit="if (! confirm(@js('Suspendre l’accès de '.$membership->user->name.' à l’organisation ?'))) $event.preventDefault()">
                                    @csrf
                                    <x-button variant="ghost" size="sm" class="text-error!">Suspendre<span class="sr-only"> {{ $membership->user->name }}</span></x-button>
                                </form>
                            @endif
                        @else
                            <x-badge class="self-start sm:self-auto">{{ $membership->role->label() }}</x-badge>
                        @endcan
                    </x-card>
                </li>
            @endforeach
        </ul>

        <div class="mt-6">{{ $memberships->links() }}</div>
    @endif
</x-admin.layout>
