@extends('portal.layout')

@php
    $field = 'w-full px-4 py-3 rounded-xl border-slate-200 text-base focus:border-sky-500 focus:ring-sky-500/30';
@endphp

@section('content')
<div class="pt-8 text-center">
    <div class="w-14 h-14 mx-auto rounded-2xl bg-theme text-white grid place-items-center shadow-lg shadow-slate-200">
        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path></svg>
    </div>
    @if(app()->bound('portal.business'))<p class="mt-4 text-sm font-semibold text-theme uppercase tracking-wide">{{ app('portal.business')->name }}</p>@endif
    <h1 class="{{ app()->bound('portal.business') ? 'mt-1' : 'mt-4' }} text-2xl font-bold text-slate-800">Portal Pelanggan</h1>
    <p class="mt-1 text-sm text-slate-500">Cek tagihan internet dan cara pembayarannya.</p>
</div>

<div x-data="{ mode: @js(old('mode', 'password')) }" class="mt-8">
    {{-- Nomor HP + password --}}
    <form x-show="mode === 'password'" action="{{ route('portal.login') }}" method="POST" class="bg-white rounded-2xl border border-slate-100 p-5 shadow-sm space-y-4">
        @csrf
        <input type="hidden" name="mode" value="password">
        <div>
            <label for="phone" class="block text-sm font-semibold text-slate-700 mb-1.5">Nomor HP</label>
            <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="username" required value="{{ old('phone') }}" placeholder="08xxxxxxxxxx" class="{{ $field }}">
        </div>
        <div x-data="{ show: false }">
            <label for="password" class="block text-sm font-semibold text-slate-700 mb-1.5">Password</label>
            <div class="relative">
                <input id="password" name="password" :type="show ? 'text' : 'password'" autocomplete="current-password" required class="{{ $field }} pr-16">
                <button type="button" @click="show = !show" class="absolute inset-y-0 right-0 px-4 text-xs font-semibold text-slate-500" x-text="show ? 'Tutup' : 'Lihat'"></button>
            </div>
        </div>
        @if(old('mode', 'password') === 'password')
            @error('phone')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
        @endif
        <button class="w-full py-3 rounded-xl bg-theme text-white font-semibold hover:opacity-90">Masuk</button>
        <p class="text-center text-sm">
            <button type="button" @click="mode = 'otp'" class="font-semibold text-sky-700">Lupa password? Masuk dengan kode WhatsApp</button>
        </p>
    </form>

    {{-- Cadangan: kode OTP --}}
    <form x-show="mode === 'otp'" x-cloak action="{{ route('portal.otp') }}" method="POST" class="bg-white rounded-2xl border border-slate-100 p-5 shadow-sm">
        @csrf
        <input type="hidden" name="mode" value="otp">
        <label for="otp-phone" class="block text-sm font-semibold text-slate-700 mb-1.5">Nomor HP / WhatsApp terdaftar</label>
        <input id="otp-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" required value="{{ old('phone') }}" placeholder="08xxxxxxxxxx" class="{{ $field }}">
        @if(old('mode') === 'otp')
            @error('phone')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
        @endif
        <button class="mt-4 w-full py-3 rounded-xl bg-theme text-white font-semibold hover:opacity-90">Kirim kode masuk</button>
        <p class="mt-3 text-xs text-slate-400 text-center">Kode 6 angka dikirim ke WhatsApp atau Telegram Anda. Setelah masuk, Anda bisa membuat password baru.</p>
        <p class="mt-3 text-center text-sm"><button type="button" @click="mode = 'password'" class="font-semibold text-sky-700">← Masuk dengan password</button></p>
    </form>
</div>

<div class="mt-4 p-4 rounded-2xl bg-white border border-slate-100 text-sm text-slate-600">
    <p class="font-semibold text-slate-700">Punya tautan dari pesan tagihan?</p>
    <p class="text-xs text-slate-500 mt-1">Buka saja tautan itu, Anda langsung masuk tanpa password. Jangan bagikan tautan tersebut ke orang lain.</p>
</div>
@if(app()->bound('portal.business') && app('portal.business')->hasMixradius())
<a href="{{ route('portal.voucher') }}" class="mt-3 flex justify-between p-4 rounded-2xl bg-white border border-slate-100 text-sm font-semibold text-slate-700">Pakai voucher WiFi? Cek sisa voucher <span class="text-theme">→</span></a>
@endif
@endsection
