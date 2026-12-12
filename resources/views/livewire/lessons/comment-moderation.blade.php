<section class="rounded-panel border border-line bg-white p-5 sm:p-8" aria-labelledby="comment-moderation-heading">
    <h2 id="comment-moderation-heading" class="text-title-sm">Modération des commentaires</h2>
    <p class="mt-1 text-sm text-muted">Commentaires masqués automatiquement et commentaires signalés.</p>

    <ol class="mt-5 space-y-5">
        @forelse ($comments as $comment)
            <li wire:key="moderation-{{ $comment->id }}" class="border-t border-line pt-5">
                <article>
                    @if ($organizationWide)
                        <p class="mb-1 text-2xs text-muted">
                            {{ $comment->lesson->course->title }} <span aria-hidden="true">›</span>
                            <a href="{{ route('lessons.show', $comment->lesson) }}" class="font-semibold text-primary hover:underline">{{ $comment->lesson->title }}</a>
                        </p>
                    @endif
                    <p class="text-sm font-semibold">{{ $comment->user->name }}</p>
                    <p class="mt-2 whitespace-pre-wrap text-sm">{{ $comment->body }}</p>
                    <p class="mt-2 text-xs text-muted">
                        Statut : {{ $comment->status === \App\Enums\CommentStatus::Hidden ? 'masqué' : 'visible' }}
                    </p>

                    @if ($comment->reports->isNotEmpty())
                        <ul class="mt-3 space-y-1 text-sm text-muted">
                            @foreach ($comment->reports as $report)
                                <li wire:key="report-{{ $report->id }}">
                                    Signalé par {{ $report->user->name }} : {{ config('comments.report_reasons.'.$report->reason, $report->reason) }}@if ($report->details) — {{ $report->details }}@endif
                                    @if ($report->resolved_at)
                                        <span>(traité)</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <div class="mt-4 flex flex-wrap gap-3">
                        @if ($comment->status === \App\Enums\CommentStatus::Hidden)
                            <button type="button" wire:click="approve('{{ $comment->id }}')"
                                class="text-xs font-semibold text-primary hover:underline">Rendre visible</button>
                        @endif
                        @if ($comment->status !== \App\Enums\CommentStatus::Hidden)
                            <button type="button" wire:click="keepHidden('{{ $comment->id }}')"
                                class="text-xs font-semibold text-muted hover:underline">Masquer</button>
                        @endif
                        <button type="button" wire:click="deleteComment('{{ $comment->id }}')"
                            wire:confirm="Supprimer ce commentaire ?"
                            class="text-xs font-semibold text-red-700 hover:underline">Supprimer</button>
                        @if ($comment->reports->contains(fn ($report) => $report->resolved_at === null))
                            <button type="button" wire:click="ignoreReports('{{ $comment->id }}')"
                                class="text-xs font-semibold text-muted hover:underline">Ignorer les signalements</button>
                        @endif
                    </div>
                </article>
            </li>
        @empty
            <li class="border-t border-line pt-5 text-sm text-muted">Aucun commentaire à examiner.</li>
        @endforelse
    </ol>

    <div class="mt-6">{{ $comments->links() }}</div>
</section>
