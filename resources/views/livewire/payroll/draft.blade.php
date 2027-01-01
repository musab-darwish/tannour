@php
    use App\Support\Arabic;
    use App\Support\Money;
    use App\Support\WorkDay;

    $today = WorkDay::today();
    $statusLabels = ['present' => 'حاضر', 'half_day' => 'نصف يوم', 'leave' => 'إجازة', 'absent' => 'غائب'];
@endphp

<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <p class="text-ink-muted">
        مسودة تُحسب من الحضور والأجور والسلف والخصومات كلما فُتحت، فأي تصحيح يظهر فوراً.
        اليوم بلا حضور مسجل لا يُدفع للأجر اليومي وبالساعة، ويُدفع للأسبوعي والشهري (لا يُخصم إلا غياب مسجل).
    </p>

    <div class="grid gap-3 rounded-lg border border-line bg-surface p-4 sm:grid-cols-3">
        <x-form.select name="frequency" label="يُصرف أجرهم" wire:model.live="frequency">
            @foreach ($frequencies as $option)
                <option value="{{ $option->value }}">{{ $option->label() }}</option>
            @endforeach
        </x-form.select>
        <x-form.input name="from" label="من" type="date" live compact ltr />
        <x-form.input name="to" label="إلى" type="date" live compact ltr />

        <div class="flex gap-2 sm:col-span-3 *:flex-1 sm:*:flex-none">
            <x-button variant="secondary" size="sm" wire:click="shift(-1)">الفترة السابقة</x-button>
            <x-button variant="secondary" size="sm" wire:click="shift(1)">الفترة التالية</x-button>
        </div>
    </div>

    @if ($error)
        <p role="alert" class="animate-fade-in rounded-md bg-danger-soft px-3 py-2 font-medium text-danger-ink">{{ $error }}</p>
    @else
        @if ($notEnded)
            <p class="rounded-md bg-warning-soft px-3 py-2 text-sm font-medium text-warning-ink">الفترة لم تنتهِ بعد: الأرقام تقدير حتى آخر يوم فيها.</p>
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
                <p class="text-sm text-ink-muted">الصافي للصرف ({{ Arabic::count(count($lines), 'عامل واحد', 'عاملان', 'عمال', 'عاملاً') }})</p>
                <x-money :amount="$totals['net']" class="text-xl font-bold" />
            </div>
        </div>

        @if ($warnings > 0)
            <p class="text-sm font-medium text-warning-ink">{{ Arabic::count($warnings, 'عامل واحد عنده ما يُراجَع قبل الاعتماد (مبيّن تحت اسمه)', 'عاملان عندهما ما يُراجَع قبل الاعتماد (مبيّن تحت اسميهما)', 'عمال عندهم ما يُراجَع قبل الاعتماد (مبيّن تحت أسمائهم)', 'عاملاً عندهم ما يُراجَع قبل الاعتماد (مبيّن تحت أسمائهم)') }}.</p>
        @endif

        @if ($covering)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-success/40 bg-success-soft px-4 py-3">
                <p class="font-medium text-success-ink">اعتُمد مسير لأيام من هذه الفترة: {{ $covering->label() }}. الأرقام هنا مسودة، والمعتمد لا يتغير.</p>
                <x-button-link :href="route('payroll.show', $covering)" variant="secondary" size="sm">عرض المسير</x-button-link>
            </div>
        @elseif ($lines !== [] && $canApprove)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-line bg-surface px-4 py-3">
                @if ($notEnded)
                    <p class="text-sm text-ink-muted">يُعتمد المسير بعد آخر يوم في الفترة.</p>
                @elseif ($todayUnrecorded !== [])
                    <p class="text-sm text-ink-muted">اليوم آخر يوم في الفترة: يُعتمد المسير بعد تسجيل حضوره عند {{ implode('، ', $todayUnrecorded) }}، أو غداً.</p>
                    @can(\App\Enums\Permission::RecordAttendance->value)
                        <x-button-link :href="route('attendance')" variant="secondary" size="sm">الحضور</x-button-link>
                    @endcan
                @elseif ($hasNegative)
                    <p class="text-sm font-medium text-danger-ink">لا يُعتمد: عند أحد العمال خصومات أكبر من أجره.</p>
                @else
                    <p class="text-sm text-ink-muted">بعد الاعتماد تُجمَّد الأرقام، ويُحسب ما خُصم من السلف.</p>
                    <x-confirm
                        title="اعتماد المسير؟"
                        :message="'الصافي للصرف '.Money::display($totals['net']).' ('.Arabic::count(count($lines), 'عامل واحد', 'عاملان', 'عمال', 'عاملاً').').'.($warnings > 0 ? ' عند '.match ($warnings) { 1 => 'واحد', 2 => 'اثنين', default => (string) $warnings }.' منهم ما يُراجَع (مبيّن تحت أسمائهم).' : '').' الأرقام لا تتغير بعد الاعتماد.'"
                        confirm-label="اعتماد"
                        tone="primary"
                        wire:click="approve"
                    >
                        <x-slot:trigger>
                            <x-button class="max-sm:w-full">اعتماد المسير</x-button>
                        </x-slot:trigger>
                    </x-confirm>
                @endif
            </div>
        @endif

        @if ($lines === [])
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
                لا عمال بهذه الدورية في هذه الفترة.
            </div>
        @else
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
                    @foreach ($lines as $line)
                        @php($pastUnrecorded = count(array_filter($line->unrecorded, fn ($day) => ! $day->isAfter($today))))
                        <tr wire:key="payroll-{{ $line->worker->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col gap-0.5">
                                    <a href="{{ route('workers.edit', $line->worker) }}" wire:navigate class="text-crust hover:underline">{{ $line->worker->name }}</a>
                                    @unless ($line->worker->is_active)
                                        <span class="text-sm font-normal text-ink-muted">موقوف: آخر أجر له</span>
                                    @endunless
                                    @foreach ($line->adjustments as $adjustment)
                                        <span class="text-sm font-normal text-ink-muted">{{ $adjustment->kind->label() }} {{ Money::display($adjustment->amount) }}: {{ $adjustment->reason }}</span>
                                    @endforeach
                                    @foreach ($line->advances as $installment)
                                        <span class="text-sm font-normal text-ink-muted">قسط سلفة {{ Money::display($installment['advance']->amount) }}: {{ Money::display($installment['taken']) }}</span>
                                    @endforeach
                                    @if ($pastUnrecorded > 0)
                                        <span class="text-sm font-medium text-warning-ink">{{ Arabic::count($pastUnrecorded, 'يوم واحد', 'يومان', 'أيام', 'يوماً') }} بلا حضور مسجل</span>
                                    @endif
                                    @foreach ($line->warnings as $warning)
                                        <span @class(['text-sm font-medium', 'text-danger-ink' => $line->isNegative(), 'text-warning-ink' => ! $line->isNegative()])>{{ $warning }}</span>
                                    @endforeach
                                </span>
                            </td>
                            <td data-label="الأيام" class="text-sm">
                                {{ collect($line->days)->filter()->map(fn ($count, $status) => $statusLabels[$status].' '.$count)->implode('، ') ?: '—' }}
                                @if (bccomp($line->hours, '0', 2) > 0)
                                    <span class="block text-ink-muted">{{ Arabic::hours($line->hours) }}</span>
                                @endif
                            </td>
                            <td data-label="أجر الحضور"><x-money :amount="$line->wage" /></td>
                            <td data-label="مكافآت"><x-money :amount="$line->bonuses" /></td>
                            <td data-label="خصومات"><x-money :amount="$line->deductions" /></td>
                            <td data-label="سلف"><x-money :amount="$line->advancesTaken" /></td>
                            <td data-label="الصافي" @class(['font-bold', 'text-danger-ink' => $line->isNegative()])><x-money :amount="$line->net" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    @endif

    <section class="flex flex-col gap-3" aria-labelledby="approved-title">
        <h2 id="approved-title" class="text-lg font-bold">المسيرات المعتمدة</h2>

        @if ($payrolls->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-8 text-center text-ink-muted">
                لم يُعتمد مسير بعد.
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">المسير</th>
                        <th scope="col">العمال</th>
                        <th scope="col">الصافي</th>
                        <th scope="col">الحالة</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($payrolls as $payroll)
                        <tr wire:key="approved-{{ $payroll->id }}">
                            <td class="cell-title">
                                <span class="flex flex-col">
                                    <a href="{{ route('payroll.show', $payroll) }}" wire:navigate class="text-crust hover:underline">{{ $payroll->label() }}</a>
                                    <span class="text-sm font-normal text-ink-muted">اعتمده {{ $payroll->approvedBy->name }}</span>
                                </span>
                            </td>
                            <td data-label="العمال" class="tabular-nums">{{ $payroll->items_count }}</td>
                            <td data-label="الصافي" @class(['font-medium', 'text-ink-muted line-through' => $payroll->status === \App\Enums\PayrollStatus::Cancelled])><x-money :amount="$payroll->total_net" /></td>
                            <td data-label="الحالة"><x-badge :tone="$payroll->status->tone()">{{ $payroll->status->label() }}</x-badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <x-pagination :paginator="$payrolls" />
        @endif
    </section>
</div>
