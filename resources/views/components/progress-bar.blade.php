{{-- Progress bar (Figma "Progression / Barre"), 7 px high. tone="dark" on a dark card (lime on the code colour). --}}
@props(['percent', 'label' => 'Progression', 'tone' => 'light'])

<div
    role="progressbar"
    aria-label="{{ $label }}"
    aria-valuenow="{{ $percent }}"
    aria-valuemin="0"
    aria-valuemax="100"
    {{ $attributes->merge(['class' => 'h-[7px] overflow-hidden rounded-[3px] '.($tone === 'dark' ? 'bg-code' : 'bg-line')]) }}
>
    <div class="h-full rounded-[3px] {{ $tone === 'dark' ? 'bg-lime' : 'bg-primary' }}" style="width: {{ $percent }}%"></div>
</div>
