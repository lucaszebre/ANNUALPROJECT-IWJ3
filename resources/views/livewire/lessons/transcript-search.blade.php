<section
    class="flex min-w-0 flex-col overflow-hidden rounded-panel border border-line bg-white"
    aria-labelledby="transcript-search-heading"
>
    <div class="border-b border-line p-4">
        <div class="flex items-center justify-between gap-3">
            <h2 id="transcript-search-heading" class="text-title-sm">Transcription</h2>
            @if ($lesson->video?->transcript_status === \App\Enums\TranscriptStatus::Ready)
                <span class="shrink-0 text-xs text-muted">
                    @if (filled(trim($search)))
                        {{ $segments->count() >= $searchLimit ? $searchLimit.'+ résultat(s)' : $segments->count().' résultat(s)' }}
                    @else
                        {{ $totalSegments }} segment(s)
                    @endif
                </span>
            @endif
        </div>

        @if ($lesson->video?->transcript_status === \App\Enums\TranscriptStatus::Ready)
            <label for="transcript-search" class="mt-3 block text-sm font-medium">
                Rechercher dans la transcription
            </label>
            <input
                id="transcript-search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Ex. : fonction récursive"
                class="mt-2 w-full rounded-field border border-line px-3 py-2 text-sm"
            >
            @if (filled(trim($search)))
                <button type="button" wire:click="$set('search', '')" class="mt-2 text-xs font-semibold text-primary hover:underline">
                    Effacer la recherche
                </button>
            @endif
        @endif
    </div>

    @if ($lesson->video?->transcript_status === \App\Enums\TranscriptStatus::Ready)
        <div class="min-h-48 max-h-[min(70vh,48rem)] flex-1 overflow-y-auto overscroll-contain" aria-label="Segments de la transcription">
            @if ($segments->isNotEmpty())
                <ol class="divide-y divide-line">
                    @foreach ($segments as $segment)
                        <li wire:key="transcript-segment-{{ $segment->id }}">
                            <button
                                type="button"
                                wire:click="$dispatch('seek-transcript', { startMs: {{ $segment->start_ms }} })"
                                class="flex w-full items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-canvas focus-visible:bg-soft focus-visible:outline-none"
                                aria-label="Lire à {{ gmdate('H:i:s', intdiv($segment->start_ms, 1000)) }}"
                            >
                                <span class="mt-0.5 shrink-0 rounded bg-canvas px-2 py-1 text-xs font-semibold tabular-nums text-primary">
                                    {{ gmdate('H:i:s', intdiv($segment->start_ms, 1000)) }}
                                </span>
                                <span class="text-sm leading-6 text-ink">{{ $segment->text }}</span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            @elseif (filled(trim($search)))
                <p class="p-4 text-sm text-muted">Aucun résultat pour cette recherche.</p>
            @else
                <p class="p-4 text-sm text-muted">La transcription ne contient pas encore de segment.</p>
            @endif

            @if ($hasMoreSegments)
                <div class="border-t border-line p-3 text-center">
                    <button
                        type="button"
                        wire:click="loadMore"
                        wire:loading.attr="disabled"
                        class="rounded-button px-4 py-2 text-sm font-semibold text-primary hover:bg-soft disabled:opacity-50"
                    >
                        Afficher les 100 segments suivants
                    </button>
                </div>
            @elseif ($segments->isNotEmpty() && ! filled(trim($search)))
                <p class="px-4 py-3 text-center text-xs text-muted">Fin de la transcription</p>
            @endif
        </div>
    @else
        <p class="p-4 text-sm text-muted">
            @if ($lesson->video)
                La transcription n'est pas encore disponible.
            @else
                Cette leçon ne possède pas de vidéo à transcrire.
            @endif
        </p>
    @endif
</section>
