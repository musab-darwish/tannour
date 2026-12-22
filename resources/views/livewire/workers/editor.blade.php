<div class="mx-auto flex max-w-2xl flex-col gap-6">
    <form wire:submit="save" class="flex flex-col gap-6" novalidate>
        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div class="grid gap-5 sm:grid-cols-2">
                <x-form.input name="form.name" label="اسم العامل" autocomplete="off" placeholder="مثلاً: أبو محمد الخبّاز" />
                <x-form.input name="form.job" label="الوظيفة" autocomplete="off" placeholder="مثلاً: خبّاز، عجّان، بائع" />
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <x-form.input name="form.phone" label="الجوال (اختياري)" type="tel" inputmode="numeric" autocomplete="off" ltr />
                <x-form.input name="form.started_on" label="بدأ العمل في" type="date" :disabled="$lastLockedDay !== null" :hint="$lastLockedDay ? 'له مسير معتمد، فلا يتغير.' : null" ltr />
            </div>

            <x-form.select name="form.pay_frequency" label="يُصرف أجره" wire:model="form.pay_frequency">
                @foreach ($frequencies as $frequency)
                    <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                @endforeach
            </x-form.select>
        </section>

        @unless ($form->worker)
            <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
                <div>
                    <h2 class="text-lg font-bold">الأجر</h2>
                    <p class="text-sm text-ink-muted">يبدأ من يوم بدء العمل. يتغيّر لاحقاً بأجر جديد من يوم محدد، ولا يتغيّر ما حُسب قبله.</p>
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <x-form.select name="form.wage_type" label="نوع الأجر" wire:model="form.wage_type">
                        @foreach ($wageTypes as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </x-form.select>
                    <x-form.input name="form.wage" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
                </div>
            </section>
        @endunless

        <x-form.actions>
            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">حفظ</x-button>
            <x-button-link :href="route('workers.index')" variant="secondary">رجوع</x-button-link>
        </x-form.actions>
    </form>

    @if ($form->worker)
        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
            <div>
                <h2 class="text-lg font-bold">الأجر</h2>
                <p class="text-sm text-ink-muted">الأجر لا يُعدَّل: الزيادة، أو تصحيح خطأ، أجر جديد من يوم محدد. ما قبل ذلك اليوم يبقى على الأجر القديم.</p>
            </div>

            <ol class="flex flex-col divide-y divide-line rounded-md border border-line">
                @foreach ($wages as $wage)
                    <li wire:key="wage-{{ $wage->id }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3 py-2.5">
                        <div class="flex items-center gap-2">
                            <x-money :amount="$wage->amount" class="font-bold" />
                            <span class="text-sm text-ink-muted">{{ $wage->type->per() }}</span>
                            @if ($currentWage?->is($wage))
                                <x-badge tone="success">الحالي</x-badge>
                            @elseif ($wage->starts_on->isAfter($today))
                                <x-badge tone="warning">لاحقاً</x-badge>
                            @endif
                        </div>
                        <p class="text-sm text-ink-muted">
                            من {{ $wage->starts_on->translatedFormat('j F Y') }}، أدخله {{ $wage->createdBy->name }}
                        </p>
                    </li>
                @endforeach
            </ol>

            <form wire:submit="changeWage" class="flex flex-col gap-4 border-t border-line pt-5" novalidate>
                <h3 class="font-bold">أجر جديد</h3>

                <div class="grid gap-4 sm:grid-cols-3">
                    <x-form.select name="newWageType" label="نوع الأجر" wire:model="newWageType">
                        @foreach ($wageTypes as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </x-form.select>
                    <x-form.input name="newWage" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
                    <x-form.input name="newWageFrom" label="يبدأ من" type="date" :min="$lastLockedDay?->addDay()->toDateString()" :hint="$lastLockedDay ? 'بعد آخر مسير معتمد ('.$lastLockedDay->translatedFormat('j F').').' : null" ltr />
                </div>

                <x-button type="submit" variant="secondary" class="sm:w-fit" wire:loading.attr="disabled" wire:target="changeWage">حفظ الأجر الجديد</x-button>
            </form>
        </section>

        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="advances-title">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="advances-title" class="text-lg font-bold">السُّلَف</h2>
                    <p class="text-sm text-ink-muted">مال يأخذه قبل راتبه، ويُخصم من رواتبه القادمة على أقساط.</p>
                </div>
                <div class="text-end">
                    <p class="text-sm text-ink-muted">عليه الآن</p>
                    <x-money :amount="$outstanding" :class="bccomp($outstanding, '0', 2) > 0 ? 'text-xl font-bold text-warning-ink' : 'text-xl font-bold'" />
                </div>
            </div>

            @if ($advances->isNotEmpty())
                <ol class="flex flex-col divide-y divide-line rounded-md border border-line">
                    @foreach ($advances as $advance)
                        <li wire:key="advance-{{ $advance->id }}" class="flex flex-col gap-2 px-3 py-2.5">
                            @if ($cancellingAdvanceId === $advance->id && ! $advance->isCancelled())
                                <form wire:submit="cancelAdvance" class="flex animate-fade-in flex-col gap-3" novalidate>
                                    <x-form.input name="cancelReason" :label="'سبب إلغاء سلفة '.\App\Support\Money::display($advance->amount)" autocomplete="off" placeholder="مثلاً: سُجّلت مرتين" autofocus compact />
                                    <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                        <x-button type="submit" variant="danger" size="sm" wire:loading.attr="disabled" wire:target="cancelAdvance">تأكيد الإلغاء</x-button>
                                        <x-button variant="secondary" size="sm" wire:click="stopCancelling">تراجع</x-button>
                                    </div>
                                </form>
                            @else
                                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <x-money :amount="$advance->amount" :class="$advance->isCancelled() ? 'font-bold text-ink-muted line-through' : 'font-bold'" />
                                        <span class="text-sm text-ink-muted">
                                            @if ($advance->installments === 1)
                                                دفعة واحدة
                                            @else
                                                على {{ $advance->installments }} أقساط، القسط {{ \App\Support\Money::display($advance->installmentAmounts()[0]) }}
                                            @endif
                                        </span>
                                        @if ($advance->isCancelled())
                                            <x-badge tone="danger">ملغاة</x-badge>
                                        @endif
                                    </div>
                                    {{-- Cash from a drawer goes back into it: only while that shift is open. --}}
                                    @if (in_array($advance->id, $advancesInPayroll, true))
                                        <x-badge tone="neutral">في مسير معتمد</x-badge>
                                    @elseif (! $advance->isCancelled() && ($advance->shift === null || $advance->shift->isOpen()))
                                        <x-button variant="outline-danger" size="sm" wire:click="startCancelling({{ $advance->id }})">إلغاء</x-button>
                                    @endif
                                </div>
                                <p class="text-sm text-ink-muted">
                                    {{ $advance->given_on->translatedFormat('j F Y') }}، {{ $advance->methodLabel() }}، سجّلها {{ $advance->recordedBy->name }}
                                </p>
                                @if ($advance->note)
                                    <p class="text-sm text-ink-muted">{{ $advance->note }}</p>
                                @endif
                                @if ($advance->isCancelled())
                                    <p class="text-sm text-danger-ink">ملغاة: {{ $advance->cancelled_reason }}</p>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif

            @if ($form->worker->is_active)
                <form wire:submit="giveAdvance" class="flex flex-col gap-4 border-t border-line pt-5" novalidate>
                    <h3 class="font-bold">سلفة جديدة</h3>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-form.input name="advanceAmount" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
                        <x-form.input name="advanceInstallments" label="تُسدَّد على (عدد الرواتب)" inputmode="numeric" autocomplete="off" :hint="'من 1 حتى '.$maxInstallments.'. يُخصم قسط من كل راتب.'" ltr />
                    </div>

                    <fieldset class="flex flex-col gap-2">
                        <legend class="mb-1 font-medium">من أين</legend>
                        <div class="grid gap-2 sm:grid-cols-3">
                            @foreach ($methods as $option)
                                <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 text-center font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft has-focus-visible:ring-3 has-focus-visible:ring-crust/30">
                                    <input type="radio" wire:model.live="advanceMethod" value="{{ $option->value }}" class="sr-only">
                                    {{ $option->label() }}
                                </label>
                            @endforeach
                        </div>
                        @error('advanceMethod')
                            <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <div class="grid gap-4 sm:grid-cols-2">
                        @if ($advanceMethod === \App\Enums\SupplierPaymentMethod::DrawerCash->value)
                            <x-form.select name="advanceShiftId" label="من درج وردية" wire:model="advanceShiftId" hint="تُصرف اليوم، فينقص النقد المتوقع في هذه الوردية.">
                                <option value="">اختر...</option>
                                @foreach ($openShifts as $openShift)
                                    <option value="{{ $openShift->id }}">{{ $openShift->user->name }} (#{{ $openShift->id }})</option>
                                @endforeach
                            </x-form.select>
                        @else
                            <x-form.input name="advanceGivenOn" label="التاريخ" type="date" :max="$today->toDateString()" ltr />
                            @if ($advanceMethod === \App\Enums\SupplierPaymentMethod::Transfer->value)
                                <x-form.input name="advanceReference" label="رقم الحوالة" autocomplete="off" ltr />
                            @endif
                        @endif
                    </div>

                    <x-form.input name="advanceNote" label="ملاحظة (اختياري)" autocomplete="off" placeholder="مثلاً: لعلاج ابنه" />

                    <x-button type="submit" variant="secondary" class="sm:w-fit" wire:loading.attr="disabled" wire:target="giveAdvance">تسجيل السلفة</x-button>
                </form>
            @else
                <p class="border-t border-line pt-5 text-sm text-ink-muted">{{ $form->worker->name }} موقوف عن العمل، فلا يأخذ سلفة جديدة.</p>
            @endif
        </section>

        <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5" aria-labelledby="adjustments-title">
            <div>
                <h2 id="adjustments-title" class="text-lg font-bold">الخصومات والمكافآت</h2>
                <p class="text-sm text-ink-muted">تُطبَّق في المسير الذي يشمل تاريخها. الغياب يُخصم من الحضور تلقائياً، فلا تسجّله هنا.</p>
            </div>

            @if ($adjustments->isNotEmpty())
                <ol class="flex flex-col divide-y divide-line rounded-md border border-line">
                    @foreach ($adjustments as $adjustment)
                        <li wire:key="adjustment-{{ $adjustment->id }}" class="flex flex-col gap-2 px-3 py-2.5">
                            @if ($cancellingAdjustmentId === $adjustment->id && ! $adjustment->isCancelled())
                                <form wire:submit="cancelAdjustment" class="flex animate-fade-in flex-col gap-3" novalidate>
                                    <x-form.input name="cancelReason" :label="'سبب إلغاء '.$adjustment->kind->label().' '.\App\Support\Money::display($adjustment->amount)" autocomplete="off" placeholder="مثلاً: سُجّل للعامل الخطأ" autofocus compact />
                                    <div class="flex gap-2 *:flex-1 sm:*:flex-none">
                                        <x-button type="submit" variant="danger" size="sm" wire:loading.attr="disabled" wire:target="cancelAdjustment">تأكيد الإلغاء</x-button>
                                        <x-button variant="secondary" size="sm" wire:click="stopCancelling">تراجع</x-button>
                                    </div>
                                </form>
                            @else
                                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <x-badge :tone="$adjustment->isCancelled() ? 'neutral' : ($adjustment->kind === \App\Enums\AdjustmentKind::Bonus ? 'success' : 'warning')">{{ $adjustment->kind->label() }}</x-badge>
                                        <x-money :amount="$adjustment->amount" :class="$adjustment->isCancelled() ? 'font-bold text-ink-muted line-through' : 'font-bold'" />
                                        @if ($adjustment->isCancelled())
                                            <x-badge tone="danger">ملغى</x-badge>
                                        @endif
                                    </div>
                                    @if (in_array($adjustment->id, $adjustmentsInPayroll, true))
                                        <x-badge tone="neutral">في مسير معتمد</x-badge>
                                    @elseif (! $adjustment->isCancelled())
                                        <x-button variant="outline-danger" size="sm" wire:click="startCancellingAdjustment({{ $adjustment->id }})">إلغاء</x-button>
                                    @endif
                                </div>
                                <p class="text-sm">{{ $adjustment->reason }}</p>
                                <p class="text-sm text-ink-muted">{{ $adjustment->applies_on->translatedFormat('j F Y') }}، سجّله {{ $adjustment->recordedBy->name }}</p>
                                @if ($adjustment->isCancelled())
                                    <p class="text-sm text-danger-ink">ملغى: {{ $adjustment->cancelled_reason }}</p>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif

            @if ($form->worker->is_active)
                <form wire:submit="recordAdjustment" class="flex flex-col gap-4 border-t border-line pt-5" novalidate>
                    <h3 class="font-bold">خصم أو مكافأة</h3>

                    <fieldset class="flex flex-col gap-2">
                        <legend class="sr-only">النوع</legend>
                        <div class="grid grid-cols-2 gap-2 sm:w-80">
                            @foreach ($adjustmentKinds as $option)
                                <label class="relative flex cursor-pointer items-center justify-center rounded-md border border-line px-3 py-2.5 text-center font-medium transition-colors has-checked:border-crust has-checked:bg-wheat-soft has-focus-visible:ring-3 has-focus-visible:ring-crust/30">
                                    <input type="radio" wire:model="adjustmentKind" value="{{ $option->value }}" class="sr-only">
                                    {{ $option->label() }}
                                </label>
                            @endforeach
                        </div>
                        @error('adjustmentKind')
                            <p class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-form.input name="adjustmentAmount" label="المبلغ" inputmode="decimal" autocomplete="off" ltr />
                        <x-form.input name="adjustmentOn" label="التاريخ" type="date" :max="$today->toDateString()" hint="يحدد المسير الذي يُطبَّق فيه." ltr />
                    </div>

                    <x-form.input name="adjustmentReason" label="السبب" autocomplete="off" placeholder="مثلاً: كسر صينية، أو مكافأة العيد" />

                    <x-button type="submit" variant="secondary" class="sm:w-fit" wire:loading.attr="disabled" wire:target="recordAdjustment">تسجيل</x-button>
                </form>
            @else
                <p class="border-t border-line pt-5 text-sm text-ink-muted">{{ $form->worker->name }} موقوف عن العمل، فلا يُسجَّل له خصم ولا مكافأة.</p>
            @endif
        </section>
    @endif
</div>
