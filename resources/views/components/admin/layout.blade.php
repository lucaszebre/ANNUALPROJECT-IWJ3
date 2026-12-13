{{--
    Admin panel page (#41): the page title, the panel's tabs, then the section.
    $section: overview, users, courses, moderation or categories.
--}}
@props(['title', 'section', 'description' => null])

@php
    $tabs = [
        'overview' => ['Vue d’ensemble', route('admin')],
        'users' => ['Utilisateurs', route('admin.users')],
        'courses' => ['Cours', route('admin.courses')],
        'moderation' => ['Modération', route('admin.moderation')],
        'categories' => ['Catégories', route('admin.categories')],
    ];
@endphp

<x-layouts.app :title="$title.' · Administration'" active="admin">
    <div class="page-x pt-[30px] pb-16">
        <p class="text-2xs font-semibold tracking-wide text-primary uppercase">Administration</p>
        <div class="mt-1 flex flex-wrap items-end justify-between gap-4">
            <h1 class="text-[clamp(2rem,5vw,3rem)] leading-[1.22]">{{ $title }}</h1>
            {{ $actions ?? '' }}
        </div>
        @if ($description)
            <p class="mt-2 max-w-2xl text-sm text-muted">{{ $description }}</p>
        @endif

        <nav aria-label="Sections de l’administration" class="mt-6 -mx-1 overflow-x-auto border-b border-line">
            <ul class="flex min-w-max gap-1">
                @foreach ($tabs as $key => [$label, $href])
                    <li>
                        <a href="{{ $href }}"
                            @if ($key === $section) aria-current="page" @endif
                            @class([
                                'inline-flex h-11 items-center border-b-2 px-3 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-primary',
                                'border-primary text-primary' => $key === $section,
                                'border-transparent text-muted hover:text-ink' => $key !== $section,
                            ])>{{ $label }}</a>
                    </li>
                @endforeach
            </ul>
        </nav>

        <div class="mt-8">
            {{ $slot }}
        </div>
    </div>
</x-layouts.app>
