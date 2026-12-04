@props(['held', 'link' => null])

@php
    $trim = fn (string $kg): string => \App\Support\Numbers::trimDecimal($kg);
    $short = bccomp($held['bakery'], '0', 3) < 0;
    $hasInitiatives = bccomp($held['initiatives'], '0', 3) > 0;
@endphp

{{--
    The flour the store holds, and how much of it is really the bakery's:
    customers' flour is mixed in, and still owed back as bread, and so is
    flour a sponsor gave for an initiative.
--}}
<section {{ $attributes->class('rounded-lg border border-line bg-surface p-4 sm:p-5') }} aria-labelledby="held-title">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="held-title" class="text-lg font-bold">الطحين في المخزن</h2>
        @if ($link)
            <a href="{{ $link }}" wire:navigate class="text-sm text-crust underline-offset-4 hover:underline">إيداعات الزبائن</a>
        @endif
    </div>

    <dl @class(['mt-3 grid gap-3', 'sm:grid-cols-3' => ! $hasInitiatives, 'sm:grid-cols-2 lg:grid-cols-4' => $hasInitiatives])>
        <div class="flex items-baseline justify-between gap-3 sm:flex-col sm:items-start sm:justify-start sm:gap-1">
            <dt class="text-ink-muted">إجمالي المخزن</dt>
            <dd class="text-lg font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($held['in_store']) }}</span> كغ</dd>
        </div>
        <div class="flex items-baseline justify-between gap-3 sm:flex-col sm:items-start sm:justify-start sm:gap-1">
            <dt class="text-ink-muted">ناقص: أرصدة الزبائن</dt>
            <dd class="text-lg font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($held['owed']) }}</span> كغ</dd>
        </div>
        @if ($hasInitiatives)
            <div class="flex items-baseline justify-between gap-3 sm:flex-col sm:items-start sm:justify-start sm:gap-1">
                <dt class="text-ink-muted">ناقص: طحين المبادرات</dt>
                <dd class="text-lg font-medium"><span dir="ltr" class="tabular-nums">{{ $trim($held['initiatives']) }}</span> كغ</dd>
            </div>
        @endif
        <div @class([
            'flex items-baseline justify-between gap-3 rounded-md px-3 py-2 sm:flex-col sm:items-start sm:justify-start sm:gap-1',
            'bg-wheat-soft' => ! $short,
            'bg-danger-soft text-danger-ink' => $short,
        ])>
            <dt class="font-medium">طحين المخبز الفعلي</dt>
            <dd class="text-2xl font-bold"><span dir="ltr" class="tabular-nums">{{ $trim($held['bakery']) }}</span> كغ</dd>
        </div>
    </dl>

    @if ($short)
        <p class="mt-3 text-sm text-danger-ink">{{ $hasInitiatives ? 'في المخزن طحين أقل مما يُستحق للزبائن والمبادرات.' : 'في المخزن طحين أقل مما يُستحق للزبائن خبزاً.' }}</p>
    @else
        <p class="mt-3 text-sm text-ink-muted">{{ $hasInitiatives ? 'طحين الزبائن والمبادرات مخلوط بالمخزن، وليس للمخبز.' : 'طحين الزبائن مخلوط بالمخزن، وما يقابل أرصدتهم ليس للمخبز.' }}</p>
    @endif
</section>
