@props([
    'amount',
])

{{--
    The only way amounts are shown: <x-money :amount="$invoice->total" />

    The number sits in its own left-to-right island so a minus sign stays
    in front of it; in the Arabic line the currency follows it (to its
    left on screen). The ₪ sign comes from the fallback fonts, which have it.
    The symbol becomes a setting (₪ / شيكل / ش) with the general settings.
--}}
<span {{ $attributes->class('whitespace-nowrap') }}>
    <span dir="ltr" class="tabular-nums">{{ \App\Support\Money::format($amount) }}</span>
    <span>₪</span>
</span>
