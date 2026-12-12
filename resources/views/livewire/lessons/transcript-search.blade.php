<section
    class="rounded-panel border border-line bg-white p-5 sm:p-8"
    aria-labelledby="transcript-search-heading"
>
    <h2 id="transcript-search-heading" class="text-title-sm">
        Rechercher dans la transcription
    </h2>

    @if ($lesson->video?->transcript_status === \App\Enums\TranscriptStatus::Ready)
        <label for="transcript-search" class="mt-4 block text-sm font-medium">
            Rechercher un mot ou une expression
        </label>

        <input
            id="transcript-search"
            type="search"
            wire:model.live.debounce.300ms="search"
            placeholder="Ex. : fonction récursive"
            class="mt-2 w-full rounded-field border border-line px-3 py-2 text-sm"
        >

        @if (filled(trim($search)))
            <ol class="mt-5 space-y-3">
                @forelse ($segments as $segment)
                    <li wire:key="transcript-segment-{{ $segment->id }}">
                        <button
                            type="button"
                            wire:click="$dispatch('seek-transcript', { startMs: {{ $segment->start_ms }} })"
                            class="w-full rounded-tile border border-line p-3 text-left transition-colors hover:bg-canvas"
                        >
                            <span class="text-xs font-semibold text-primary">
                                {{ gmdate('H:i:s', intdiv($segment->start_ms, 1000)) }}
                            </span>
                            <span class="mt-1 block text-sm">
                                {{ $segment->text }}
                            </span>
                        </button>
                    </li>
                @empty
                    <li class="text-sm text-muted">
                        Aucun résultat pour cette recherche.
                    </li>
                @endforelse
            </ol>
        @endif
    @else
        <p class="mt-3 text-sm text-muted">
            La transcription n'est pas encore disponible.
        </p>
    @endif
</section>
