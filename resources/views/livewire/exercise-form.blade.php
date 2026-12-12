{{--
    Exercise of a lesson, teacher side (app/Livewire/ExerciseForm.php). No mockup: styled like
    the student editor. Hidden tests are shown in full here: only the teacher sees this page.
--}}
@php
    $exercise = $this->exercise;
    $reference = $this->reference;
    $pending = $reference?->isPending() ?? false;
    $verified = $exercise?->isSolutionVerified() ?? false;
    $outdated = $reference !== null && ! $pending && ! $verified && $reference->status->value === 'passed';
@endphp

<div class="flex flex-col gap-8">
    @if ($pending)
        {{-- Inserted only while the run is pending: the poll starts and stops with it. --}}
        <div wire:poll.1s class="hidden"></div>
    @endif

    <form wire:submit="save" class="flex flex-col gap-8" novalidate>
        <x-card title="Énoncé">
            <x-textarea name="statement" label="Énoncé" wire:model="statement" rows="6" class="[&_label]:sr-only"
                        hint="Ce que le programme doit faire. Il lit l’entrée standard et écrit sur la sortie standard." />

            <div class="grid gap-5 sm:grid-cols-3">
                <x-select name="language" label="Langage" wire:model.live="language"
                          :options="$languages" />
                <x-input name="timeLimitMs" type="number" label="Temps max par test (ms)" wire:model.live.blur="timeLimitMs" min="500" max="10000" step="100" />
                <x-input name="memoryLimitMb" type="number" label="Mémoire max (Mo)" wire:model="memoryLimitMb" min="32" max="512" step="32" />
            </div>
        </x-card>

        @foreach ([
            ['model' => 'starterCode', 'title' => 'Code de départ', 'hint' => 'Ce que l’étudiant trouve dans l’éditeur. Facultatif.'],
            ['model' => 'solutionCode', 'title' => 'Solution de référence', 'hint' => 'Jamais montrée aux étudiants. Elle doit réussir tous les tests.'],
        ] as $field)
            <x-card :title="$field['title']">
                <p class="-mt-2 text-2xs text-muted">{{ $field['hint'] }}</p>

                <div
                    wire:ignore
                    wire:key="{{ $field['model'] }}-{{ $language }}"
                    x-data="codeEditor({ language: @js($language), model: @js($field['model']), label: @js($field['title']) })"
                    class="overflow-hidden rounded-tile border border-line bg-white focus-within:border-primary"
                >
                    <div x-ref="editor" class="text-sm"></div>
                    <label for="{{ $field['model'] }}" class="sr-only">{{ $field['title'] }}</label>
                    <textarea
                        id="{{ $field['model'] }}"
                        x-ref="fallback"
                        wire:model="{{ $field['model'] }}"
                        rows="10"
                        spellcheck="false"
                        class="block w-full resize-y bg-white p-4 font-mono text-sm text-ink outline-none"
                    ></textarea>
                </div>

                @error($field['model'])
                    <p class="text-2xs font-semibold text-error">{{ $message }}</p>
                @enderror
            </x-card>
        @endforeach

        <x-card title="Tests">
            <p class="-mt-2 text-2xs text-muted">
                Chaque test envoie l’entrée au programme et compare sa sortie à la sortie attendue
                (espaces et retours à la ligne en fin de ligne ignorés). Les tests cachés ne montrent
                que leur résultat aux étudiants. {{ $maxTests }} tests au plus avec cette limite de temps.
            </p>

            @error('tests')
                <x-alert type="error">{{ $message }}</x-alert>
            @enderror

            <ol class="flex flex-col gap-4">
                @foreach ($tests as $index => $test)
                    <li wire:key="test-{{ $test['id'] ?? 'new-'.$index }}" class="flex flex-col gap-4 rounded-tile border border-line p-4">
                        <div class="flex flex-wrap items-end gap-3">
                            <x-input name="tests.{{ $index }}.name" label="Nom du test" wire:model="tests.{{ $index }}.name" class="min-w-48 flex-1" />

                            <div class="flex gap-2">
                                <x-button type="button" variant="secondary" size="sm" wire:click="moveTest({{ $index }}, -1)" :disabled="$index === 0">
                                    <span aria-hidden="true">↑</span><span class="sr-only">Monter le test {{ $index + 1 }}</span>
                                </x-button>
                                <x-button type="button" variant="secondary" size="sm" wire:click="moveTest({{ $index }}, 1)" :disabled="$loop->last">
                                    <span aria-hidden="true">↓</span><span class="sr-only">Descendre le test {{ $index + 1 }}</span>
                                </x-button>
                                <x-button type="button" variant="ghost" size="sm" wire:click="removeTest({{ $index }})" :disabled="count($tests) === 1">
                                    Supprimer<span class="sr-only"> le test {{ $index + 1 }}</span>
                                </x-button>
                            </div>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-textarea name="tests.{{ $index }}.stdin" label="Entrée (stdin)" wire:model="tests.{{ $index }}.stdin" rows="3" class="[&_textarea]:font-mono" />
                            <x-textarea name="tests.{{ $index }}.expected_stdout" label="Sortie attendue" wire:model="tests.{{ $index }}.expected_stdout" rows="3" class="[&_textarea]:font-mono" />
                        </div>

                        <x-checkbox name="tests.{{ $index }}.is_hidden" label="Test caché" wire:model="tests.{{ $index }}.is_hidden" />
                    </li>
                @endforeach
            </ol>

            @if (count($tests) < $maxTests)
                <div>
                    <x-button type="button" variant="secondary" size="sm" wire:click="addTest">Ajouter un test</x-button>
                </div>
            @endif
        </x-card>

        @error('code')
            <x-alert type="error">{{ $message }}</x-alert>
        @enderror

        <div class="flex flex-wrap items-center gap-3">
            <x-button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="save,saveAndRun">Enregistrer</x-button>
            <x-button type="button" wire:click="saveAndRun" :disabled="$pending" wire:loading.attr="disabled" wire:target="save,saveAndRun">
                Enregistrer et tester la solution
            </x-button>
            @if ($verified)
                <span class="rounded-full bg-soft px-3 py-1 text-xs font-semibold text-success">La solution réussit tous les tests</span>
            @endif
        </div>
    </form>

    @if ($reference)
        <section aria-labelledby="reference-title" aria-live="polite" class="rounded-panel border border-line bg-white p-5 sm:p-8">
            <h2 id="reference-title" class="text-lg">Dernier test de la solution</h2>

            <div class="mt-4">
                @if ($pending)
                    <x-alert type="info">
                        {{ $reference->status->value === 'queued' ? 'En attente d’un exécuteur…' : 'Exécution des tests…' }}
                    </x-alert>
                @elseif ($reference->status->value === 'error')
                    <x-alert type="warning">Le bac à sable n’a pas pu exécuter la solution. Réessayez dans un instant.</x-alert>
                @elseif ($outdated)
                    <x-alert type="warning" title="{{ $reference->tests_passed }} / {{ $reference->tests_total }} tests réussis">
                        L’exercice a changé depuis : relancez le test de la solution.
                    </x-alert>
                @else
                    <x-alert :type="$reference->status->value === 'passed' ? 'success' : 'error'"
                             :title="$reference->tests_passed.' / '.$reference->tests_total.' tests réussis'">
                        {{ $reference->status->value === 'passed' ? 'Les étudiants peuvent résoudre cet exercice.' : 'Corrigez la solution ou les tests, puis relancez.' }}
                    </x-alert>
                @endif
            </div>

            @unless ($pending)
                <ol class="mt-4 flex flex-col gap-3">
                    @foreach ($reference->results->filter(fn ($result) => $result->exerciseTest !== null)->sortBy(fn ($result) => $result->exerciseTest->position) as $result)
                        @php $test = $result->exerciseTest; @endphp
                        <li class="rounded-tile border border-line p-3 text-sm">
                            <div class="flex items-center justify-between gap-3">
                                <p class="font-semibold text-ink">
                                    {{ $test->name }}
                                    @if ($test->is_hidden)
                                        <span class="ml-1 text-xs font-normal text-muted">(caché)</span>
                                    @endif
                                </p>
                                <span @class([
                                    'rounded-full px-2.5 py-0.5 text-xs font-semibold',
                                    'bg-soft text-success' => $result->passed,
                                    'bg-error-soft text-error' => ! $result->passed,
                                ])>
                                    {{ $result->passed ? 'Réussi' : ($result->timed_out ? 'Temps dépassé' : 'Échoué') }}
                                </span>
                            </div>

                            @unless ($result->passed)
                                <div class="mt-3 grid gap-3 text-xs sm:grid-cols-2">
                                    <div>
                                        <p class="text-muted">Sortie attendue</p>
                                        <pre class="mt-1 overflow-x-auto rounded-field bg-code p-2 font-mono text-white">{{ $test->expected_stdout }}</pre>
                                    </div>
                                    <div>
                                        <p class="text-muted">Sortie de la solution</p>
                                        <pre class="mt-1 overflow-x-auto rounded-field bg-code p-2 font-mono text-white">{{ $result->actual_stdout ?: '(vide)' }}</pre>
                                    </div>
                                </div>
                                @if ($result->stderr)
                                    <p class="mt-3 text-xs text-muted">Erreurs</p>
                                    <pre class="mt-1 max-h-48 overflow-auto rounded-field bg-code p-2 font-mono text-xs text-code-muted">{{ \Illuminate\Support\Str::limit($result->stderr, 4000) }}</pre>
                                @endif
                            @endunless
                        </li>
                    @endforeach
                </ol>
            @endunless
        </section>
    @endif
</div>
