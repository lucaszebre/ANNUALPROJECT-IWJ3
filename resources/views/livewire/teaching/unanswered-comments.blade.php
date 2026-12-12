<section class="rounded-panel border border-line bg-white p-5 sm:p-8" aria-labelledby="unanswered-comments-heading">
    <h1 id="unanswered-comments-heading" class="text-title-sm">Commentaires sans réponse</h1>

    <ol class="mt-6 space-y-5">
        @forelse ($comments as $comment)
            <li wire:key="unanswered-comment-{{ $comment->id }}" class="border-t border-line pt-5">
                <p class="text-sm font-semibold">{{ $comment->user->name }}</p>
                <p class="mt-1 text-sm text-muted">
                    {{ $comment->lesson->course->title }} · {{ $comment->lesson->title }}
                </p>
                <p class="mt-2 whitespace-pre-wrap text-sm">{{ $comment->body }}</p>
                @if ($comment->timecode_seconds !== null)
                    <p class="mt-2 text-xs text-muted">
                        {{ gmdate($comment->timecode_seconds >= 3600 ? 'H:i:s' : 'i:s', $comment->timecode_seconds) }}
                    </p>
                @endif
                <a class="mt-3 inline-flex text-sm font-semibold text-primary hover:underline"
                    href="{{ route('lessons.show', array_filter([
                        'lesson' => $comment->lesson,
                        't' => $comment->timecode_seconds,
                        'comment' => $comment->id,
                    ], fn ($value) => $value !== null)) }}#comment-{{ $comment->id }}">
                    Ouvrir la leçon et répondre
                </a>
            </li>
        @empty
            <li class="border-t border-line pt-5 text-sm text-muted">Aucun commentaire en attente.</li>
        @endforelse
    </ol>

    <div class="mt-6">{{ $comments->links() }}</div>
</section>
