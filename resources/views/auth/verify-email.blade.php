<x-auth.page
    title="Vérification de votre adresse email"
    eyebrow="Dernière étape"
    heading="Vérifiez votre adresse email."
    intro="Pour sécuriser votre compte, nous devons confirmer que vous êtes bien propriétaire de cette adresse."
>
    <x-slot:panel-title>Votre compte est presque prêt.</x-slot:panel-title>
    <x-slot:panel-text>
        Une adresse vérifiée permet de sécuriser votre compte et de rejoindre les organisations auxquelles vous êtes invité.
    </x-slot:panel-text>

    @if (session('status') === 'verification-link-sent')
        <x-alert type="success" class="mb-6">
            Un nouveau lien de vérification vient de vous être envoyé.
        </x-alert>
    @endif

    <p class="text-body text-muted">
        Un email de vérification a été envoyé à
        <strong class="text-ink">{{ auth()->user()->email }}</strong>.
        Consultez votre boîte de réception et cliquez sur le lien pour confirmer votre adresse.
    </p>

    <form method="POST" action="{{ route('verification.send') }}" class="mt-8">
        @csrf
        <x-button class="w-full">
            Renvoyer l'email de vérification
        </x-button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-4">
        @csrf
        <x-button variant="secondary" class="w-full">
            Se déconnecter
        </x-button>
    </form>
</x-auth.page>
