@php
    use App\Enums\PayrollStatus;
    use App\Support\Money;
    use App\Support\Numbers;
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex flex-col gap-1">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-lg font-bold">مسير {{ $payroll->label() }}</h2>
                <x-badge :tone="$payroll->status === PayrollStatus::Cancelled ? 'danger' : 'success'">{{ $payroll->status->label() }}</x-badge>
            </div>
            <p class="text-sm text-ink-muted">
                اعتمده {{ $payroll->approvedBy->name }}، {{ $payroll->approved_at->timezone(config('app.timezone'))->translatedFormat('j F Y، H:i') }}.
                الأرقام كما كانت عند الاعتماد، ولا تتغير.
            </p>
        </div>
        <div class="flex gap-2 max-sm:w-full max-sm:*:flex-1">
            @if ($canCancel && ! $cancelling)
                <x-button variant="outline-danger" wire:click="startCancelling">إلغاء المسير</x-button>
            @endif
            <x-button-link :href="route('payroll.draft')" variant="secondary">الرواتب</x-button-link>
        </div>
    </div>

    @if ($payroll->isCancelled())
        <div class="rounded-lg border border-danger/40 bg-danger-soft px-4 py-3 text-sm text-danger-ink">
            ألغاه {{ $payroll->cancelledBy?->name }} في {{ $payroll->cancelled_at->timezone(config('app.timezone'))->translatedFormat('j F Y، H:i') }}.
            السبب: {{ $payroll->cancelled_reason }}
            <span class="block">لا يُصرف، وأيامه مفتوحة للتصحيح، وما أخذه من السلف عاد ديناً.</span>
        </div>
    @endif

    {{-- Cancelling: folded away until asked for. --}}
    @if ($canCancel && $cancelling)
        <form wire:submit="cancel" class="flex animate-fade-in flex-col gap-3 rounded-lg border border-danger/40 bg-surface p-4 sm:p-5" novalidate>
            <div class="flex flex-col gap-1">
                <h3 class="font-bold">إلغاء المسير</h3>
                <p class="text-sm text-ink-muted">يبقى ظاهراً بأنه ملغى، وتنفتح أيامه لتصحيح الحضور والخصومات، وتعود أقساطه ديناً على العمال. بعدها يُعتمد مسير جديد للفترة.</p>
            </div>
            <x-form.input name="cancelReason" label="سبب الإلغاء" autocomplete="off" placeholder="مثلاً: حضور يوم سُجّل خطأ" autofocus />
            <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                <x-button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="cancel">تأكيد الإلغاء</x-button>
                <x-button variant="secondary" wire:click="stopCancelling">تراجع</x-button>
            </div>
        </form>
    @endif

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">أجر الحضور</p>
            <x-money :amount="$totals['wage']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <p class="text-sm text-ink-muted">أقساط السلف</p>
            <x-money :amount="$totals['advances']" class="text-xl font-bold" />
        </div>
        <div class="rounded-lg border border-crust/40 bg-wheat-soft px-4 py-3">
            <p class="text-sm text-ink-muted">الصافي للصرف ({{ $payroll->items->count() }} عمال)</p>
            <x-money :amount="$payroll->total_net" class="text-xl font-bold" />
        </div>
    </div>

    <x-table>
        <thead>
            <tr>
                <th scope="col">العامل</th>
                <th scope="col">الأيام</th>
                <th scope="col">أجر الحضور</th>
                <th scope="col">مكافآت</th>
                <th scope="col">خصومات</th>
                <th scope="col">سلف</th>
                <th scope="col">الصافي</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($payroll->items as $item)
                <tr wire:key="item-{{ $item->id }}">
                    <td class="cell-title">
                        <span class="flex flex-col gap-0.5">
                            <a href="{{ route('workers.edit', $item->worker) }}" wire:navigate class="text-crust hover:underline">{{ $item->worker->name }}</a>
                            @foreach ($item->adjustments as $adjustment)
                                <span class="text-sm font-normal text-ink-muted">{{ $adjustment->kind->label() }} {{ Money::display($adjustment->amount) }}: {{ $adjustment->reason }}</span>
                            @endforeach
                            @foreach ($item->advanceDeductions as $deduction)
                                <span class="text-sm font-normal text-ink-muted">
                                    قسط سلفة {{ Money::display($deduction->advance->amount) }}: {{ Money::display($deduction->amount) }}
                                    @if (bccomp($deduction->amount, $deduction->due, 2) < 0)
                                        (من {{ Money::display($deduction->due) }})
                                    @endif
                                </span>
                            @endforeach
                            @if ($item->days_unrecorded > 0)
                                <span class="text-sm font-normal text-ink-muted">{{ $item->days_unrecorded }} أيام بلا حضور مسجل</span>
                            @endif
                        </span>
                    </td>
                    <td data-label="الأيام" class="text-sm">
                        {{ collect(['حاضر' => $item->days_present, 'نصف يوم' => $item->days_half, 'إجازة' => $item->days_leave, 'غائب' => $item->days_absent])->filter()->map(fn ($count, $label) => $label.' '.$count)->implode('، ') ?: '—' }}
                        @if (bccomp($item->hours, '0', 2) > 0)
                            <span class="block text-ink-muted">{{ Numbers::trimDecimal($item->hours) }} ساعة</span>
                        @endif
                    </td>
                    <td data-label="أجر الحضور"><x-money :amount="$item->wage" /></td>
                    <td data-label="مكافآت"><x-money :amount="$item->bonuses" /></td>
                    <td data-label="خصومات"><x-money :amount="$item->deductions" /></td>
                    <td data-label="سلف"><x-money :amount="$item->advances" /></td>
                    <td data-label="الصافي" class="font-bold"><x-money :amount="$item->net" /></td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
</div>
