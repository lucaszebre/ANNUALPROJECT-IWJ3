{{--
    Exercise of a lesson, student side (app/Livewire/ExerciseEditor.php).
    Hidden tests: only "Test caché n" and pass/fail are rendered, never their input or outputs.
--}}
@php
    $current = $this->current;
    $pending = $current?->isPending() ?? false;
    $examples = $tests->where('is_hidden', false);
    $statusLabels = [
        'queued' => 'En attente',
        'running' => 'En cours',
        'passed' => 'Réussi',
        'failed' => 'Échoué',
        'error' => 'Erreur',
    ];
    $statusClasses = [
        'queued' => 'bg-canvas text-muted',
        'running' => 'bg-sky text-sky-ink',
        'passed' => 'bg-soft text-success',
        'failed' => 'bg-error-soft text-error',
        'error' => 'bg-warning-soft text-warning',
    ];
@endphp

<section
    class="rounded-panel border border-line bg-white p-5 sm:p-8"
    aria-labelledby="exercise-title"
>
    @if ($pending)
        {{-- Inserted only while the run is pending: the poll starts and stops with it. --}}
        <div wire:poll.1s class="hidden"></div>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="exercise-title" class="text-lg">Exercice</h2>
        <span class="rounded-full bg-canvas px-3 py-1 font-mono text-xs text-muted">{{ $exercise->language->value }}</span>
    </div>

    <p class="mt-3 whitespace-pre-line text-sm leading-relaxed text-ink">{{ $exercise->statement }}</p>

    @if ($examples->isNotEmpty())
        <div class="mt-5 grid gap-3 sm:grid-cols-2">
            @foreach ($examples as $example)
                <div class="rounded-tile bg-canvas p-3 text-xs">
                    <p class="font-semibold text-ink">{{ $example->name }}</p>
                    <p class="mt-2 text-muted">Entrée</p>
                    <pre class="mt-1 overflow-x-auto rounded-field bg-code p-2 font-mono text-white">{{ $example->stdin ?: '(vide)' }}</pre>
                    <p class="mt-2 text-muted">Sortie attendue</p>
                    <pre class="mt-1 overflow-x-auto rounded-field bg-code p-2 font-mono text-white">{{ $example->expected_stdout }}</pre>
                </div>
            @endforeach
        </div>
    @endif

    <form wire:submit="submit" class="mt-6 flex flex-col gap-3">
        <div
            wire:ignore
            x-data="codeEditor({ language: @js($exercise->language->value) })"
            x-on:exercise-code-restored.window="setCode($event.detail.code)"
            class="overflow-hidden rounded-tile border border-line bg-white focus-within:border-primary"
        >
            <div x-ref="editor" class="text-sm"></div>
            {{-- Without JavaScript (or before CodeMirror loads), a plain textarea. --}}
            <label for="exercise-code" class="sr-only">Votre code</label>
            <textarea
                id="exercise-code"
                x-ref="fallback"
                wire:model="code"
                rows="12"
                spellcheck="false"
                class="block w-full resize-y bg-white p-4 font-mono text-sm text-ink outline-none"
            ></textarea>
        </div>

        @error('code')
            <x-alert type="error">{{ $message }}</x-alert>
        @enderror

        <div class="flex flex-wrap items-center gap-3">
            <x-button type="submit" :disabled="$pending" wire:loading.attr="disabled" wire:target="submit">
                <span wire:loading.remove wire:target="submit">Exécuter les tests</span>
                <span wire:loading wire:target="submit">Envoi…</span>
            </x-button>
            <p class="text-xs text-muted">Votre code s’exécute dans un conteneur isolé, sans réseau.</p>
        </div>
    </form>

    @if ($current)
        <div class="mt-6 border-t border-line pt-6" aria-live="polite">
            @if ($pending)
                <x-alert type="info">
                    {{ $current->status->value === 'queued' ? 'En attente d’un exécuteur…' : 'Exécution des tests…' }}
                </x-alert>
            @elseif ($current->status->value === 'error')
                <x-alert type="warning">Le bac à sable n’a pas pu exécuter votre code. Réessayez dans un instant.</x-alert>
            @else
                <x-alert :type="$current->status->value === 'passed' ? 'success' : 'error'"
                         :title="$current->tests_passed.' / '.$current->tests_total.' tests réussis'">
                    {{ $current->status->value === 'passed' ? 'Bravo, la leçon est validée.' : 'Corrigez votre code puis relancez les tests.' }}
                </x-alert>

                <ol class="mt-4 flex flex-col gap-3">
                    @foreach ($current->results->sortBy(fn ($result) => $result->exerciseTest->position)->values() as $index => $result)
                        @php $test = $result->exerciseTest; @endphp
                        <li class="rounded-tile border border-line p-3 text-sm">
                            <div class="flex items-center justify-between gap-3">
                                <p class="font-semibold text-ink">
                                    {{ $test->is_hidden ? 'Test caché '.($index + 1) : $test->name }}
                                </p>
                                <span @class([
                                    'rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                    'bg-soft text-success' => $result->passed,
                                    'bg-error-soft text-error' => ! $result->passed,
                                ])>
                                    {{ $result->passed ? 'Réussi' : ($result->timed_out ? 'Temps dépassé' : 'Échoué') }}
                                </span>
                            </div>

                            @if (! $test->is_hidden && ! $result->passed)
                                <div class="mt-3 grid gap-3 text-xs sm:grid-cols-2">
                                    <div>
                                        <p class="text-muted">Sortie attendue</p>
                                        <pre class="mt-1 overflow-x-auto rounded-field bg-code p-2 font-mono text-white">{{ $test->expected_stdout }}</pre>
                                    </div>
                                    <div>
                                        <p class="text-muted">Votre sortie</p>
                                        <pre class="mt-1 overflow-x-auto rounded-field bg-code p-2 font-mono text-white">{{ $result->actual_stdout ?: '(vide)' }}</pre>
                                    </div>
                                </div>
                                @if ($result->stderr)
                                    <p class="mt-3 text-xs text-muted">Erreurs</p>
                                    <pre class="mt-1 max-h-48 overflow-auto rounded-field bg-code p-2 font-mono text-xs text-code-muted">{{ \Illuminate\Support\Str::limit($result->stderr, 4000) }}</pre>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    @endif

    @if ($this->history->count() > 1)
        <details class="mt-6 border-t border-line pt-4">
            <summary class="cursor-pointer text-sm font-semibold text-ink">Historique des soumissions</summary>
            <ul class="mt-3 flex flex-col gap-2">
                @foreach ($this->history as $submission)
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-tile bg-canvas px-3 py-2 text-sm">
                        <span class="flex items-center gap-2">
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusClasses[$submission->status->value] }}">
                                {{ $statusLabels[$submission->status->value] }}
                            </span>
                            @unless ($submission->isPending())
                                <span class="text-muted">{{ $submission->tests_passed }} / {{ $submission->tests_total }}</span>
                            @endunless
                            <time class="text-muted" datetime="{{ $submission->created_at->toIso8601String() }}">
                                {{ $submission->created_at->diffForHumans() }}
                            </time>
                        </span>
                        <button type="button" wire:click="restore('{{ $submission->id }}')"
                                class="text-xs font-semibold text-primary hover:underline focus-visible:outline-3 focus-visible:outline-primary">
                            Recharger ce code
                        </button>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
