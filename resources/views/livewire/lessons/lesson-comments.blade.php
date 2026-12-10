<section class="rounded-panel border border-line bg-white p-5 sm:p-8" aria-labelledby="lesson-comments-heading">
    <h2 id="lesson-comments-heading" class="text-title-sm">Commentaires</h2>

    @can('create', [\App\Models\Comment::class, $lesson])
        <form wire:submit="postComment" class="mt-5 space-y-3" data-lesson-comment-form
            x-on:lesson-player-current-time.window="$wire.set('timecodeSeconds', $event.detail.seconds)">
            <label for="comment-body" class="block text-sm font-medium">Votre commentaire</label>
            <textarea id="comment-body" wire:model="body" rows="3" maxlength="5000"
                class="w-full rounded-field border border-line px-3 py-2 text-sm" required></textarea>
            @error('body') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
            @error('timecodeSeconds') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
            @if ($lesson->video?->status === \App\Enums\VideoStatus::Ready)
                <div class="flex flex-wrap items-center gap-3">
                    @if ($timecodeSeconds !== null)
                        <span class="text-sm text-muted">
                            Timecode sélectionné :
                            {{ gmdate($timecodeSeconds >= 3600 ? 'H:i:s' : 'i:s', $timecodeSeconds) }}
                        </span>
                        <button type="button" wire:click="$set('timecodeSeconds', null)"
                            class="text-sm text-muted underline">
                            Retirer
                        </button>
                    @endif
                </div>
            @endif
            <x-button type="submit">Publier</x-button>
        </form>
    @endcan

    <ol class="mt-6 space-y-5">
        @forelse ($comments as $comment)
            <li id="comment-{{ $comment->id }}" wire:key="comment-{{ $comment->id }}" class="border-t border-line pt-5">
                <article>
                    <p class="text-sm font-semibold">{{ $comment->user->name }}</p>
                    @if ($comment->trashed())
                        <p class="mt-2 text-sm italic text-muted">Ce commentaire a été supprimé.</p>
                    @else
                        <p class="mt-2 whitespace-pre-wrap text-sm">{{ $comment->body }}</p>
                    @endif
                    <p class="mt-2 text-xs text-muted">{{ $comment->created_at->diffForHumans() }}</p>
                    @if ($comment->timecode_seconds !== null)
                        <button type="button"
                            x-on:click="$dispatch('lesson-player-seek', { seconds: {{ $comment->timecode_seconds }} })"
                            class="mt-2 text-xs font-semibold text-primary hover:underline">
                            Aller à {{ gmdate($comment->timecode_seconds >= 3600 ? 'H:i:s' : 'i:s', $comment->timecode_seconds) }}
                        </button>
                    @endif

                    @can('delete', $comment)
                        <button type="button" wire:click="deleteComment('{{ $comment->id }}')"
                            class="mt-2 text-xs font-semibold text-red-700 hover:underline">Supprimer</button>
                    @endcan
                    @can('report', $comment)
                        @if ($reportingCommentId === $comment->id)
                            <form wire:submit="report" class="mt-4 space-y-3">
                                <label for="report-reason-{{ $comment->id }}" class="block text-sm font-medium">Motif du signalement</label>
                                <select id="report-reason-{{ $comment->id }}" wire:model="reportReason" required
                                    class="w-full rounded-field border border-line px-3 py-2 text-sm">
                                    <option value="">Choisir un motif</option>
                                    @foreach (config('comments.report_reasons') as $reason => $label)
                                        <option value="{{ $reason }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                                @error('reportReason') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                @if ($reportReason === 'other')
                                    <label for="report-details-{{ $comment->id }}" class="block text-sm font-medium">Précision (facultative)</label>
                                    <textarea id="report-details-{{ $comment->id }}" wire:model="reportDetails" rows="2" maxlength="500"
                                        class="w-full rounded-field border border-line px-3 py-2 text-sm"></textarea>
                                    @error('reportDetails') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                @endif
                                <div class="flex gap-3">
                                    <x-button type="submit">Envoyer</x-button>
                                    <button type="button" wire:click="cancelReport" class="text-sm text-muted hover:underline">Annuler</button>
                                </div>
                            </form>
                        @else
                            <button type="button" wire:click="startReport('{{ $comment->id }}')"
                                class="mt-2 ml-3 text-xs font-semibold text-muted hover:underline">Signaler</button>
                        @endif
                    @endcan
                    @error('report') <p class="text-sm text-red-700">{{ $message }}</p> @enderror

                    @if ($comment->replies->isNotEmpty())
                        <ol class="mt-4 ml-4 space-y-4 border-l-2 border-line pl-4">
                            @foreach ($comment->replies as $reply)
                                <li wire:key="comment-{{ $reply->id }}">
                                    <p class="text-sm font-semibold">{{ $reply->user->name }}</p>
                                    <p class="mt-1 whitespace-pre-wrap text-sm">{{ $reply->body }}</p>
                                    @can('delete', $reply)
                                        <button type="button" wire:click="deleteComment('{{ $reply->id }}')"
                                            class="mt-2 text-xs font-semibold text-red-700 hover:underline">Supprimer</button>
                                    @endcan
                                    @can('report', $reply)
                                        @if ($reportingCommentId === $reply->id)
                                            <form wire:submit="report" class="mt-4 space-y-3">
                                                <label for="report-reason-{{ $reply->id }}" class="block text-sm font-medium">Motif du signalement</label>
                                                <select id="report-reason-{{ $reply->id }}" wire:model="reportReason" required
                                                    class="w-full rounded-field border border-line px-3 py-2 text-sm">
                                                    <option value="">Choisir un motif</option>
                                                    @foreach (config('comments.report_reasons') as $reason => $label)
                                                        <option value="{{ $reason }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                                @error('reportReason') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                                @if ($reportReason === 'other')
                                                    <label for="report-details-{{ $reply->id }}" class="block text-sm font-medium">Précision (facultative)</label>
                                                    <textarea id="report-details-{{ $reply->id }}" wire:model="reportDetails" rows="2" maxlength="500"
                                                        class="w-full rounded-field border border-line px-3 py-2 text-sm"></textarea>
                                                    @error('reportDetails') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                                @endif
                                                <div class="flex gap-3">
                                                    <x-button type="submit">Envoyer</x-button>
                                                    <button type="button" wire:click="cancelReport" class="text-sm text-muted hover:underline">Annuler</button>
                                                </div>
                                            </form>
                                        @else
                                            <button type="button" wire:click="startReport('{{ $reply->id }}')"
                                                class="mt-2 ml-3 text-xs font-semibold text-muted hover:underline">Signaler</button>
                                        @endif
                                    @endcan
                                </li>
                            @endforeach
                        </ol>
                    @endif

                    @can('reply', $comment)
                        @if ($replyingTo === $comment->id)
                            <form wire:submit="reply('{{ $comment->id }}')" class="mt-4 space-y-3">
                                <label for="comment-reply" class="block text-sm font-medium">Votre réponse</label>
                                <textarea id="comment-reply" wire:model="replyBody" rows="2" maxlength="5000"
                                    class="w-full rounded-field border border-line px-3 py-2 text-sm" required></textarea>
                                @error('replyBody') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                                <x-button type="submit">Répondre</x-button>
                            </form>
                        @else
                            <button type="button" wire:click="startReply('{{ $comment->id }}')"
                                class="mt-2 text-xs font-semibold text-primary hover:underline">Répondre</button>
                        @endif
                    @endcan
                </article>
            </li>
        @empty
            <li class="border-t border-line pt-5 text-sm text-muted">Aucun commentaire pour le moment.</li>
        @endforelse
    </ol>

    <div class="mt-6">{{ $comments->links() }}</div>
</section>
