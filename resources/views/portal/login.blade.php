@extends('portal.layout')

@section('content')
<div class="pt-8 text-center">
    <div class="w-14 h-14 mx-auto rounded-2xl bg-theme text-white grid place-items-center shadow-lg shadow-slate-200">
        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path></svg>
    </div>
    <h1 class="mt-4 text-2xl font-bold text-slate-800">Portal Pelanggan</h1>
    <p class="mt-1 text-sm text-slate-500">Cek tagihan internet dan cara pembayarannya.</p>
</div>

<form action="{{ route('portal.otp') }}" method="POST" class="mt-8 bg-white rounded-2xl border border-slate-100 p-5 shadow-sm">
    @csrf
    <label for="phone" class="block text-sm font-semibold text-slate-700 mb-1.5">Nomor HP / WhatsApp terdaftar</label>
    <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" required autofocus value="{{ old('phone') }}" placeholder="08xxxxxxxxxx"
           class="w-full px-4 py-3 rounded-xl border-slate-200 text-base focus:border-sky-500 focus:ring-sky-500/30">
    @error('phone')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
    <button class="mt-4 w-full py-3 rounded-xl bg-theme text-white font-semibold hover:opacity-90">Kirim kode masuk</button>
    <p class="mt-3 text-xs text-slate-400 text-center">Kode 6 angka dikirim ke WhatsApp atau Telegram Anda.</p>
</form>

<div class="mt-4 p-4 rounded-2xl bg-white border border-slate-100 text-sm text-slate-600">
    <p class="font-semibold text-slate-700">Punya tautan dari pesan tagihan?</p>
    <p class="text-xs text-slate-500 mt-1">Buka saja tautan itu, Anda langsung masuk tanpa kode. Jangan bagikan tautan tersebut ke orang lain.</p>
</div>
@endsection
