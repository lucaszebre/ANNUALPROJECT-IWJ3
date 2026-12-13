@php $video = $lesson->video; @endphp

<x-layouts.app :title="$lesson->title" active="teaching">
    <div class="page-x pt-[30px] pb-16">
        <a href="{{ route('teaching.courses.edit', $lesson->course) }}" class="text-label text-muted hover:text-ink">← {{ $lesson->course->title }}</a>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-[clamp(2rem,5vw,3rem)] leading-[1.22]">{{ $lesson->title }}</h1>
            <x-button variant="secondary" :href="route('lessons.show', $lesson)">Voir comme un élève</x-button>
        </div>

        <div class="mt-9 grid gap-8 lg:grid-cols-[minmax(0,1fr)_408px]">
            {{-- Title + Markdown with preview --}}
            <x-card>
                <form method="POST" action="{{ route('lessons.update', $lesson) }}" class="flex flex-col gap-5"
                      x-data="markdownEditor(@js(route('teaching.markdown-preview')))">
                    @csrf @method('PUT')
                    <x-input name="title" label="Titre" :value="$lesson->title" required maxlength="120" />

                    <div class="flex gap-2">
                        <x-button type="button" size="sm" x-bind:class="tab === 'write' ? '' : 'opacity-60'" variant="ghost" x-on:click="tab = 'write'" x-bind:aria-pressed="tab === 'write'">Écrire</x-button>
                        <x-button type="button" size="sm" x-bind:class="tab === 'preview' ? '' : 'opacity-60'" variant="ghost" x-on:click="preview()" x-bind:aria-pressed="tab === 'preview'">Aperçu</x-button>
                    </div>

                    <div x-show="tab === 'write'">
                        <x-textarea name="content" label="Contenu (Markdown)" :value="$lesson->content" rows="18" maxlength="50000"
                                    class="font-mono" x-ref="source" hint="Titres #, listes -, code ```…```. Le HTML brut est retiré." />
                    </div>
                    {{-- Safe: the server sanitises it (Markdown::toSafeHtml). --}}
                    <x-prose x-show="tab === 'preview'" x-cloak class="min-h-40 rounded-field border border-line p-4">
                        <p x-show="loading" class="text-muted">Chargement…</p>
                        <div x-show="! loading" x-html="html || '<p class=&quot;text-muted&quot;>Rien à afficher.</p>'"></div>
                    </x-prose>

                    <div><x-button>Enregistrer</x-button></div>
                </form>
            </x-card>

            <div class="flex flex-col gap-8">
                {{-- Video: upload + transcoding status --}}
                <x-card title="Vidéo">
                    <div class="flex flex-col gap-4"
                         x-data="lessonVideoUpload({
                            status: @js($video?->status),
                            uploadUrl: @js(route('lessons.video.upload-url', $lesson)),
                            storeUrl: @js(route('lessons.video.store', $lesson)),
                            statusUrl: @js(route('lessons.video.show', $lesson)),
                         })">
                        <template x-if="status === null">
                            <div class="flex flex-col gap-4">
                                <x-select name="language" label="Langue de la vidéo" x-model="language" :options="['fr' => 'Français', 'en' => 'Anglais']" />
                                <div class="flex flex-col gap-2">
                                    <span class="text-sm font-semibold text-ink">
                                        Fichier (MP4, WebM, MOV, MKV — {{ (int) (config('videos.max_upload_bytes') / 1024 / 1024) }} Mo max)
                                    </span>
                                    <label
                                        class="inline-flex h-button w-fit cursor-pointer items-center justify-center gap-2.5 rounded-button border border-line bg-white px-[18px] text-sm font-semibold text-ink transition-colors hover:bg-canvas focus-within:outline-3 focus-within:outline-offset-2 focus-within:outline-primary"
                                        x-bind:class="uploading && 'pointer-events-none opacity-50'"
                                    >
                                        <input type="file" class="sr-only"
                                               accept="{{ implode(',', array_keys(config('videos.mime_types'))) }}"
                                               x-on:change="upload($event)" x-bind:disabled="uploading">
                                        Choisir une vidéo
                                    </label>
                                </div>
                                <div x-show="uploading" class="flex flex-col gap-1">
                                    <div class="h-2 overflow-hidden rounded bg-canvas"><div class="h-full bg-primary" x-bind:style="`width:${progress}%`"></div></div>
                                    <p class="text-2xs text-muted" x-text="`Envoi… ${progress} %`"></p>
                                </div>
                            </div>
                        </template>
                        <p x-show="status === 'uploaded' || status === 'processing'" x-cloak class="text-sm text-muted">⏳ Transcodage en cours… La page se met à jour toute seule.</p>
                        <p x-show="status === 'ready'" x-cloak class="text-sm text-success">✓ Vidéo prête.</p>
                        <x-alert type="error" x-show="status === 'failed'" x-cloak>Le transcodage a échoué.</x-alert>
                        <x-alert type="error" x-show="error" x-cloak><span x-text="error"></span></x-alert>
                    </div>
                </x-card>
                
                {{-- Quiz: create once, preserving attempt history --}}
                <x-card title="Quiz">
                    @if ($lesson->quiz)
                        <div class="flex flex-col gap-3">
                            <p class="text-sm text-success font-semibold">✓ Un quiz existe déjà pour cette leçon.</p>
                            <p class="text-sm text-muted">
                                Seuil de réussite : {{ $lesson->quiz->pass_threshold_percent }} %
                            </p>
                            <p class="text-sm text-muted">
                                {{ $lesson->quiz->questions->count() }} question(s)
                            </p>
                            <p class="text-xs text-muted">
                                La modification du quiz sera ajoutée dans une prochaine étape afin de préserver l'historique des tentatives.
                            </p>
                        </div>
                    @else
                        <form
                            method="POST"
                            action="{{ route('lessons.quiz.store', $lesson) }}"
                            class="flex flex-col gap-5"
                            x-data="{
                                questions: @js(old('questions', [])),
                                addQuestion() {
                                    this.questions.push({
                                        prompt: '',
                                        multiple: false,
                                        choices: [
                                            { label: '', is_correct: false },
                                            { label: '', is_correct: false }
                                        ]
                                    });
                                },
                                addChoice(questionIndex) {
                                    this.questions[questionIndex].choices.push({
                                        label: '',
                                        is_correct: false
                                    });
                                },
                                removeQuestion(questionIndex) {
                                    this.questions.splice(questionIndex, 1);
                                },
                                removeChoice(questionIndex, choiceIndex) {
                                    if (this.questions[questionIndex].choices.length > 2) {
                                        this.questions[questionIndex].choices.splice(choiceIndex, 1);
                                    }
                                }
                            }"
                            x-init="
                                if (questions.length === 0) addQuestion();
                                questions.forEach(question => {
                                    question.multiple = question.multiple == 1 || question.multiple === true;
                                    question.choices ??= [];
                                    question.choices.forEach(choice => {
                                        choice.is_correct = choice.is_correct == 1 || choice.is_correct === true;
                                    });
                                    while (question.choices.length < 2) {
                                        question.choices.push({ label: '', is_correct: false });
                                    }
                                });
                            "
                        >
                            @csrf

                            <div>
                                <label for="pass_threshold_percent" class="mb-1 block text-sm font-semibold text-ink">
                                    Seuil de réussite (%)
                                </label>
                                <input
                                    id="pass_threshold_percent"
                                    type="number"
                                    name="pass_threshold_percent"
                                    min="1"
                                    max="100"
                                    required
                                    value="{{ old('pass_threshold_percent', 70) }}"
                                    class="w-full rounded-field border border-line bg-white px-3 py-2 text-sm text-ink"
                                >
                                @error('pass_threshold_percent')
                                    <p class="mt-1 text-sm text-danger">{{ $message }}</p>
                                @enderror
                            </div>

                            <template x-for="(question, questionIndex) in questions" :key="questionIndex">
                                <div class="flex flex-col gap-4 rounded-card border border-line p-4">
                                    <div class="flex items-center justify-between gap-2">
                                        <h3 class="font-semibold text-ink">
                                            Question <span x-text="questionIndex + 1"></span>
                                        </h3>
                                        <button
                                            type="button"
                                            class="text-sm text-danger hover:underline"
                                            x-on:click="removeQuestion(questionIndex)"
                                            x-show="questions.length > 1"
                                        >
                                            Supprimer
                                        </button>
                                    </div>

                                    <div>
                                        <label class="mb-1 block text-sm font-semibold text-ink">
                                            Énoncé
                                        </label>
                                        <textarea
                                            required
                                            maxlength="2000"
                                            rows="3"
                                            x-bind:name="'questions[' + questionIndex + '][prompt]'"
                                            x-model="question.prompt"
                                            class="w-full rounded-field border border-line bg-white px-3 py-2 text-sm text-ink"
                                            placeholder="Saisissez votre question..."
                                        ></textarea>
                                    </div>

                                    <div class="flex items-center gap-2">
                                        <input
                                            type="hidden"
                                            x-bind:name="'questions[' + questionIndex + '][multiple]'"
                                            value="0"
                                        >
                                        <input
                                            type="checkbox"
                                            value="1"
                                            x-model="question.multiple"
                                            x-bind:name="'questions[' + questionIndex + '][multiple]'"
                                            class="rounded border-line"
                                        >
                                        <span class="text-sm text-ink">Plusieurs bonnes réponses possibles</span>
                                    </div>

                                    <div class="flex flex-col gap-3">
                                        <p class="text-sm font-semibold text-ink">
                                            Réponses — cochez les bonnes réponses
                                        </p>

                                        <template x-for="(choice, choiceIndex) in question.choices" :key="choiceIndex">
                                            <div class="flex items-center gap-2">
                                                <input
                                                    type="hidden"
                                                    x-bind:name="'questions[' + questionIndex + '][choices][' + choiceIndex + '][is_correct]'"
                                                    value="0"
                                                >
                                                <input
                                                    type="checkbox"
                                                    value="1"
                                                    x-model="choice.is_correct"
                                                    x-bind:name="'questions[' + questionIndex + '][choices][' + choiceIndex + '][is_correct]'"
                                                    class="rounded border-line"
                                                    x-bind:aria-label="'Bonne réponse ' + (choiceIndex + 1)"
                                                >
                                                <input
                                                    type="text"
                                                    required
                                                    maxlength="255"
                                                    x-model="choice.label"
                                                    x-bind:name="'questions[' + questionIndex + '][choices][' + choiceIndex + '][label]'"
                                                    class="min-w-0 flex-1 rounded-field border border-line bg-white px-3 py-2 text-sm text-ink"
                                                    x-bind:placeholder="'Réponse ' + (choiceIndex + 1)"
                                                >
                                                <button
                                                    type="button"
                                                    class="text-sm text-danger"
                                                    x-on:click="removeChoice(questionIndex, choiceIndex)"
                                                    x-show="question.choices.length > 2"
                                                    aria-label="Supprimer cette réponse"
                                                >
                                                    ✕
                                                </button>
                                            </div>
                                        </template>

                                        <button
                                            type="button"
                                            class="self-start text-sm font-semibold text-primary hover:underline"
                                            x-on:click="addChoice(questionIndex)"
                                        >
                                            + Ajouter une réponse
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <button
                                type="button"
                                class="rounded-button border border-line px-4 py-2 text-sm font-semibold text-ink hover:bg-canvas"
                                x-on:click="addQuestion()"
                            >
                                + Ajouter une question
                            </button>

                            @if ($errors->any())
                                <div class="rounded-field border border-danger/30 bg-canvas p-3">
                                    <p class="text-sm font-semibold text-danger">
                                        Vérifiez les informations du quiz :
                                    </p>
                                    <ul class="mt-2 list-disc pl-5 text-sm text-danger">
                                        @foreach ($errors->all() as $error)
                                            <li>{{ $error }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            <x-button type="submit">Créer le quiz</x-button>
                        </form>
                    @endif
                </x-card>

                <x-card title="Exercice">
                    @if ($lesson->exercise)
                        <p class="text-sm text-muted">{{ trans_choice(':count test|:count tests', $lesson->exercise->tests_count) }} · {{ $lesson->exercise->language->name }}. L’élève valide la leçon en réussissant tous les tests.</p>
                    @else
                        <p class="text-sm text-muted">Aucun exercice. Ajoutez-en un : l’élève validera la leçon en réussissant tous ses tests.</p>
                    @endif
                    <x-slot:actions>
                        <x-button variant="secondary" :href="route('lessons.exercise.edit', $lesson)">{{ $lesson->exercise ? 'Modifier l’exercice' : 'Ajouter un exercice' }}</x-button>
                    </x-slot:actions>
                </x-card>

                {{-- Prerequisites (#34): the lessons to complete before this one. --}}
                <x-card title="Prérequis">
                    @if ($otherLessons->isEmpty())
                        <p class="text-sm text-muted">Ajoutez d’autres leçons au cours pour choisir celles à terminer avant celle-ci.</p>
                    @else
                        @php($checkedIds = old('prerequisite_ids', $prerequisiteIds))
                        <form method="POST" action="{{ route('lessons.prerequisites.update', $lesson) }}" class="flex flex-col gap-4">
                            @csrf @method('PUT')
                            <fieldset class="flex flex-col gap-3">
                                <legend class="mb-3 text-sm text-muted">Un élève doit terminer les leçons cochées avant d’ouvrir celle-ci.</legend>
                                @foreach ($otherLessons as $other)
                                    @php($dependent = in_array($other->id, $dependentIds, true))
                                    <div>
                                        <x-checkbox name="prerequisite_ids[]" id="prerequisite-{{ $other->id }}" value="{{ $other->id }}"
                                                    :label="$other->position.'. '.$other->title"
                                                    :checked="in_array($other->id, $checkedIds, true)"
                                                    :disabled="$dependent"
                                                    :aria-describedby="$dependent ? 'prerequisite-'.$other->id.'-hint' : null"
                                                    @class(['opacity-60' => $dependent]) />
                                        @if ($dependent)
                                            <p id="prerequisite-{{ $other->id }}-hint" class="mt-1 ml-8 text-2xs text-muted">Elle dépend déjà de cette leçon.</p>
                                        @endif
                                    </div>
                                @endforeach
                            </fieldset>
                            @if ($errors->has('prerequisite_ids') || $errors->has('prerequisite_ids.*'))
                                <x-alert type="error">{{ $errors->first('prerequisite_ids') ?: $errors->first('prerequisite_ids.*') }}</x-alert>
                            @endif
                            <div><x-button>Enregistrer les prérequis</x-button></div>
                        </form>
                    @endif
                </x-card>

                <x-card title="Zone de danger">
                    @error('lesson') <x-alert type="error">{{ $message }}</x-alert> @enderror
                    <x-slot:actions>
                        <x-button type="button" variant="secondary" x-on:click="$dispatch('open-modal', 'delete-lesson')">Supprimer la leçon</x-button>
                    </x-slot:actions>
                </x-card>
            </div>
        </div>

        <x-modal name="delete-lesson" title="Supprimer cette leçon ?">
            <form method="POST" action="{{ route('lessons.destroy', $lesson) }}" class="mt-6 flex justify-end gap-3">
                @csrf @method('DELETE')
                <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'delete-lesson')">Annuler</x-button>
                <x-button>Supprimer</x-button>
            </form>
        </x-modal>
    </div>
</x-layouts.app>
