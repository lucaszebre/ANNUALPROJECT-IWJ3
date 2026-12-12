{{--
    Drop-off curve of one video (#38): % of the viewers still watching at each 10 s bucket.

    One series, so no legend: the card title names it. The SVG draws only the marks (stretched
    with preserveAspectRatio="none", strokes kept at 2 px); the axis labels, end dot and tooltip
    are HTML placed in %, so the text stays readable at any width. Hover or focus + arrow keys
    show the value under a crosshair; the <details> table gives every value without hovering.

    $points: list of ['start' => seconds, 'viewers' => int], bucket 0 first.
    $duration: video length in seconds (the x-axis end), or null.
--}}
@props(['points', 'duration' => null, 'label'])

@php
    $total = max($points[0]['viewers'] ?? 0, 1);
    // The axis ends with the video; without a known length, after the last bucket.
    $lastStart = end($points)['start'] ?? 0;
    $end = $duration > $lastStart ? $duration : $lastStart + \App\Support\VideoRetention::BUCKET_SECONDS;
    $time = fn (int $s) => intdiv($s, 60).':'.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT);

    $series = array_map(fn (array $p) => [
        'x' => round($p['start'] / $end * 100, 3),
        'y' => round(100 - $p['viewers'] / $total * 100, 3),
        'pct' => (int) round($p['viewers'] / $total * 100),
        'viewers' => $p['viewers'],
        'time' => $time($p['start']),
    ], $points);

    // The last bucket holds until the end of the video.
    $last = end($series);
    $line = collect($series)->map(fn ($p) => ($p['x'] * 10).','.($p['y'] * 10))->push('1000,'.($last['y'] * 10))->implode(' L');
    $area = 'M'.$line.' L1000,1000 L0,1000 Z';

    // About five x ticks on round durations.
    $step = collect([10, 30, 60, 120, 300, 600, 900, 1800, 3600])->first(fn ($s) => $end / $s <= 5) ?? 3600;
    $ticks = range(0, (int) floor($end / $step) * $step, $step);
@endphp

<figure {{ $attributes->merge(['class' => 'flex flex-col gap-3']) }}
        x-data="{ points: @js($series), i: null,
                  pick(e) { const r = $refs.plot.getBoundingClientRect(); const x = (e.clientX - r.left) / r.width * 100;
                            this.i = this.points.reduce((best, p, k) => Math.abs(p.x - x) < Math.abs(this.points[best].x - x) ? k : best, 0); },
                  move(d) { this.i = Math.min(this.points.length - 1, Math.max(0, (this.i ?? this.points.length - 1) + d)); } }">
    <div class="pt-2 pr-10 pb-7 pl-11">
        <div x-ref="plot" class="relative h-48 rounded-tile outline-none focus-visible:ring-3 focus-visible:ring-primary/30 sm:h-56" tabindex="0" role="img"
             aria-label="{{ $label }} : {{ $last['pct'] }} % des spectateurs atteignent {{ $last['time'] }}, la dernière partie de la vidéo. Utilisez les flèches pour parcourir la courbe."
             x-on:pointermove="pick($event)" x-on:pointerleave="i = null" x-on:blur="i = null"
             x-on:focus="i = points.length - 1" x-on:keydown.arrow-left.prevent="move(-1)" x-on:keydown.arrow-right.prevent="move(1)">
            <svg class="absolute inset-0 size-full overflow-visible" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true">
                @foreach ([0, 25, 50, 75, 100] as $g)
                    <line x1="0" x2="1000" y1="{{ $g * 10 }}" y2="{{ $g * 10 }}" class="stroke-line" stroke-width="1" vector-effect="non-scaling-stroke" />
                @endforeach
                <path d="{{ $area }}" class="fill-chart" fill-opacity="0.1" />
                <path d="M{{ $line }}" fill="none" class="stroke-chart" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
            </svg>

            {{-- Axes --}}
            @foreach ([100, 75, 50, 25, 0] as $g)
                <span class="absolute -left-11 w-9 -translate-y-1/2 whitespace-nowrap text-right text-2xs text-muted tabular-nums" style="top: {{ 100 - $g }}%" aria-hidden="true">{{ $g }} %</span>
            @endforeach
            @foreach ($ticks as $t)
                <span class="absolute top-full mt-1.5 -translate-x-1/2 whitespace-nowrap text-2xs text-muted tabular-nums" style="left: {{ $t / $end * 100 }}%" aria-hidden="true">{{ $time($t) }}</span>
            @endforeach

            {{-- End of the curve, labelled (the only direct label) --}}
            <span class="absolute size-2.5 -translate-1/2 rounded-full bg-chart ring-2 ring-white" style="left: 100%; top: {{ $last['y'] }}%" aria-hidden="true"></span>
            <span class="absolute left-full ml-2 -translate-y-1/2 whitespace-nowrap text-label font-semibold text-ink" style="top: {{ $last['y'] }}%" aria-hidden="true">{{ $last['pct'] }} %</span>

            {{-- Hover / focus layer --}}
            <template x-if="i !== null">
                <div aria-hidden="true">
                    <span class="pointer-events-none absolute inset-y-0 w-px bg-ink/30" x-bind:style="`left: ${points[i].x}%`"></span>
                    <span class="pointer-events-none absolute size-2.5 -translate-1/2 rounded-full bg-chart ring-2 ring-white" x-bind:style="`left: ${points[i].x}%; top: ${points[i].y}%`"></span>
                    <div class="pointer-events-none absolute top-0 z-10 w-max -translate-x-1/2 rounded-field border border-line bg-white px-3 py-2 shadow-sm"
                         x-bind:style="`left: min(max(${points[i].x}%, 4.5rem), calc(100% - 4.5rem))`">
                        <p class="text-body-lg font-semibold text-ink tabular-nums" x-text="`${points[i].pct} %`"></p>
                        <p class="text-2xs text-muted" x-text="`${points[i].viewers} spectateur${points[i].viewers > 1 ? 's' : ''} à ${points[i].time}`"></p>
                    </div>
                </div>
            </template>
        </div>
    </div>

    <details class="text-sm">
        <summary class="cursor-pointer text-label font-semibold text-primary">Voir les données</summary>
        <div class="mt-3 max-h-64 overflow-y-auto rounded-tile border border-line">
            <table class="w-full text-left text-label">
                <caption class="sr-only">{{ $label }}</caption>
                <thead class="sticky top-0 bg-canvas text-muted">
                    <tr><th scope="col" class="px-3 py-2 font-semibold">Moment</th><th scope="col" class="px-3 py-2 text-right font-semibold">Spectateurs</th><th scope="col" class="px-3 py-2 text-right font-semibold">Part</th></tr>
                </thead>
                <tbody class="tabular-nums">
                    @foreach ($series as $p)
                        <tr class="border-t border-line"><td class="px-3 py-1.5">{{ $p['time'] }}</td><td class="px-3 py-1.5 text-right">{{ $p['viewers'] }}</td><td class="px-3 py-1.5 text-right">{{ $p['pct'] }} %</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
</figure>
