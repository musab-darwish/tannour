@php($key = \App\Enums\SettingKey::class)

<form wire:submit="save" class="mx-auto flex max-w-2xl flex-col gap-6" novalidate>
    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div>
            <h2 class="text-xl font-bold">بيانات المخبز</h2>
            <p class="mt-1 text-sm text-ink-muted">تظهر على الفواتير المطبوعة.</p>
        </div>

        <x-form.input name="values.bakery_name" :label="$key::BakeryName->label()" autocomplete="off" />
        <x-form.input name="values.bakery_address" :label="$key::BakeryAddress->label().' (اختياري)'" autocomplete="off" />
        <x-form.input
            name="values.bakery_phone"
            :label="$key::BakeryPhone->label().' (اختياري)'"
            type="tel"
            inputmode="numeric"
            autocomplete="off"
            ltr
        />

        <div class="flex flex-col gap-3">
            <p class="font-medium">{{ $key::BakeryLogo->label() }} (اختياري)</p>

            <div class="flex flex-wrap items-center gap-4">
                <div class="flex size-24 shrink-0 items-center justify-center overflow-hidden rounded-md border border-line bg-dough">
                    @if ($logo && ! $errors->has('logo'))
                        <img src="{{ $logo->temporaryUrl() }}" alt="معاينة الشعار الجديد" class="size-full object-contain">
                    @elseif ($hasLogo)
                        <img src="{{ route('branding.logo', ['v' => $logoVersion]) }}" alt="شعار المخبز" class="size-full object-contain">
                    @else
                        <span class="text-sm text-ink-muted">لا يوجد</span>
                    @endif
                </div>

                <div class="flex min-w-0 flex-1 flex-col gap-2">
                    <label class="inline-flex w-fit cursor-pointer items-center justify-center rounded-md border border-line bg-surface px-3 py-2 text-sm font-medium transition-colors hover:bg-wheat-soft focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-crust">
                        <span wire:loading.remove wire:target="logo">{{ $hasLogo || $logo ? 'اختيار صورة أخرى' : 'اختيار صورة' }}</span>
                        <span wire:loading wire:target="logo">جارٍ الرفع…</span>
                        <input type="file" wire:model="logo" accept="image/png,image/jpeg" class="sr-only">
                    </label>

                    <p class="text-sm text-ink-muted">PNG أو JPG، حتى 1 ميغابايت. يُفضَّل بالأبيض والأسود ليظهر جيداً على الطابعة الحرارية.</p>

                    @if ($logo)
                        <x-button variant="ghost" size="sm" class="w-fit" wire:click="discardLogo">تراجع عن الصورة</x-button>
                    @elseif ($hasLogo)
                        <x-confirm
                            title="حذف شعار المخبز؟"
                            message="لن يظهر شعار على الفواتير حتى ترفع غيره."
                            confirm-label="حذف الشعار"
                            wire:click="removeLogo"
                        >
                            <x-slot:trigger>
                                <x-button variant="outline-danger" size="sm" class="w-fit">حذف الشعار</x-button>
                            </x-slot:trigger>
                        </x-confirm>
                    @endif
                </div>
            </div>

            @error('logo')
                <p role="alert" class="animate-fade-in text-sm font-medium text-danger-ink">{{ $message }}</p>
            @enderror
        </div>
    </section>

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">الطحين والخبز</h2>

        <x-form.input
            name="values.flour_to_bread_ratio"
            :label="$key::FlourToBreadRatio->label()"
            inputmode="decimal"
            autocomplete="off"
            hint="يُطبَّق على الإيداعات والإنتاج الجديد فقط، ولا يغيّر أرصدة الزبائن الحالية."
            ltr
        />

        <x-form.input
            name="values.standard_bag_weight_kg"
            :label="$key::StandardBagWeightKg->label()"
            inputmode="decimal"
            autocomplete="off"
            hint="يُنبَّه الكاشير إن زاد وزن الطحين عن عدد الأكياس × هذا الوزن."
            ltr
        />

        <x-form.select
            name="values.work_day_start_hour"
            :label="$key::WorkDayStartHour->label()"
            wire:model="values.work_day_start_hour"
            hint="ما قبل هذه الساعة يُحسب على اليوم السابق، في الإنتاج والمطابقة. تغييرها يغيّر تجميع الأيام السابقة أيضاً."
        >
            @foreach ($workDayHours as $hour)
                <option value="{{ $hour }}">{{ str_pad($hour, 2, '0', STR_PAD_LEFT) }}:00{{ $hour === '0' ? ' (منتصف الليل)' : '' }}</option>
            @endforeach
        </x-form.select>
    </section>

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <h2 class="text-xl font-bold">البيع والفواتير</h2>

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-md bg-dough/70 px-3 py-2.5">
            <div>
                <p class="font-medium">طرق التحويل</p>
                <p class="text-sm text-ink-muted">البنوك والتطبيقات المقبولة عند الدفع بتحويل.</p>
            </div>

            <x-button-link :href="route('settings.transfer-methods')" variant="secondary" size="sm">إدارة الطرق</x-button-link>
        </div>

        <x-form.input
            name="values.quick_weights"
            :label="$key::QuickWeights->label()"
            inputmode="decimal"
            autocomplete="off"
            hint="تفصل بينها فواصل، حتى 6 أزرار. مثال: 1, 1.5, 2, 3"
            ltr
        />

        <x-form.input
            name="values.unusual_weight_kg"
            :label="$key::UnusualWeightKg->label()"
            inputmode="decimal"
            autocomplete="off"
            hint="وزن أكبر منه يُسأل الكاشير عنه قبل الحفظ، تحسباً لخطأ في الكتابة (30 بدل 3.0)."
            ltr
        />

        <x-form.input
            name="values.max_cashier_purchase"
            :label="$key::MaxCashierPurchase->label()"
            inputmode="decimal"
            autocomplete="off"
            hint="شراء يومي أكبر منه يمر عبر من يدير المشتريات. صفر يوقف شراء الكاشير."
            ltr
        />

        <x-form.input
            name="values.default_payment_terms_days"
            :label="$key::DefaultPaymentTermsDays->label()"
            inputmode="numeric"
            autocomplete="off"
            hint="تُستحق فاتورة المؤسسة بعد هذه الأيام من التسليم، إلا مؤسسة لها مهلتها في شاشة العملاء. صفر: يوم التسليم."
            ltr
        />

        <x-form.input
            name="values.whatsapp_country_code"
            :label="$key::WhatsappCountryCode->label()"
            inputmode="numeric"
            autocomplete="off"
            hint="يُضاف لأرقام الجوال المحلية (059...) عند إرسال فاتورة على واتساب. الرقم المكتوب دولياً (+972...) يُستعمل كما هو."
            ltr
        />

        <div class="grid gap-5 sm:grid-cols-2">
            <x-form.select
                name="values.rounding_step"
                :label="$key::RoundingStep->label()"
                wire:model="values.rounding_step"
                hint="يُقرَّب إجمالي الفاتورة لأقرب قيمة من هذه."
            >
                @foreach ($roundingSteps as $step)
                    <option value="{{ $step }}">{{ $step }}</option>
                @endforeach
            </x-form.select>

            <x-form.select
                name="values.currency_display"
                :label="$key::CurrencyDisplay->label()"
                wire:model="values.currency_display"
                hint="الفاتورة المطبوعة تكتب «شيكل» دائماً."
            >
                @foreach ($currencyForms as $form)
                    <option value="{{ $form }}">{{ $form }}</option>
                @endforeach
            </x-form.select>
        </div>
    </section>

    <section class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 sm:p-5">
        <div>
            <h2 class="text-xl font-bold">حدود التنبيهات</h2>
            <p class="mt-1 text-sm text-ink-muted">ينبّهك النظام عند تجاوز هذه الحدود.</p>
        </div>

        <div class="grid gap-5 sm:grid-cols-2">
            <x-form.input name="values.min_flour_stock_kg" :label="$key::MinFlourStockKg->label()" inputmode="decimal" autocomplete="off" ltr />
            <x-form.input name="values.min_deposit_balance_kg" :label="$key::MinDepositBalanceKg->label()" inputmode="decimal" autocomplete="off" ltr />
            <x-form.input name="values.max_bread_count_difference_kg" :label="$key::MaxBreadCountDifferenceKg->label()" inputmode="decimal" autocomplete="off" ltr />
            <x-form.input
                name="values.stale_deposit_days"
                :label="$key::StaleDepositDays->label()"
                inputmode="numeric"
                autocomplete="off"
                hint="إيصال فعّال لم يُسحب منه طوال هذه المدة يظهر راكداً. لا ينتهي رصيده."
                ltr
            />
            <x-form.input
                name="values.max_batch_loss_percent"
                :label="$key::MaxBatchLossPercent->label()"
                inputmode="numeric"
                autocomplete="off"
                hint="دفعة يبتعد خبزها عن المتوقع أكثر من هذه النسبة يُسأل مسجّلها قبل الحفظ، تحسباً لخطأ في الكتابة (800 بدل 80)."
                ltr
            />
            <x-form.input
                name="values.shift_shortage_alert"
                :label="$key::ShiftShortageAlert->label()"
                inputmode="decimal"
                autocomplete="off"
                hint="وردية أُغلقت بعجز أكبر منه تظهر تنبيهاً. صفر ينبّه على كل عجز."
                ltr
            />
            <x-form.input
                name="values.cost_rise_alert_percent"
                :label="$key::CostRiseAlertPercent->label()"
                inputmode="numeric"
                autocomplete="off"
                hint="مقارنة آخر شهر كامل بالشهر الذي قبله."
                ltr
            />
        </div>
    </section>

    <x-form.actions>
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save, logo">حفظ الإعدادات</x-button>
    </x-form.actions>
</form>
