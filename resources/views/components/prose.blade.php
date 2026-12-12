{{--
    Lesson Markdown, styled like the design system. The slot must already be safe HTML
    (Markdown::toSafeHtml). Used by the lesson page and the lesson editor preview, so the
    teacher previews exactly what the student sees.

    Inline code sits on a light chip; code blocks use the dark code panel. The chip targets
    only code outside <pre>: on a code block it would put the block's light text on a light
    background.
--}}
@props(['as' => 'div'])

<{{ $as }} {{ $attributes->class([
    'prose prose-slate max-w-none prose-headings:font-display prose-a:text-primary',
    'prose-pre:overflow-x-auto prose-pre:rounded-card prose-pre:bg-code',
    '[&_:not(pre)>code]:rounded [&_:not(pre)>code]:bg-canvas [&_:not(pre)>code]:px-1',
]) }}>{{ $slot }}</{{ $as }}>
