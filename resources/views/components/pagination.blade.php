@props(['paginator'])

{{--
    Previous / next pages for a Livewire list, in the brand style
    (Livewire's own pagination view uses Tailwind's default palette,
    which this project removes). Hidden when everything fits on one page.
--}}
@if ($paginator->hasPages())
    <nav class="flex items-center justify-between gap-3" aria-label="التنقل بين الصفحات">
        <x-button
            variant="secondary"
            size="sm"
            wire:click="previousPage('{{ $paginator->getPageName() }}')"
            :disabled="$paginator->onFirstPage()"
        >
            الأحدث
        </x-button>

        <p class="text-sm text-ink-muted tabular-nums">
            صفحة {{ $paginator->currentPage() }} من {{ $paginator->lastPage() }}
        </p>

        <x-button
            variant="secondary"
            size="sm"
            wire:click="nextPage('{{ $paginator->getPageName() }}')"
            :disabled="! $paginator->hasMorePages()"
        >
            الأقدم
        </x-button>
    </nav>
@endif
