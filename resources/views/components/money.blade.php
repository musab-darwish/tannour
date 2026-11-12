@props([
    'amount',
])

{{--
    The only way amounts are shown: <x-money :amount="$invoice->total" />

    The number sits in its own left-to-right island so a minus sign stays
    in front of it; in the Arabic line the currency follows it (to its
    left on screen). The currency form is a setting (₪ / شيكل / ش); the ₪ sign
    comes from the fallback fonts, which have it.
--}}
{{-- On one line, and no newline at the end of this file: either would leave a space before a following "." or ")". --}}
<span {{ $attributes->class('whitespace-nowrap') }}><span dir="ltr" class="tabular-nums">{{ \App\Support\Money::format($amount) }}</span> <span>{{ \App\Support\Money::symbol() }}</span></span>