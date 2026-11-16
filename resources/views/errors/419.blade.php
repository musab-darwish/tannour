@extends('errors.layout')

@section('code', '419')
@section('title', 'انتهت صلاحية الصفحة')
@section('message', 'بقيت الصفحة مفتوحة طويلاً دون استخدام، فانتهت جلستها حمايةً لك، ولم يُحفظ ما أرسلته. ارجع إليها وأعد المحاولة.')

@section('actions')
    @php
        // The page before comes from the browser's Referer: only ever link back inside this site.
        $home = url('/');
        $back = url()->previous($home);
        $back = $back === $home || str_starts_with($back, $home.'/') ? $back : $home;
    @endphp
    <a href="{{ $back }}" class="inline-flex items-center justify-center rounded-md bg-crust px-5 py-3 font-medium text-white transition-colors duration-150 hover:bg-crust-hover">العودة إلى الصفحة</a>
    <a href="{{ url('/') }}" class="inline-flex items-center justify-center rounded-md border border-line bg-surface px-5 py-3 font-medium text-ink transition-colors duration-150 hover:bg-wheat-soft">الصفحة الرئيسية</a>
@endsection
