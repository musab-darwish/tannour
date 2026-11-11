@php
    use App\Support\Numbers;

    $deposit = $withdrawal->deposit;
@endphp
<x-receipt :title="'سحب خبز — إيصال '.$deposit->receipt_number" :bakery="$bakery" :has-logo="$hasLogo">
    <x-slot:before>
        @if ($withdrawal->reversal)
            <p class="copy">صُحّح هذا السحب: أُعيد {{ Numbers::trimDecimal($withdrawal->reversal->bread_kg) }} كغ</p>
        @endif
    </x-slot:before>

    <p style="text-align: center; font-weight: 700; font-size: 15px">قسيمة سحب خبز</p>

    <hr>

    <div class="row"><span>إيصال الطحين</span><span style="font-weight: 700">{{ $deposit->receipt_number }}</span></div>
    <div class="row"><span>الزبون</span><span>{{ $deposit->customer->name }}</span></div>
    <div class="row"><span>التاريخ</span><span class="ltr">{{ $withdrawal->created_at->format('Y-m-d H:i') }}</span></div>
    <div class="row"><span>سلّمه</span><span>{{ $withdrawal->user->name }}</span></div>

    <hr>

    <div class="row total"><span>المسحوب</span><span><span class="ltr">{{ Numbers::trimDecimal($withdrawal->bread_kg) }}</span> كغ</span></div>
    @if ($withdrawal->remaining_after !== null)
        <div class="row" style="font-weight: 700">
            <span>المتبقي بعده</span>
            <span><span class="ltr">{{ Numbers::trimDecimal($withdrawal->remaining_after) }}</span> كغ</span>
        </div>
        @if (bccomp($withdrawal->remaining_after, '0', 3) === 0)
            <p>انتهى الرصيد، وأُغلق الإيصال.</p>
        @endif
    @endif
</x-receipt>
