@if ($reportingCommentId === $reportTarget->id)
    <form wire:submit="report" class="mt-4 space-y-3">
        <label for="report-reason-{{ $reportTarget->id }}" class="block text-sm font-medium">Motif du signalement</label>
        <select id="report-reason-{{ $reportTarget->id }}" wire:model="reportReason" required
            class="w-full rounded-field border border-line px-3 py-2 text-sm">
            <option value="">Choisir un motif</option>
            @foreach (config('comments.report_reasons') as $reason => $label)
                <option value="{{ $reason }}">{{ $label }}</option>
            @endforeach
        </select>
        @error('reportReason') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
        @if ($reportReason === 'other')
            <label for="report-details-{{ $reportTarget->id }}" class="block text-sm font-medium">Précision (facultative)</label>
            <textarea id="report-details-{{ $reportTarget->id }}" wire:model="reportDetails" rows="2" maxlength="500"
                class="w-full rounded-field border border-line px-3 py-2 text-sm"></textarea>
            @error('reportDetails') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
        @endif
        <div class="flex gap-3">
            <x-button type="submit">Envoyer</x-button>
            <button type="button" wire:click="cancelReport" class="text-sm text-muted hover:underline">Annuler</button>
        </div>
    </form>
@else
    <button type="button" wire:click="startReport('{{ $reportTarget->id }}')"
        class="mt-2 ml-3 text-xs font-semibold text-muted hover:underline">Signaler</button>
@endif
