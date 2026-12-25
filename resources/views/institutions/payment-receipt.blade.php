@php
    use App\Support\Money;

    // Printed receipts always say "شيكل": some thermal printers cannot print ₪.
    $amount = fn (string $value): string => Money::format($value).' شيكل';
@endphp
<x-receipt :title="'إيصال قبض — دفعة '.$payment->id" :bakery="$bakery" :has-logo="$hasLogo">
    <p style="text-align: center; font-weight: 700; font-size: 15px">إيصال قبض</p>

    <hr>

    <div class="row"><span>رقم الدفعة</span><span style="font-weight: 700">{{ $payment->id }}</span></div>
    <div class="row"><span>التاريخ</span><span class="ltr">{{ $payment->received_at->format('Y-m-d H:i') }}</span></div>
    <div class="row"><span>من</span><span>{{ $payment->customer?->name }}</span></div>
    <div class="row"><span>استلمها</span><span>{{ $payment->receivedBy->name }}</span></div>

    <hr>

    <div class="row total"><span>المبلغ</span><span>{{ $amount($payment->amount) }}</span></div>
    <div class="row"><span>الدفع</span><span>{{ $payment->methodLabel() }}</span></div>
    @if ($payment->reference)
        <div class="row"><span>رقم الحوالة</span><span class="ltr">{{ $payment->reference }}</span></div>
    @endif

    {{-- What it paid, as it stands when printed: credit left from it may pay a later invoice. --}}
    @if ($payment->allocations->isNotEmpty() || bccomp($credit, '0', 2) > 0 || bccomp($refunded, '0', 2) > 0)
        <hr>
        <p style="font-weight: 700">سُدّد بها</p>
        @foreach ($payment->allocations as $allocation)
            <div class="row"><span>فاتورة {{ $allocation->invoice->number }}</span><span>{{ $amount($allocation->amount) }}</span></div>
        @endforeach
        @if (bccomp($credit, '0', 2) > 0)
            <div class="row">
                <span>{{ $payment->order_id !== null && $payment->order?->invoice_id === null ? 'مقدماً لطلب #'.$payment->order_id : 'رصيد دائن لها' }}</span>
                <span>{{ $amount($credit) }}</span>
            </div>
        @endif
        @if (bccomp($refunded, '0', 2) > 0)
            <div class="row"><span>رُدّ لها منها</span><span>{{ $amount($refunded) }}</span></div>
        @endif
        @if (bccomp($credit, '0', 2) > 0)
            <p>كما هي عند الطباعة: الرصيد الدائن يُسدَّد به ما يأتي من فواتير.</p>
        @endif
    @endif

    <hr>
    <p>احتفظوا بهذا الإيصال: يثبت الدفع.</p>
</x-receipt>
