{{-- Any other server error (502, 504...): Laravel falls back to this view. --}}
@extends('errors.layout')

@section('code', (string) $exception->getStatusCode())
@section('title', 'حدث خطأ في الخادم')
@section('message', 'لم يُحفظ شيء ناقص: كل عملية تُحفظ كاملة أو لا تُحفظ. أعد المحاولة بعد قليل.')
