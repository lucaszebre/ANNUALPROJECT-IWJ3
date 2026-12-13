{{--
    The page the invitation link opens (#79). $state: pending, used, expired or other-email.
    No mockup: styled like the organisation picker.
--}}
<x-layouts.app title="Invitation">
    <div class="page-x py-10">
        <div class="mx-auto max-w-[568px] pt-4 sm:pt-8">
            <p class="text-2xs font-semibold text-primary uppercase">Invitation</p>
            <h1 class="mt-5 text-title leading-[1.22] tracking-[-0.03em] sm:text-[40px]">Rejoindre {{ $invitation->organization->name }}</h1>

            @error('invitation')
                <x-alert type="error" class="mt-10">{{ $message }}</x-alert>
            @enderror

            @switch($state)
                @case('pending')
                    <p class="mt-5 text-body-lg text-muted">
                        Vous êtes invité à rejoindre {{ $invitation->organization->name }} en tant que
                        <strong class="font-semibold text-ink">{{ mb_strtolower($invitation->role->label()) }}</strong>.
                    </p>

                    @if (! auth()->user()->hasVerifiedEmail())
                        <x-alert type="warning" class="mt-8">
                            Vous devez vérifier votre adresse email avant de pouvoir accepter cette invitation, puis rouvrir le lien d’invitation.
                        </x-alert>

                        <a
                            href="{{ route('verification.notice') }}"
                            class="mt-6 inline-flex font-semibold text-primary hover:underline"
                        >
                            Vérifier mon adresse email
                        </a>
                    @else
                        <form method="POST" action="{{ URL::signedRoute('invitations.accept', ['invitation' => $invitation->getKey()]) }}" class="mt-10">
                            @csrf
                            <x-button class="w-full">
                                Accepter l’invitation <span aria-hidden="true">→</span>
                            </x-button>
                        </form>
                    @endif
                    @break

                @case('used')
                    <x-alert type="warning" class="mt-10">{{ __('organizations.invitation_used') }}</x-alert>
                    @break

                @case('expired')
                    <x-alert type="warning" class="mt-10">{{ __('organizations.invitation_expired') }}</x-alert>
                    @break

                @case('other-email')
                    <x-alert type="warning" class="mt-10">
                        {{ __('organizations.invitation_other_email', ['email' => $invitation->email]) }}
                        Vous êtes connecté avec {{ auth()->user()->email }}.
                    </x-alert>

                    <form method="POST" action="{{ route('logout') }}" class="mt-6">
                        @csrf
                        <x-button variant="secondary" class="w-full">Se déconnecter</x-button>
                    </form>
                    @break
            @endswitch
        </div>
    </div>
</x-layouts.app>
