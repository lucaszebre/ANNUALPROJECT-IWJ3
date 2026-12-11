{{-- Course the student follows (Figma "Cartes / Apprentissage"): En cours, Non commencé or Terminé. --}}
@props(['course'])

@php
    $completed = (int) $course->completed_lessons_count;
    $total = $course->lessons_count;
    $status = match (true) {
        $total > 0 && $completed === $total => 'Terminé',
        $completed === 0 => 'Non commencé',
        default => $course->progress_percent.' %',
    };
@endphp

<article {{ $attributes->merge(['class' => 'relative rounded-[14px] border border-line bg-white px-[19px] pt-[19px] pb-8 focus-within:outline-2 focus-within:outline-primary hover:border-primary']) }}>
    <x-course-cover :course="$course" size="compact" />

    <h3 class="mt-[26px] text-[23px] leading-[1.55]">
        {{-- The link covers the whole card. --}}
        <a href="{{ route('courses.show', $course) }}" class="after:absolute after:inset-0 focus-visible:outline-none">{{ $course->title }}</a>
    </h3>
    <p class="mt-3 text-sm leading-[1.55] text-muted">{{ $completed }} / {{ trans_choice(':count leçon|:count leçons', $total) }} · {{ $status }}</p>

    <x-progress-bar :percent="$course->progress_percent" :label="'Progression dans '.$course->title" class="mt-6" />
</article>
