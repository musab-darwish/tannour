{{--
    Wrapper for a .data-table (see app.css): a table on wide screens, a
    list of cards on phones.

    `relative` matters: without a positioned ancestor, absolutely placed
    content inside the table (screen-reader-only text, button overlays)
    is laid out against the whole page and can widen it on small screens.
--}}
<div {{ $attributes->class('relative overflow-x-auto rounded-lg border border-line bg-surface') }}>
    <table class="data-table">
        {{ $slot }}
    </table>
</div>
