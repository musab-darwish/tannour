<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">ما يصرفه المخبز غير شراء المواد: إيجار، كهرباء، صيانة... المصروف لا يُعدَّل بعد تسجيله.</p>
        <x-button-link :href="route('expenses.categories')" variant="secondary" class="max-sm:w-full">التصنيفات</x-button-link>
    </div>

    <form wire:submit="save" class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4 sm:p-5" novalidate>
        <h2 class="text-lg font-bold">مصروف جديد</h2>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-form.select name="categoryId" label="التصنيف" wire:model="categoryId">
                <option value="">اختر...</option>
                @foreach ($categories->filter(fn ($category) => $category->is_active && ! $category->is_payroll) as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-form.select>
            <x-form.input name="amount" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
        </div>

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-1 font-medium">من أين</legend>
            <div class="grid gap-2 sm:grid-cols-3">
                @foreach ($methods as $option)
                    <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 text-center font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft has-focus-visible:ring-3 has-focus-visible:ring-crust/30">
                        <input type="radio" wire:model.live="method" value="{{ $option->value }}" class="sr-only">
                        {{ $option->label() }}
                    </label>
                @endforeach
            </div>
            @error('method')
                <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
            @if ($method === \App\Enums\SupplierPaymentMethod::DrawerCash->value)
                <x-form.select name="shiftId" label="من درج وردية" wire:model="shiftId" hint="يُصرف اليوم، فينقص النقد المتوقع في هذه الوردية.">
                    <option value="">اختر...</option>
                    @foreach ($openShifts as $openShift)
                        <option value="{{ $openShift->id }}">{{ $openShift->user->name }} (#{{ $openShift->id }})</option>
                    @endforeach
                </x-form.select>
            @else
                <x-form.input name="spentOn" label="التاريخ" type="date" :max="$today" ltr />
                @if ($method === \App\Enums\SupplierPaymentMethod::Transfer->value)
                    <x-form.input name="reference" label="رقم الحوالة" autocomplete="off" ltr />
                @endif
            @endif
        </div>

        @if ($initiatives->isNotEmpty() || $initiativeId !== '')
            <x-form.select name="initiativeId" label="من مال مبادرة (اختياري)" wire:model="initiativeId" hint="يظهر في تقرير المبادرة، ولا يتجاوز ما بقي من مالها.">
                <option value="">لا، من مال المخبز</option>
                @foreach ($initiatives as ['initiative' => $option, 'left' => $left])
                    <option value="{{ $option->id }}">{{ $option->name }} (بقي {{ \App\Support\Money::display($left) }})</option>
                @endforeach
            </x-form.select>
        @endif

        <x-form.input name="note" label="ملاحظة (اختياري)" autocomplete="off" placeholder="مثلاً: فاتورة كهرباء نوفمبر" />

        <x-button type="submit" class="sm:w-fit" wire:loading.attr="disabled" wire:target="save">تسجيل المصروف</x-button>
    </form>

    <section class="flex flex-col gap-4" aria-labelledby="spent-title">
        <div class="grid gap-3 sm:grid-cols-2">
            <x-form.select name="month" label="الشهر" wire:model.live="month">
                @foreach ($months as $option)
                    <option value="{{ $option->format('Y-m') }}">{{ $option->translatedFormat('F Y') }}</option>
                @endforeach
            </x-form.select>
            <x-form.select name="category" label="التصنيف" wire:model.live="category">
                <option value="">كل التصنيفات</option>
                @foreach ($categories as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-form.select>
        </div>

        <div class="flex flex-wrap items-baseline justify-between gap-2 rounded-lg border border-line bg-surface px-4 py-3">
            <h2 id="spent-title" class="font-bold">مصاريف {{ $monthLabel }}</h2>
            <x-money :amount="$total" class="text-xl font-bold" />
        </div>

        @if ($page->isEmpty())
            <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
                لا مصاريف مسجلة هنا.
            </div>
        @else
            <x-table>
                <thead>
                    <tr>
                        <th scope="col">التصنيف</th>
                        <th scope="col">التاريخ</th>
                        <th scope="col">من أين</th>
                        <th scope="col">المبلغ</th>
                        <th scope="col"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($page as $expense)
                        <tr wire:key="expense-{{ $expense->id }}" class="transition-colors md:hover:bg-dough/60">
                            @if ($cancellingId === $expense->id && ! $expense->isCancelled())
                                <td colspan="5">
                                    <form wire:submit="cancel" class="flex w-full animate-fade-in flex-col gap-3" novalidate>
                                        <x-form.input name="cancelReason" :label="'سبب إلغاء مصروف '.$expense->category->name.' '.\App\Support\Money::display($expense->amount)" autocomplete="off" placeholder="مثلاً: سُجّل مرتين" autofocus compact />
                                        <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                            <x-button type="submit" variant="danger" size="sm" wire:loading.attr="disabled" wire:target="cancel">تأكيد الإلغاء</x-button>
                                            <x-button variant="secondary" size="sm" wire:click="stopCancelling">تراجع</x-button>
                                        </div>
                                    </form>
                                </td>
                            @else
                            <td class="cell-title">
                                <span class="flex flex-col">
                                    <span @class(['text-ink-muted line-through' => $expense->isCancelled()])>{{ $expense->category->name }}</span>
                                    @if ($expense->payroll_id !== null)
                                        <a href="{{ route('payroll.show', $expense->payroll_id) }}" wire:navigate class="text-sm font-normal text-crust hover:underline">{{ $expense->note }}</a>
                                    @elseif ($expense->note)
                                        <span class="text-sm font-normal text-ink-muted">{{ $expense->note }}</span>
                                    @endif
                                    @if ($expense->initiative)
                                        <span class="text-sm font-normal text-ink-muted">من مال {{ $expense->initiative->name }}</span>
                                    @endif
                                    @if ($expense->isCancelled())
                                        <span class="text-sm font-normal text-danger-ink">ملغى: {{ $expense->cancelled_reason }}</span>
                                    @endif
                                </span>
                            </td>
                            <td data-label="التاريخ" class="tabular-nums">{{ $expense->spent_on->translatedFormat('j F') }}</td>
                            <td data-label="من أين">
                                {{ $expense->methodLabel() }}
                                <span class="block text-sm text-ink-muted">سجّله {{ $expense->recordedBy->name }}</span>
                            </td>
                            <td data-label="المبلغ" @class(['font-medium', 'text-ink-muted line-through' => $expense->isCancelled()])><x-money :amount="$expense->amount" /></td>
                            <td @class(['cell-actions', 'max-md:hidden' => $expense->isCancelled() || $expense->payroll_id !== null])>
                                {{-- Cash from a drawer goes back into it: only while that shift is open. A payroll's payment is undone from the payroll. --}}
                                @if (! $expense->isCancelled() && $expense->payroll_id === null && ($expense->shift === null || $expense->shift->isOpen()))
                                    <x-button variant="outline-danger" size="sm" wire:click="startCancelling({{ $expense->id }})">إلغاء</x-button>
                                @endif
                            </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <x-pagination :paginator="$page" />
        @endif
    </section>
</div>
