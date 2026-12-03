@extends('portal.layout')

@section('title', 'Masukkan kode')

@section('content')
<div class="pt-8 text-center">
    <h1 class="text-2xl font-bold text-slate-800">Masukkan kode</h1>
    <p class="mt-1 text-sm text-slate-500">Kode dikirim ke {{ substr($phone, 0, 4) . str_repeat('•', max(0, strlen($phone) - 7)) . substr($phone, -3) }}</p>
</div>

<form action="{{ route('portal.verify.submit') }}" method="POST" class="mt-8 bg-white rounded-2xl border border-slate-100 p-5 shadow-sm">
    @csrf
    <input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus placeholder="••••••"
           class="w-full px-4 py-3 rounded-xl border-slate-200 text-center text-2xl tracking-[0.5em] font-bold focus:border-sky-500 focus:ring-sky-500/30">
    @error('code')<p class="mt-2 text-sm text-rose-600 text-center">{{ $message }}</p>@enderror
    <button class="mt-4 w-full py-3 rounded-xl bg-theme text-white font-semibold hover:opacity-90">Masuk</button>
</form>
<p class="mt-4 text-center text-sm"><a href="{{ route('portal.index') }}" class="text-slate-500 hover:text-slate-700">← Ganti nomor / kirim ulang kode</a></p>
@endsection
