{{-- Any other client error (405, 413...): Laravel falls back to this view. --}}
@extends('errors.layout')

@section('code', (string) $exception->getStatusCode())
@section('title', 'تعذّر تنفيذ الطلب')
@section('message', 'ابدأ من الصفحة الرئيسية وأعد المحاولة.')
