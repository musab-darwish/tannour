@php
    use App\Support\Money;
    use App\Support\Numbers;

    // The printed invoice always says "شيكل": some thermal printers cannot print ₪.
    $amount = fn (string $value): string => Money::format($value).' شيكل';
    $payment = $invoice->payments->first();
    $isInstitution = $invoice->type === \App\Enums\InvoiceType::Institution;
    $deposit = $invoice->flourDeposit;
@endphp
<x-receipt :title="'فاتورة '.$invoice->number" :bakery="$invoice->issuer" :has-logo="$hasLogo">
    <x-slot:before>
        @if ($copyNumber > 0)
            <p class="copy">نسخة رقم {{ $copyNumber }}، وليست فاتورة جديدة</p>
        @endif

        @if ($invoice->isCancelled())
            <p class="copy">ملغاة</p>
        @endif
    </x-slot:before>

    <div class="row"><span>فاتورة رقم</span><span style="font-weight: 700">{{ $invoice->number }}</span></div>
    <div class="row"><span>التاريخ</span><span class="ltr">{{ $invoice->issued_at->format('Y-m-d H:i') }}</span></div>
    @if ($invoice->paper_reference !== null)
        <div class="row"><span>من الدفتر</span><span>الورقة {{ $invoice->paper_reference }}</span></div>
    @endif
    <div class="row"><span>الكاشير</span><span>{{ $invoice->issuedBy->name }}</span></div>
    @if ($invoice->customer)
        <div class="row"><span>الزبون</span><span>{{ $invoice->customer->name }}</span></div>
    @endif
    @if ($invoice->order_id)
        {{-- An institution's delivery: its order, and when it is to be paid. --}}
        <div class="row"><span>الطلب</span><span class="ltr">#{{ $invoice->order_id }}</span></div>
        <div class="row"><span>تستحق في</span><span class="ltr">{{ $invoice->due_date?->format('Y-m-d') }}</span></div>
    @endif

    <hr>

    @foreach ($invoice->items as $item)
        <div>
            <p style="font-weight: 700">{{ $item->description }}</p>
            <div class="row">
                <span>
                    <span class="ltr">{{ Numbers::trimDecimal($item->quantity) }}</span> {{ $item->unit->symbol() }}
                    × {{ Money::format($item->unit_price) }}
                </span>
                <span>{{ $amount($item->total) }}</span>
            </div>
        </div>
    @endforeach

    <hr>

    @if (bccomp($invoice->discount, '0', 2) !== 0 || bccomp($invoice->rounding, '0', 2) !== 0)
        <div class="row"><span>المجموع</span><span>{{ $amount($invoice->subtotal) }}</span></div>
    @endif
    @if (bccomp($invoice->discount, '0', 2) !== 0)
        <div class="row"><span>الخصم</span><span>− {{ $amount($invoice->discount) }}</span></div>
    @endif
    @if (bccomp($invoice->rounding, '0', 2) !== 0)
        <div class="row"><span>التقريب</span><span class="ltr">{{ Money::format($invoice->rounding) }}</span></div>
    @endif

    <div class="row total"><span>الإجمالي</span><span>{{ $amount($invoice->total) }}</span></div>

    {{--
        An institution's invoice reprinted after paying some or all of it: each
        payment that arrived (a transfer still waiting is not one yet), what was
        paid by then, and what is left.
    --}}
    @if ($isInstitution && ! $invoice->isCancelled() && bccomp($invoice->paid, '0', 2) > 0)
        <hr>
        <p style="font-weight: 700">الدفعات حتى الطباعة</p>
        @foreach ($invoice->payments->where('status', \App\Enums\PaymentStatus::Confirmed) as $paidBy)
            <div class="row">
                <span>{{ $paidBy->methodLabel() }}@if ($paidBy->reference) <span class="ltr">{{ $paidBy->reference }}</span>@endif</span>
                <span class="amount">{{ $amount($paidBy->pivot->amount) }}</span>
            </div>
        @endforeach
        @if (bccomp($invoice->balance(), '0', 2) > 0)
            <div class="row"><span>المدفوع حتى الطباعة</span><span>{{ $amount($invoice->paid) }}</span></div>
            <div class="row" style="font-weight: 700"><span>المتبقي</span><span>{{ $amount($invoice->balance()) }}</span></div>
        @else
            <p style="font-weight: 700">مدفوعة بالكامل.</p>
        @endif
    @endif

    {{-- Paid at the counter: how. An institution's payments are listed above, each one. --}}
    @if ($payment && ! $isInstitution)
        <hr>
        <div class="row"><span>الدفع</span><span>{{ $payment->methodLabel() }}</span></div>
        @if ($payment->reference)
            <div class="row"><span>رقم الحوالة</span><span class="ltr">{{ $payment->reference }}</span></div>
        @endif
    @endif

    {{-- An institution's invoice: where to pay, as the accounts were when it was issued. --}}
    @if ($invoice->accountsToPayInto() !== [])
        <hr>
        <p style="font-weight: 700">للدفع بالتحويل</p>
        @foreach ($invoice->accountsToPayInto() as $account)
            <div>
                <div class="row"><span>{{ $account['name'] }}</span><span class="ltr" style="font-weight: 700">{{ $account['number'] }}</span></div>
                @if ($account['holder'])
                    <p>باسم {{ $account['holder'] }}</p>
                @endif
            </div>
        @endforeach
        <p>اكتب رقم الفاتورة {{ $invoice->number }} في ملاحظة التحويل.</p>
    @endif

    {{-- The flour service: the receipt the customer comes back with, and the bread owed. --}}
    @if ($deposit)
        <hr>
        <div class="row total"><span>إيصال الطحين</span><span>{{ $deposit->receipt_number }}</span></div>
        <div class="row"><span>الطحين</span><span><span class="ltr">{{ Numbers::trimDecimal($deposit->flour_kg) }}</span> كغ</span></div>
        @if ($deposit->status === \App\Enums\FlourDepositStatus::Cancelled)
            {{-- No balance left to draw: a reprint must not read as one. --}}
            <p style="font-weight: 700">الإيصال ملغى: رُدّت الأجرة وأُعيد الطحين، ولا رصيد خبز له.</p>
        @else
            <div class="row"><span>رصيد الخبز المستحق</span><span><span class="ltr">{{ Numbers::trimDecimal($deposit->bread_kg_entitled) }}</span> كغ</span></div>
            <div class="row" style="font-weight: 700"><span>المتبقي عند الطباعة</span><span><span class="ltr">{{ Numbers::trimDecimal($deposit->bread_kg_remaining) }}</span> كغ</span></div>
            <p>احتفظ بالإيصال: تسحب به خبزك على دفعات.</p>
        @endif
    @endif

    {{--
        Signed by whoever took an institution's bread, so a delivery denied
        later has a name and a signature behind it. The name is printed when
        it was typed at the delivery; otherwise it is written here by hand.
    --}}
    @if ($isInstitution && ! $invoice->isCancelled())
        <hr>
        <p style="font-weight: 700">استلام الخبز</p>
        <div class="row" style="align-items: flex-end; margin-top: 2mm">
            <span>الاسم</span>
            @if ($invoice->recipient_name !== null)
                <span style="font-weight: 700">{{ $invoice->recipient_name }}</span>
            @else
                <span style="flex: 1; min-height: 7mm; border-bottom: 1px solid #000"></span>
            @endif
        </div>
        <div class="row" style="align-items: flex-end; margin-top: 2mm">
            <span>التوقيع</span>
            <span style="flex: 1; min-height: 10mm; border-bottom: 1px solid #000"></span>
        </div>
    @endif
</x-receipt>
