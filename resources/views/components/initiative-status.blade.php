@props(['initiative'])

@if ($initiative->hasEnded())
    <x-badge>انتهت</x-badge>
@elseif ($initiative->hasStarted())
    <x-badge tone="success">جارية</x-badge>
@else
    <x-badge>لم تبدأ</x-badge>
@endif
