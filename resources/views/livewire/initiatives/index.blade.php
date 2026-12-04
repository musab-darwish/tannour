<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">دعم يصل للمخبز من جهة، فيُوزَّع خبزه مجاناً أو يُباع بسعر مدعوم.</p>

        <div class="flex gap-2 max-sm:w-full max-sm:*:flex-1">
            @if ($hasSponsors)
                <x-button-link :href="route('initiatives.create')">مبادرة جديدة</x-button-link>
            @endif
            <x-button-link :href="route('initiatives.sponsors')" variant="secondary">الجهات الداعمة</x-button-link>
        </div>
    </div>

    @if ($initiatives->isEmpty())
        <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-12 text-center">
            <p class="text-lg font-bold">لا توجد مبادرات بعد</p>
            <p class="mt-1 text-ink-muted">{{ $hasSponsors ? 'أضف أول مبادرة.' : 'ابدأ بإضافة الجهة الداعمة.' }}</p>
        </div>
    @else
        <x-table>
            <thead>
                <tr>
                    <th scope="col">المبادرة</th>
                    <th scope="col">الجهة الداعمة</th>
                    <th scope="col">الفترة</th>
                    <th scope="col">التوزيع</th>
                    <th scope="col">الحالة</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($initiatives as $initiative)
                    <tr wire:key="initiative-{{ $initiative->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => $initiative->hasEnded()])>
                        <td class="cell-title">{{ $initiative->name }}</td>
                        <td data-label="الجهة الداعمة">{{ $initiative->sponsor->name }}</td>
                        <td data-label="الفترة">
                            <div>
                                من {{ $initiative->starts_on->translatedFormat('j F Y') }}
                                <span class="block text-sm text-ink-muted">{{ $initiative->ends_on ? 'حتى '.$initiative->ends_on->translatedFormat('j F Y') : 'بلا تاريخ نهاية' }}</span>
                            </div>
                        </td>
                        <td data-label="التوزيع">
                            <div>
                                {{ $initiative->distribution->label() }}
                                @if ($initiative->subsidized_price !== null)
                                    <span class="block text-sm text-ink-muted"><x-money :amount="$initiative->subsidized_price" /> للكيلو</span>
                                @endif
                            </div>
                        </td>
                        <td data-label="الحالة">
                            @if ($initiative->hasEnded())
                                <x-badge>انتهت</x-badge>
                            @elseif ($initiative->hasStarted())
                                <x-badge tone="success">جارية</x-badge>
                            @else
                                <x-badge>لم تبدأ</x-badge>
                            @endif
                        </td>
                        <td class="cell-actions">
                            <x-button-link :href="route('initiatives.edit', $initiative)" variant="secondary" size="sm">تعديل</x-button-link>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
</div>
