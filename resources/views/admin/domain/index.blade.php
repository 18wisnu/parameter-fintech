@extends('layouts.admin')

@php
    $input = 'w-full px-3 py-2.5 rounded-xl border-slate-200 text-sm focus:border-sky-500 focus:ring-sky-500/30';
    $status = $business->domain_status;
    $badge = [
        'pending' => ['Menunggu DNS', 'bg-amber-50 text-amber-700'],
        'provisioning' => ['Sedang dipasang…', 'bg-sky-50 text-sky-700'],
        'active' => ['Aktif', 'bg-emerald-50 text-emerald-700'],
        'failed' => ['Gagal dipasang', 'bg-rose-50 text-rose-700'],
    ][$status] ?? null;
    $sub = $business->custom_domain ? explode('.', $business->custom_domain)[0] : 'tagihan';
@endphp

@section('content')
@include('partials.flash')
@if($status === 'provisioning')<meta http-equiv="refresh" content="10">@endif

<div class="mb-5">
    <h2 class="text-2xl font-bold text-slate-800">Domain Portal</h2>
    <p class="text-sm text-slate-500">Pakai domain sendiri untuk Portal Pelanggan, mis. <b>tagihan.namausaha.com</b>. Pelanggan cek tagihan di alamat itu, dan tautan di pesan WhatsApp/Telegram ikut memakai domain Anda.</p>
</div>

@if($errors->any())
    <div class="mb-5 p-4 bg-rose-50 border border-rose-100 text-rose-800 rounded-xl text-sm">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

@if(!$allowed)
    <div class="bg-white rounded-2xl border border-slate-100 p-6 max-w-2xl">
        <p class="font-semibold text-slate-800">Paket Anda belum termasuk domain sendiri.</p>
        <p class="text-sm text-slate-500 mt-1">Paket saat ini: <b>{{ $business->plan->name ?? 'Masa coba' }}</b>. Pilih paket yang menyertakan fitur domain sendiri di menu Langganan NetBill.</p>
        <a href="{{ route('subscription.index') }}" class="inline-block mt-4 px-4 py-2 rounded-xl bg-sky-600 text-white text-sm font-semibold">Lihat paket</a>
        @if($business->custom_domain)
            <p class="text-xs text-slate-400 mt-4">Domain {{ $business->custom_domain }} tersimpan tetapi tidak aktif selama paket tidak mendukung.</p>
        @endif
    </div>
@elseif(!$business->custom_domain)
    <form action="{{ route('admin.domain.store') }}" method="POST" class="bg-white rounded-2xl border border-slate-100 p-6 max-w-2xl">
        @csrf
        <label class="block text-sm font-semibold text-slate-700 mb-1.5">Domain atau subdomain</label>
        <input name="domain" required value="{{ old('domain') }}" placeholder="tagihan.namausaha.com" class="{{ $input }}">
        <p class="text-xs text-slate-400 mt-1.5">Disarankan subdomain (mis. <code>tagihan.</code> atau <code>portal.</code>) supaya website utama Anda tidak terganggu.</p>
        <button class="mt-4 px-5 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan domain</button>
    </form>
@else
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <div class="lg:col-span-2 space-y-4">
            {{-- Status --}}
            <div class="bg-white rounded-2xl border border-slate-100 p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="text-xs text-slate-400">Domain</p>
                        <p class="text-lg font-bold text-slate-800 break-all">{{ $business->custom_domain }}</p>
                    </div>
                    @if($badge)<span class="px-2.5 py-1 rounded-lg text-xs font-semibold {{ $badge[1] }}">{{ $badge[0] }}</span>@endif
                </div>

                @if($status === 'active')
                    <p class="mt-3 text-sm text-slate-600">Portal Pelanggan aktif di
                        <a href="https://{{ $business->custom_domain }}/portal" target="_blank" rel="noopener" class="font-semibold text-sky-700 hover:underline">https://{{ $business->custom_domain }}</a>.
                        Tautan pribadi di pesan tagihan sekarang memakai domain ini.</p>
                @elseif($status === 'provisioning')
                    <p class="mt-3 text-sm text-slate-600">Domain & sertifikat HTTPS sedang dipasang. Halaman ini memperbarui sendiri.</p>
                @else
                    @if($business->domain_error)<p class="mt-3 text-sm text-rose-700">{{ $business->domain_error }}</p>@endif
                    <p class="mt-2 text-sm {{ $dnsOk ? 'text-emerald-700' : 'text-slate-500' }}">
                        Cek DNS saat ini: <b>{{ $dnsOk ? 'sudah mengarah ke server NetBill ✓' : 'belum mengarah' }}</b>
                    </p>
                    <form action="{{ route('admin.domain.check') }}" method="POST" class="mt-4">
                        @csrf
                        <button class="px-5 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Cek & aktifkan</button>
                    </form>
                    @unless($automatic)
                        <p class="mt-3 text-xs text-amber-700">Pemasangan otomatis belum dikonfigurasi oleh pengelola NetBill.</p>
                    @endunless
                @endif

                @if($status !== 'provisioning')
                <form action="{{ route('admin.domain.destroy') }}" method="POST" class="mt-4 pt-4 border-t border-slate-100" onsubmit="return confirm('Lepas domain {{ $business->custom_domain }}? Tautan portal kembali ke alamat NetBill.')">
                    @csrf @method('DELETE')
                    <button class="text-sm font-semibold text-rose-600 hover:underline">{{ $status === 'active' ? 'Lepas domain' : 'Ganti / hapus domain' }}</button>
                </form>
                @endif
            </div>
        </div>

        {{-- Petunjuk DNS --}}
        <div class="bg-white rounded-2xl border border-slate-100 p-5 text-sm">
            <h3 class="font-bold text-slate-800">Pengaturan DNS</h3>
            <p class="text-xs text-slate-500 mt-1">Di panel domain Anda (Cloudflare, Niagahoster, Rumahweb, dll.), tambahkan <b>salah satu</b>:</p>
            <div class="mt-3 space-y-3">
                @if($targets['ip'])
                <div class="rounded-xl bg-slate-50 p-3 font-mono text-xs space-y-0.5">
                    <div><span class="text-slate-400">Tipe:</span> A</div>
                    <div><span class="text-slate-400">Nama:</span> {{ $sub }}</div>
                    <div><span class="text-slate-400">Nilai:</span> {{ $targets['ip'] }}</div>
                </div>
                @endif
                <div class="rounded-xl bg-slate-50 p-3 font-mono text-xs space-y-0.5">
                    <div><span class="text-slate-400">Tipe:</span> CNAME</div>
                    <div><span class="text-slate-400">Nama:</span> {{ $sub }}</div>
                    <div><span class="text-slate-400">Nilai:</span> {{ $targets['cname'] }}</div>
                </div>
            </div>
            <p class="text-xs text-slate-500 mt-3">Pakai Cloudflare? Set ke <b>DNS only</b> (awan abu-abu) supaya sertifikat HTTPS bisa diterbitkan.</p>
            <p class="text-xs text-slate-500 mt-2">Perubahan DNS biasanya aktif dalam beberapa menit, kadang sampai beberapa jam.</p>
        </div>
    </div>
@endif
@endsection
