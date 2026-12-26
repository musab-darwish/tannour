@php
    $trim = fn (?string $value): string => \App\Support\Numbers::trimDecimal((string) $value);
    $kg = fn (?string $value): string => '<span dir="ltr" class="tabular-nums">'.e($trim($value)).'</span> كغ';
@endphp

<div class="mx-auto flex max-w-4xl flex-col gap-6">
    <p class="text-ink-muted">عند الإغلاق: زن الخبز الباقي على الرف، واكتب ما رُمي (بائت أو محروق) وسببه. يحسب النظام ما كان يجب أن يبقى من السجلات، ويُظهر الفرق قبل الحفظ.</p>

    @if ($products->count() > 1)
        <div class="max-w-xs">
            <x-form.select name="productId" label="الخبز" wire:model.live="productId">
                @foreach ($products as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-form.select>
        </div>
    @endif

    @if ($product === null)
        <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-8 text-center text-ink-muted">لا خبز فعّال للعدّ.</p>
    @else
        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="count-title">
            <div>
                <h2 id="count-title" class="text-lg font-bold">عدّ {{ $product->name }}</h2>
                <p class="text-sm text-ink-muted">يوم العمل {{ $today->translatedFormat('l j F') }}</p>
            </div>

            @if ($preview['counted_today'])
                <p class="rounded-md bg-success-soft px-4 py-3 text-success-ink" role="status">عُدّ {{ $product->name }} في يوم العمل هذا. العدّ التالي في يوم العمل القادم، والنتيجة في السجل أدناه.</p>
            @else
                @if ($preview['is_opening'])
                    <p class="rounded-md bg-wheat-soft px-4 py-3">
                        <span class="font-bold">أول عدّ: الرصيد الافتتاحي.</span>
                        زن ما على الرف الآن. لا مقارنة هذه المرة؛ ما تزنه يصير نقطة البداية للعدّ التالي.
                    </p>
                @else
                    <dl class="flex flex-col divide-y divide-line rounded-md border border-line" aria-label="ما كان يجب أن يبقى">
                        <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                            <dt>
                                الافتتاحي
                                <span class="block text-sm text-ink-muted">ما وُجد في العدّ السابق، <span class="tabular-nums">{{ $preview['since']->translatedFormat('j F، H:i') }}</span></span>
                            </dt>
                            <dd class="font-medium">{!! $kg($preview['opening']) !!}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                            <dt><span class="text-success-ink" aria-hidden="true">+</span> المُنتَج منذ العدّ السابق</dt>
                            <dd class="font-medium">{!! $kg($preview['produced']) !!}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                            <dt><span class="text-danger-ink" aria-hidden="true">−</span> المُباع</dt>
                            <dd class="font-medium">{!! $kg($preview['sold']) !!}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                            <dt><span class="text-danger-ink" aria-hidden="true">−</span> المسحوب من أرصدة الطحين</dt>
                            <dd class="font-medium">{!! $kg($preview['withdrawn']) !!}</dd>
                        </div>
                        @if (bccomp($preview['delivered'], '0', 3) !== 0)
                            <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                                <dt><span class="text-danger-ink" aria-hidden="true">−</span> المُسلَّم للمؤسسات</dt>
                                <dd class="font-medium">{!! $kg($preview['delivered']) !!}</dd>
                            </div>
                        @endif
                        @if (bccomp($preview['distributed'], '0', 3) !== 0)
                            <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                                <dt><span class="text-danger-ink" aria-hidden="true">−</span> الموزَّع مجاناً</dt>
                                <dd class="font-medium">{!! $kg($preview['distributed']) !!}</dd>
                            </div>
                        @endif
                        <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                            <dt><span class="text-danger-ink" aria-hidden="true">−</span> التالف بعد الخَبز</dt>
                            <dd class="font-medium">{!! $waste !== null ? $kg($waste) : '—' !!}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-3 bg-dough/70 px-3 py-2.5">
                            <dt class="font-bold">= المتوقع على الرف</dt>
                            <dd class="font-bold">{!! $expected !== null ? $kg($expected) : '—' !!}</dd>
                        </div>
                    </dl>
                @endif

                {{-- Ready for an institution but not delivered: still in the bakery, so it must be on the scale. --}}
                @if ($readyOrders->isNotEmpty())
                    <div class="flex flex-col gap-2 rounded-md bg-warning-soft px-4 py-3 text-warning-ink" role="status">
                        <p class="font-bold">خبز جاهز لم يُسلَّم بعد: {!! $kg($readyKg) !!}</p>
                        <ul class="flex flex-col gap-0.5 text-sm">
                            @foreach ($readyOrders as $order)
                                <li wire:key="ready-{{ $order->id }}">{{ $order->customer->name }}: {!! $kg($order->weight_kg) !!}، للتسليم {{ $order->deliver_at->translatedFormat('l H:i') }}</li>
                            @endforeach
                        </ul>
                        <p class="text-sm">ما زال في المخبز، فزِنه مع الباقي. وإن كان قد خرج، فسجّل تسليمه قبل العدّ.</p>
                    </div>
                @endif

                <div class="grid gap-5 sm:grid-cols-2">
                    <x-form.input name="actualKg" :label="$preview['is_opening'] ? 'الخبز على الرف الآن (كغ)' : 'المتبقي الفعلي بالوزن (كغ)'" inputmode="decimal" autocomplete="off" blur ltr />

                    @unless ($preview['is_opening'])
                        <x-form.input name="wasteKg" label="التالف المرمي (كغ)" inputmode="decimal" autocomplete="off" placeholder="0" :hint="'بائت أو محروق أو تالف، رُمي عند العدّ.'.(bccomp($preview['initiative_waste'], '0', 3) > 0 ? ' سُجّل '.$trim($preview['initiative_waste']).' كغ تالفاً من خبز المبادرات، فاحسبها هنا.' : '')" blur ltr />
                    @endunless
                </div>

                @unless ($preview['is_opening'])
                    @if ($waste !== null && bccomp($waste, '0', 3) > 0)
                        <div class="animate-fade-in">
                            <x-form.input name="wasteReason" label="سبب التالف" autocomplete="off" placeholder="مثلاً: خبز بائت من الأمس" />
                        </div>
                    @endif

                    @if ($difference !== null)
                        <div @class([
                            'flex flex-col gap-1 rounded-md px-4 py-3 animate-fade-in',
                            'bg-danger-soft text-danger-ink' => $overLimit,
                            'bg-success-soft text-success-ink' => ! $overLimit,
                        ]) role="status">
                            <p class="text-lg font-bold">
                                الفرق: <span dir="ltr" class="tabular-nums">{{ $trim($difference) }}</span> كغ
                                <span class="text-base font-medium">
                                    @if (bccomp($difference, '0', 3) < 0)
                                        (خبز خرج دون تسجيل)
                                    @elseif (bccomp($difference, '0', 3) > 0)
                                        (على الرف أكثر مما تقول السجلات)
                                    @else
                                        (مطابق)
                                    @endif
                                </span>
                            </p>
                            @if ($overLimit)
                                <p>الفرق فوق الحد المسموح (<span dir="ltr" class="tabular-nums">{{ $trim($limit) }}</span> كغ). أعد الوزن قبل الحفظ: العدّ نهائي.</p>
                            @endif
                        </div>
                    @endif
                @endunless

                <x-form.actions>
                    <x-confirm
                        :title="$preview['is_opening'] ? 'حفظ الرصيد الافتتاحي؟' : 'حفظ العدّ؟'"
                        message="العدّ نهائي: لا يُعدَّل بعد حفظه، وما وزنته يصير رصيد أول العدّ التالي."
                        confirm-label="حفظ"
                        tone="primary"
                        wire:click="save"
                    >
                        <x-slot:trigger>
                            <x-button wire:loading.attr="disabled" wire:target="save">{{ $preview['is_opening'] ? 'حفظ الرصيد الافتتاحي' : 'حفظ العدّ' }}</x-button>
                        </x-slot:trigger>
                    </x-confirm>
                </x-form.actions>
            @endif
        </section>

        <section class="flex flex-col gap-3" aria-labelledby="history-title">
            <div>
                <h2 id="history-title" class="text-lg font-bold">سجل المطابقات</h2>
                <p class="text-sm text-ink-muted">الفرق فوق <span dir="ltr" class="tabular-nums">{{ $trim($limit) }}</span> كغ (من الإعدادات) يظهر بالأحمر.</p>
            </div>

            @if ($history->isEmpty())
                <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-8 text-center text-ink-muted">لا مطابقات بعد.</p>
            @else
                <x-table>
                    <thead>
                        <tr>
                            <th scope="col">يوم العمل</th>
                            <th scope="col">المتوقع</th>
                            <th scope="col">الفعلي</th>
                            <th scope="col">الفرق</th>
                            <th scope="col">عدّه</th>
                            <th scope="col">الحساب</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $count)
                            @php
                                $past = ! $count->is_opening && \App\Livewire\ProductCounts\Index::overLimit($count->difference_kg, $limit);
                            @endphp
                            <tr wire:key="count-{{ $count->id }}">
                                <td class="cell-title">
                                    <span class="whitespace-nowrap">{{ $count->work_day->translatedFormat('l j F') }}</span>
                                    <span class="block text-sm font-normal text-ink-muted tabular-nums">{{ $count->counted_at->format('H:i') }}</span>
                                </td>
                                <td data-label="المتوقع">
                                    @if ($count->is_opening)
                                        <x-badge class="whitespace-nowrap">رصيد افتتاحي</x-badge>
                                    @else
                                        <span class="whitespace-nowrap">{!! $kg($count->expected_kg) !!}</span>
                                    @endif
                                </td>
                                <td data-label="الفعلي"><span class="whitespace-nowrap">{!! $kg($count->actual_kg) !!}</span></td>
                                <td data-label="الفرق">
                                    @if ($count->is_opening)
                                        —
                                    @else
                                        <span @class(['inline-flex items-center gap-1.5 whitespace-nowrap font-bold', 'text-danger-ink' => $past, 'text-success-ink' => ! $past])>
                                            <span><span dir="ltr" class="tabular-nums">{{ $trim($count->difference_kg) }}</span> كغ</span>
                                            @if ($past)
                                                <x-badge tone="danger">فوق الحد</x-badge>
                                            @endif
                                        </span>
                                        @isset($enteredAfter[$count->id])
                                            {{-- The count stays as saved; this says what it could not see. --}}
                                            <span class="mt-1 block text-sm text-ink-muted">{!! $kg($enteredAfter[$count->id]) !!} من الدفتر أُدخلت بعد العدّ، والفرق بحسابها {!! $kg(bcadd($count->difference_kg, $enteredAfter[$count->id], 3)) !!}</span>
                                        @endisset
                                    @endif
                                </td>
                                <td data-label="عدّه">{{ $count->countedBy->name }}</td>
                                <td data-label="الحساب" class="text-sm text-ink-muted">
                                    @if ($count->is_opening)
                                        نقطة البداية
                                    @else
                                        @php
                                            $parts = [['', $count->opening_kg, 'افتتاحي'], ['+', $count->produced_kg, 'مُنتَج'], ['−', $count->sold_kg, 'مُباع'], ['−', $count->withdrawn_kg, 'مسحوب']];
                                            if (bccomp($count->delivered_kg, '0', 3) !== 0) { $parts[] = ['−', $count->delivered_kg, 'مؤسسات']; }
                                            if (bccomp($count->distributed_kg, '0', 3) !== 0) { $parts[] = ['−', $count->distributed_kg, 'مجاني']; }
                                            $parts[] = ['−', $count->waste_kg, 'تالف'];
                                        @endphp
                                        {{-- Each part its own box, in the page's direction: the numbers line up with their names. --}}
                                        <div>
                                        <span class="inline-flex flex-wrap items-start gap-x-1.5 gap-y-1">
                                            @foreach ($parts as [$sign, $value, $name])
                                                @if ($sign !== '')
                                                    <span aria-hidden="true">{{ $sign }}</span>
                                                @endif
                                                <span class="flex flex-col items-center leading-tight">
                                                    <span dir="ltr" class="tabular-nums text-ink">{{ $trim($value) }}</span>
                                                    <span class="text-xs">{{ $name }}</span>
                                                </span>
                                            @endforeach
                                        </span>
                                        @if ($count->waste_reason)
                                            <span class="mt-1 block">التالف: {{ $count->waste_reason }}</span>
                                        @endif
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>

                <x-pagination :paginator="$history" />
            @endif
        </section>
    @endif
</div>
