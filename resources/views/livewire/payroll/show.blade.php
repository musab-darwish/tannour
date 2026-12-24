@php
    use App\Support\Arabic;
    use App\Support\Money;
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex flex-col gap-1">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-lg font-bold">مسير {{ $payroll->label() }}</h2>
                <x-badge :tone="$payroll->status->tone()">{{ $payroll->status->label() }}</x-badge>
            </div>
            <p class="text-sm text-ink-muted">
                اعتمده {{ $payroll->approvedBy->name }}، {{ $payroll->approved_at->timezone(config('app.timezone'))->translatedFormat('j F Y، H:i') }}.
                الأرقام كما كانت عند الاعتماد، ولا تتغير.
            </p>
        </div>
        <div class="flex flex-wrap gap-2 max-sm:w-full max-sm:*:flex-1">
            @if ($form === '')
                @if ($canPay)
                    <x-button wire:click="startPaying">صرف المسير</x-button>
                @endif
                @if ($canCancel)
                    <x-button variant="outline-danger" wire:click="startCancelling">إلغاء المسير</x-button>
                @endif
                @if ($canUndo)
                    <x-button variant="outline-danger" wire:click="startUndoingPayment">إلغاء الصرف</x-button>
                @endif
            @endif
            @unless ($payroll->isCancelled())
                <a href="{{ route('payroll.payslips', $payroll) }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-2 rounded-md border border-line bg-surface px-5 py-3 font-medium text-ink transition-[background-color,color,transform] duration-150 hover:bg-wheat-soft active:scale-[0.98]">طباعة القسائم</a>
            @endunless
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

    {{-- The payment, and any wrong one undone before it. --}}
    @if ($payroll->isPaid() || $payroll->expenses->isNotEmpty())
        <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface text-sm">
            @if ($payroll->isPaid() && $payroll->expenses->whereNull('cancelled_at')->isEmpty())
                <li class="px-4 py-3">
                    <span class="font-medium text-success-ink">صُرف</span>، ولا مال فيه:
                    سجّله {{ $payroll->paidBy?->name }} في {{ $payroll->paid_at?->timezone(config('app.timezone'))->translatedFormat('j F Y، H:i') }}.
                </li>
            @endif
            @foreach ($payroll->expenses as $expense)
                <li wire:key="payment-{{ $expense->id }}" class="flex flex-col gap-0.5 px-4 py-3">
                    <span>
                        @if ($expense->isCancelled())
                            <span class="font-medium text-ink-muted line-through">صرف ملغى</span>
                        @else
                            <span class="font-medium text-success-ink">صُرف</span>
                        @endif
                        <x-money :amount="$expense->amount" class="font-medium" />
                        في {{ $expense->spent_on->translatedFormat('j F Y') }}، {{ $expense->methodLabel() }}
                    </span>
                    <span class="text-ink-muted">سجّله {{ $expense->recordedBy->name }}، ويظهر في المصاريف بتصنيف الرواتب.</span>
                    @if ($expense->isCancelled())
                        <span class="text-danger-ink">ملغى: {{ $expense->cancelled_reason }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($form === 'pay' && $canPay)
        <form wire:submit="pay" class="flex animate-fade-in flex-col gap-4 rounded-lg border border-crust/40 bg-surface p-4 sm:p-5" novalidate>
            <div class="flex flex-col gap-1">
                <h3 class="font-bold">صرف المسير</h3>
                <p class="text-sm text-ink-muted">
                    @if (bccomp($payroll->total_net, '0', 2) === 0)
                        لا مال في هذا المسير: يُعلَّم مصروفاً، ولا يُسجَّل مصروف.
                    @else
                        يُصرف كله دفعة واحدة: <x-money :amount="$payroll->total_net" class="font-bold text-ink" />، ويُسجَّل مصروفاً واحداً بتصنيف الرواتب.
                    @endif
                </p>
            </div>

            @if (bccomp($payroll->total_net, '0', 2) > 0)
                <fieldset class="flex flex-col gap-2">
                    <legend class="mb-1 font-medium">من أين</legend>
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach ($methods as $option)
                            <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 text-center font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft has-focus-visible:ring-3 has-focus-visible:ring-crust/30">
                                <input type="radio" wire:model.live="payMethod" value="{{ $option->value }}" class="sr-only">
                                {{ $option->label() }}
                            </label>
                        @endforeach
                    </div>
                    @error('payMethod')
                        <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                    @enderror
                </fieldset>

                <div class="grid gap-4 sm:grid-cols-2">
                    @if ($payMethod === \App\Enums\SupplierPaymentMethod::DrawerCash->value)
                        <x-form.select name="payShiftId" label="من درج وردية" wire:model="payShiftId" hint="يُصرف اليوم، فينقص النقد المتوقع في هذه الوردية.">
                            <option value="">اختر...</option>
                            @foreach ($openShifts as $openShift)
                                <option value="{{ $openShift->id }}">{{ $openShift->user->name }} (#{{ $openShift->id }})</option>
                            @endforeach
                        </x-form.select>
                    @else
                        <x-form.input name="payOn" label="تاريخ الصرف" type="date" :min="$approvedOn" :max="$today->toDateString()" ltr />
                        @if ($payMethod === \App\Enums\SupplierPaymentMethod::Transfer->value)
                            <x-form.input name="payReference" label="رقم الحوالة" autocomplete="off" ltr />
                        @endif
                    @endif
                </div>
            @endif

            <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                <x-button type="submit" wire:loading.attr="disabled" wire:target="pay">تأكيد الصرف</x-button>
                <x-button variant="secondary" wire:click="closeForm">تراجع</x-button>
            </div>
        </form>
    @endif

    {{-- Cancelling, or undoing a payment: folded away until asked for. --}}
    @if (($form === 'cancel' && $canCancel) || ($form === 'undo' && $canUndo))
        <form wire:submit="{{ $form === 'cancel' ? 'cancel' : 'undoPayment' }}" class="flex animate-fade-in flex-col gap-3 rounded-lg border border-danger/40 bg-surface p-4 sm:p-5" novalidate>
            <div class="flex flex-col gap-1">
                @if ($form === 'cancel')
                    <h3 class="font-bold">إلغاء المسير</h3>
                    <p class="text-sm text-ink-muted">يبقى ظاهراً بأنه ملغى، وتنفتح أيامه لتصحيح الحضور والخصومات، وتعود أقساطه ديناً على العمال. بعدها يُعتمد مسير جديد للفترة.</p>
                @else
                    <h3 class="font-bold">إلغاء الصرف</h3>
                    <p class="text-sm text-ink-muted">يُلغى مصروف الرواتب (والنقد من الدرج يعود إليه)، ويعود المسير معتمداً بانتظار الصرف. أرقامه وأيامه لا تتغير.</p>
                @endif
            </div>
            <x-form.input name="cancelReason" label="السبب" autocomplete="off" :placeholder="$form === 'cancel' ? 'مثلاً: حضور يوم سُجّل خطأ' : 'مثلاً: صُرف من الدرج الخطأ'" autofocus />
            <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                <x-button type="submit" variant="danger" wire:loading.attr="disabled">تأكيد الإلغاء</x-button>
                <x-button variant="secondary" wire:click="closeForm">تراجع</x-button>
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
            <p class="text-sm text-ink-muted">الصافي للصرف ({{ Arabic::count($payroll->items->count(), 'عامل واحد', 'عاملان', 'عمال', 'عاملاً') }})</p>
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
                                <span class="text-sm font-normal text-ink-muted">{{ Arabic::count($item->days_unrecorded, 'يوم واحد', 'يومان', 'أيام', 'يوماً') }} بلا حضور مسجل</span>
                            @endif
                            @unless ($payroll->isCancelled())
                                <a href="{{ route('payroll.payslips', ['payroll' => $payroll, 'worker' => $item->worker_id]) }}" target="_blank" rel="noopener" class="w-fit text-sm font-normal text-crust hover:underline">طباعة قسيمته</a>
                            @endunless
                        </span>
                    </td>
                    <td data-label="الأيام" class="text-sm">
                        {{ collect(['حاضر' => $item->days_present, 'نصف يوم' => $item->days_half, 'إجازة' => $item->days_leave, 'غائب' => $item->days_absent])->filter()->map(fn ($count, $label) => $label.' '.$count)->implode('، ') ?: '—' }}
                        @if (bccomp($item->hours, '0', 2) > 0)
                            <span class="block text-ink-muted">{{ Arabic::hours($item->hours) }}</span>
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
