@extends('portal.layout', ['theme' => $business->theme_color ?: '#117e88'])

@section('title', $business->name)

@php
    $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
    $period = fn ($i) => \Carbon\Carbon::parse($i->period_date)->locale('id')->translatedFormat('F Y');
    $total = $unpaid->sum('amount');
    $service = $customer->displayStatus();
    $isolated = $service === 'isolated';
    [$svcLabel, $svcDot, $svcText, $svcNote] = [
        'active' => ['Aktif', 'bg-emerald-500', 'text-emerald-700', 'Internet berjalan normal.'],
        'isolated' => ['Terisolir', 'bg-rose-500', 'text-rose-700', 'Layanan dihentikan sementara karena tagihan belum dibayar. Lunasi tagihan agar aktif kembali.'],
        'inactive' => ['Nonaktif', 'bg-slate-400', 'text-slate-600', 'Layanan sudah tidak aktif. Hubungi kami bila ingin berlangganan lagi.'],
    ][$service];
    $waText = fn ($i) => 'Halo ' . $business->name . ', saya ' . $customer->name . ($customer->customer_id ? " (ID {$customer->customer_id})" : '')
        . ' ingin konfirmasi pembayaran tagihan ' . $i->invoice_number . ' sebesar ' . $rp($i->amount) . '.';
@endphp

@section('content')
{{-- Kepala --}}
<div class="flex items-start justify-between gap-3">
    <div class="min-w-0">
        <p class="text-xs font-semibold text-theme uppercase tracking-wide truncate">{{ $business->name }}</p>
        <h1 class="text-xl font-bold text-slate-800 truncate">{{ $customer->name }}</h1>
        <p class="text-xs text-slate-500">
            @if($customer->customer_id)ID {{ $customer->customer_id }} · @endif{{ $customer->product_name ?: 'Paket internet' }}
            @if($customer->package_fee) · {{ $rp($customer->package_fee) }}/bln @endif
        </p>
    </div>
    <form action="{{ route('portal.logout') }}" method="POST">
        @csrf
        <button class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-slate-500 hover:text-rose-600">Keluar</button>
    </form>
</div>

@if($accounts->count() > 1)
<div class="mt-3 flex gap-2 overflow-x-auto pb-1">
    @foreach($accounts as $acc)
    <form action="{{ route('portal.switch', $acc->id) }}" method="POST" class="shrink-0">
        @csrf
        <button class="px-3 py-1.5 rounded-full text-xs font-semibold border {{ $acc->id === $customer->id ? 'bg-theme text-white border-theme' : 'bg-white text-slate-600 border-slate-200' }}">
            {{ $acc->name }} · {{ $acc->business->name ?? '' }}
        </button>
    </form>
    @endforeach
</div>
@endif

{{-- Status layanan --}}
<div class="mt-5 bg-white rounded-2xl border border-slate-100 p-4 flex items-start gap-3">
    <span class="relative mt-1.5 flex h-3 w-3 shrink-0">
        @if($service === 'active')<span class="absolute inline-flex h-full w-full rounded-full {{ $svcDot }} opacity-60 animate-ping"></span>@endif
        <span class="relative inline-flex h-3 w-3 rounded-full {{ $svcDot }}"></span>
    </span>
    <div class="min-w-0">
        <p class="text-xs text-slate-400">Status layanan</p>
        <p class="font-bold {{ $svcText }}">{{ $svcLabel }}</p>
        <p class="text-xs text-slate-500 mt-0.5">{{ $svcNote }}</p>
    </div>
</div>

{{-- Ringkasan --}}
<div class="mt-3rounded-2xl p-5 text-white shadow-lg shadow-slate-200 {{ $total > 0 ? 'bg-theme' : 'bg-emerald-600' }}">
    @if($total > 0)
        <p class="text-sm opacity-90">Total tagihan belum dibayar</p>
        <p class="text-3xl font-bold mt-1">{{ $rp($total) }}</p>
        <p class="text-xs opacity-90 mt-1">{{ $unpaid->count() }} tagihan</p>
    @else
        <p class="text-sm opacity-90">Status tagihan</p>
        <p class="text-2xl font-bold mt-1">Semua sudah lunas ✓</p>
        <p class="text-xs opacity-90 mt-1">Terima kasih sudah membayar tepat waktu.</p>
    @endif
</div>

{{-- Tagihan belum dibayar --}}
@if($unpaid->isNotEmpty())
<h2 class="mt-6 mb-2 text-sm font-bold text-slate-500 uppercase tracking-wide">Tagihan belum dibayar</h2>
<div class="space-y-3">
    @foreach($unpaid as $inv)
    @php $due = $dueDate($inv); $late = $due->isPast() && !$due->isToday(); @endphp
    <div class="bg-white rounded-2xl border {{ $late ? 'border-rose-200' : 'border-slate-100' }} p-4" x-data="{ open: false }">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="font-semibold text-slate-800">{{ $period($inv) }}</p>
                <p class="text-xs text-slate-400">{{ $inv->invoice_number }}</p>
            </div>
            <p class="text-lg font-bold text-slate-800 whitespace-nowrap">{{ $rp($inv->amount) }}</p>
        </div>
        <div class="mt-2 flex items-center justify-between gap-2 text-xs">
            <span class="px-2 py-0.5 rounded-md font-semibold {{ $late ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-700' }}">
                {{ $late ? 'Lewat jatuh tempo' : 'Jatuh tempo' }} {{ $due->locale('id')->translatedFormat('d M Y') }}
            </span>
            <span class="flex items-center gap-3">
                <a href="{{ route('portal.invoice', $inv->id) }}" class="font-semibold text-slate-500 hover:text-theme">Cetak</a>
                <button type="button" @click="open = !open" class="font-semibold text-theme" x-text="open ? 'Tutup rincian' : 'Rincian'"></button>
            </span>
        </div>
        <div x-show="open" x-cloak class="mt-3 pt-3 border-t border-slate-100 space-y-1 text-sm">
            @foreach($inv->lines() as $line)
            <div class="flex justify-between gap-3"><span class="text-slate-600">{{ $line['label'] }}</span><span class="text-slate-800 whitespace-nowrap">{{ $rp($line['amount']) }}</span></div>
            @endforeach
        </div>
        @if($contact)
        <a href="https://wa.me/{{ $contact }}?text={{ rawurlencode($waText($inv)) }}" target="_blank" rel="noopener"
           class="mt-3 block text-center py-2 rounded-xl border border-emerald-200 text-emerald-700 text-sm font-semibold hover:bg-emerald-50">Konfirmasi pembayaran via WhatsApp</a>
        @endif
    </div>
    @endforeach
</div>
@endif

{{-- Cara pembayaran --}}
<h2 class="mt-6 mb-2 text-sm font-bold text-slate-500 uppercase tracking-wide">Cara pembayaran</h2>
<div class="bg-white rounded-2xl border border-slate-100 p-4">
    <p class="text-sm text-slate-700 whitespace-pre-line">{{ \App\Services\Notify\Channels::stripFormatting($paymentInfo) }}</p>
    <p class="mt-3 text-xs text-slate-400">Cantumkan nama atau ID pelanggan saat transfer. Status tagihan diperbarui setelah pembayaran dicatat petugas.</p>
    @if($contact)
    <a href="https://wa.me/{{ $contact }}" target="_blank" rel="noopener" class="mt-3 inline-flex items-center gap-1.5 text-sm font-semibold text-emerald-700">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"></path></svg>
        Hubungi {{ $business->name }}
    </a>
    @endif
</div>

{{-- Riwayat --}}
<h2 class="mt-6 mb-2 text-sm font-bold text-slate-500 uppercase tracking-wide">Riwayat pembayaran</h2>
<div class="bg-white rounded-2xl border border-slate-100 divide-y divide-slate-50">
    @forelse($paid as $inv)
    <div class="px-4 py-3 flex items-center justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm font-semibold text-slate-700">{{ $period($inv) }}</p>
            <p class="text-xs text-slate-400">{{ $inv->invoice_number }} · dibayar {{ $inv->updated_at->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y') }}</p>
        </div>
        <div class="text-right">
            <p class="text-sm font-semibold text-slate-700 whitespace-nowrap">{{ $rp($inv->amount) }}</p>
            <span class="text-[11px] font-semibold text-emerald-700">LUNAS</span>
            <a href="{{ route('portal.invoice', $inv->id) }}" class="ml-2 text-[11px] font-semibold text-theme hover:underline">Bukti</a>
        </div>
    </div>
    @empty
    <p class="px-4 py-6 text-center text-sm text-slate-400">Belum ada pembayaran.</p>
    @endforelse
</div>

{{-- Password portal --}}
<div class="mt-6 bg-white rounded-2xl border border-slate-100 p-4" x-data="{ open: @js($errors->has('password')) }">
    <div class="flex items-center justify-between gap-3">
        <div>
            <p class="text-sm font-semibold text-slate-700">Password portal</p>
            <p class="text-xs text-slate-400">{{ $customer->portal_password ? 'Masuk berikutnya dengan nomor HP ' . ($customer->phone ?: '') . ' + password.' : 'Belum ada password. Buat supaya bisa masuk dengan nomor HP.' }}</p>
        </div>
        <button type="button" @click="open = !open" class="shrink-0 text-sm font-semibold text-theme" x-text="open ? 'Tutup' : @js($customer->portal_password ? 'Ganti' : 'Buat')"></button>
    </div>
    <form x-show="open" x-cloak action="{{ route('portal.password') }}" method="POST" class="mt-3 space-y-2">
        @csrf @method('PUT')
        <input type="password" name="password" autocomplete="new-password" required minlength="6" placeholder="Password baru (min. 6 karakter)" class="w-full px-3 py-2.5 rounded-xl border-slate-200 text-sm">
        <input type="password" name="password_confirmation" autocomplete="new-password" required placeholder="Ulangi password baru" class="w-full px-3 py-2.5 rounded-xl border-slate-200 text-sm">
        @error('password')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
        <button class="w-full py-2.5 rounded-xl bg-theme text-white text-sm font-semibold">Simpan password</button>
    </form>
</div>
@endsection
