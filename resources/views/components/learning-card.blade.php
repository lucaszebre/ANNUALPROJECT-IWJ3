{{-- Course the student follows, on "Mes apprentissages": cover, progress bar and the next step. --}}
@props(['course'])

@php
    $done = $course->lessons_count > 0 && $course->completed_lessons_count === $course->lessons_count;
@endphp

<article {{ $attributes->merge(['class' => 'flex flex-col rounded-[14px] border border-line bg-white p-[11px]']) }}>
    <x-course-cover :course="$course" />

    <div class="flex flex-1 flex-col px-2.5 pt-[18px] pb-1">
        <h2 class="text-2xl leading-[1.5]">
            <a href="{{ route('courses.show', $course) }}" class="rounded-field focus-visible:outline-2 focus-visible:outline-primary">{{ $course->title }}</a>
        </h2>
        <p class="mt-1 text-label text-muted">{{ $course->owner->name }}</p>

        <x-progress-bar :percent="$course->progress_percent" :label="'Progression dans '.$course->title" class="mt-5" />
        <p class="mt-3 text-label text-muted">
            {{ trans_choice('{0} Aucune leçon terminée|{1} 1 leçon terminée sur :total|[2,*] :count leçons terminées sur :total', $course->completed_lessons_count, ['total' => $course->lessons_count]) }}
            · <span class="font-semibold text-ink">{{ $course->progress_percent }} %</span>
        </p>

        <div class="mt-auto pt-6">
            @if ($done)
                <x-button variant="ghost" :href="route('courses.show', $course)" class="w-full">Revoir le cours</x-button>
            @else
                <x-button :href="route('courses.start', $course)" class="w-full">
                    {{ $course->completed_lessons_count ? 'Continuer' : 'Commencer' }} →
                </x-button>
            @endif
        </div>
    </div>
</article>
