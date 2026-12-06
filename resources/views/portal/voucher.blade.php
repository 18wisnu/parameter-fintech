@extends('portal.layout')
@section('title', 'Cek Voucher')

@section('content')
<div class="pt-4 text-center mb-6">
    <p class="text-sm font-semibold text-theme uppercase tracking-wide">{{ $business->name }}</p>
    <h1 class="mt-1 text-2xl font-bold text-slate-800">Cek Voucher WiFi</h1>
    <p class="mt-1 text-sm text-slate-500">Lihat sisa waktu dan pemakaian voucher Anda.</p>
</div>

<form method="GET" action="{{ $action }}" class="flex gap-2 mb-5">
    <input type="text" name="code" value="{{ $code }}" required maxlength="64" placeholder="Kode voucher" aria-label="Kode voucher"
           autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"
           class="flex-1 min-w-0 px-4 py-3 rounded-2xl border-slate-200 font-mono text-base">
    <button class="px-5 rounded-2xl bg-theme text-white text-sm font-bold">Cek</button>
</form>

@if($message)
    <div class="px-4 py-3 rounded-2xl bg-rose-50 text-rose-700 text-sm">{{ $message }}</div>
@endif

@if($voucher)
    @include('mobile.vouchers._result', ['public' => true])
    <p class="text-xs text-slate-400 text-center mt-4">Data diperbarui sekitar satu menit sekali. Jangan bagikan kode voucher Anda ke orang lain.</p>
@endif

@if($contact)
    <a href="https://wa.me/{{ $contact }}" target="_blank" rel="noopener" class="block text-center mt-4 py-3 rounded-2xl bg-white border border-slate-200 text-sm font-semibold text-emerald-700">Butuh bantuan? Hubungi {{ $business->name }}</a>
@endif
@endsection
