{{--
    The save / back buttons at the end of a form.

    On phones and tablets (below md) the bar sticks to the bottom of the
    screen, so "حفظ" is always one tap away on a long form, and its buttons
    share the width. From md up it is an ordinary row after the last section.
    `-mx-4` / `px-4` match the page padding of the layout on small screens.
--}}
<div
    {{ $attributes->class([
        'flex gap-3',
        'max-md:sticky max-md:bottom-0 max-md:z-10 max-md:-mx-4 max-md:border-t max-md:border-line max-md:bg-surface/95 max-md:px-4 max-md:py-3 max-md:backdrop-blur-sm',
        'max-md:pb-[max(0.75rem,env(safe-area-inset-bottom))] max-md:*:flex-1',
    ]) }}
>
    {{ $slot }}
</div>
