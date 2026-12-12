{{--
    One row of a meter list (#38): a name, a bar and one figure, bars aligned across rows. Under
    640 px the bar drops under the name. The fill is the chart colour on a track of the same
    green; $detail (optional) is the secondary figure, shown on hover and focus and read by
    screen readers. A null $value draws an empty track with "—".
--}}
@props(['label', 'value' => null, 'detail' => null])

@php
    $percent = $value === null ? null : (int) round($value * 100);
@endphp

<li {{ $attributes->merge(['class' => 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1.5 sm:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_3.5rem]']) }}
    @if ($detail) title="{{ $detail }}" @endif>
    <span class="truncate text-sm text-ink">{{ $label }}</span>
    <span class="text-right text-sm font-semibold text-ink tabular-nums sm:order-last">
        {{ $percent === null ? '—' : $percent.' %' }}
        @if ($detail)<span class="sr-only">, {{ $detail }}</span>@endif
    </span>
    <span class="col-span-2 h-2 overflow-hidden rounded-full bg-soft sm:col-span-1" aria-hidden="true">
        @if ($percent)
            <span class="block h-full rounded-full bg-chart" style="width: {{ $percent }}%"></span>
        @endif
    </span>
</li>
