@extends('layouts.mobile')

@section('content')
<div class="flex items-center justify-between mb-5 px-1">
    <div>
        <h3 class="font-bold text-slate-800 text-xl tracking-tight">Cek Voucher</h3>
        <p class="text-xs text-slate-400 mt-0.5">Pemakaian, sisa waktu & sesi voucher hotspot</p>
    </div>
    <a href="{{ route('mobile.home') }}" class="text-xs font-bold text-sky-600">Kembali</a>
</div>

<form method="GET" action="{{ route('mobile.vouchers.check') }}" class="flex gap-2 mb-5">
    <input type="text" name="code" value="{{ $code }}" required maxlength="64" placeholder="Ketik kode voucher" aria-label="Kode voucher"
           autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" @if(!$voucher) autofocus @endif
           class="flex-1 min-w-0 px-4 py-3 rounded-2xl border-slate-200 font-mono text-base">
    <button class="px-5 rounded-2xl bg-theme text-white text-sm font-bold">Cek</button>
</form>

@if($message)
    <div class="px-4 py-3 rounded-2xl bg-rose-50 text-rose-700 text-sm">{{ $message }}</div>
@endif

@if($voucher)
    @include('mobile.vouchers._result', ['public' => false])
    <a href="{{ route('mobile.vouchers.check', ['code' => $code]) }}" class="block text-center mt-4 py-3 rounded-2xl bg-slate-100 text-slate-700 text-sm font-bold">Muat ulang</a>
@endif
@endsection
