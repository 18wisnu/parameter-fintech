@extends('layouts.mobile')

@section('content')
@php
    use App\Services\Mixradius\VoucherUsage as VU;
    $date = fn ($d) => $d ? $d->locale('id')->translatedFormat('d M Y H:i') : '—';
@endphp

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
    @php
        $product = $voucher['product'] ?? [];
        $status = $voucher['status'] ?? null;
        $unused = $status === 'unused';
    @endphp
    <div class="bg-white rounded-2xl border border-slate-200/70 p-4 mb-3">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="font-mono font-bold text-lg text-slate-900 break-all">{{ $voucher['code'] ?? $code }}</p>
                <p class="text-sm text-slate-500">{{ $product['name'] ?? '—' }}</p>
            </div>
            <div class="text-right shrink-0">
                @include('network.partials.badge', ['value' => $status, 'labels' => $statuses])
                <p class="text-xs font-semibold mt-1.5 {{ $usage['online'] ? 'text-emerald-600' : 'text-slate-400' }}">{{ $usage['online'] ? '● Sedang online' : 'Tidak online' }}</p>
            </div>
        </div>
        @if(!empty($voucher['disabled_at']))
            <p class="mt-3 text-xs text-rose-600">Dinonaktifkan {{ $voucher['disabled_at'] }}{{ !empty($voucher['disabled_reason']) ? ': ' . $voucher['disabled_reason'] : '' }}</p>
        @endif
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 p-4 mb-3">
        <p class="text-xs text-slate-400">Sisa waktu</p>
        <p class="text-2xl font-extrabold {{ $usage['left'] === 0 ? 'text-rose-600' : 'text-slate-900' }}">
            {{ $usage['left'] === null ? 'Tanpa batas' : ($usage['left'] > 0 ? VU::duration($usage['left']) : ($status === 'disabled' ? 'Dinonaktifkan' : 'Habis')) }}
        </p>
        @if($unused)
            <p class="text-xs text-slate-500 mt-1">{{ $usage['validity'] ? "Belum dipakai. Berlaku {$usage['validity']} sejak login pertama." : 'Belum dipakai. Dihitung sejak login pertama.' }}</p>
        @elseif($usage['expires'])
            <p class="text-xs text-slate-500 mt-1">Berlaku sampai {{ $date($usage['expires']) }} WIB</p>
        @endif

        <div class="mt-4 pt-4 border-t border-slate-100">
            <div class="flex justify-between text-sm"><span class="text-slate-500">Waktu terpakai</span>
                <span class="font-semibold text-slate-800 text-right">{{ VU::duration($usage['used']) }}@if($usage['limit']) <span class="text-slate-400 font-normal">dari {{ VU::duration($usage['limit']) }}</span>@endif</span></div>
            @if($usage['percent'] !== null)
            <div class="h-2 rounded-full bg-slate-100 overflow-hidden mt-2"><div class="h-full rounded-full {{ $usage['percent'] >= 90 ? 'bg-rose-500' : 'bg-emerald-500' }}" style="width: {{ $usage['percent'] }}%"></div></div>
            @endif
        </div>
        <div class="mt-4 pt-4 border-t border-slate-100 text-sm space-y-1.5">
            <div class="flex justify-between"><span class="text-slate-500">Data terpakai</span>
                <span class="font-semibold text-slate-800 text-right">{{ VU::bytes($usage['download'] + $usage['upload']) }}@if($usage['data_limit']) <span class="text-slate-400 font-normal">dari {{ VU::bytes($usage['data_limit']) }}</span>@endif</span></div>
            <div class="flex justify-between text-xs text-slate-400"><span>Unduh {{ VU::bytes($usage['download']) }}</span><span>Unggah {{ VU::bytes($usage['upload']) }}</span></div>
            @if($usage['data_left'] !== null)<div class="flex justify-between"><span class="text-slate-500">Sisa kuota data</span><span class="font-bold text-slate-900">{{ VU::bytes($usage['data_left']) }}</span></div>@endif
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 mb-3 text-sm">
        <div class="flex justify-between px-4 py-3 border-b border-slate-100"><span class="font-bold text-slate-800">Riwayat sesi</span><span class="text-slate-400">{{ $usage['sessions'] }} kali login</span></div>
        @if($sessions === null)
            <p class="px-4 py-4 text-slate-400">Riwayat sesi belum bisa dimuat.</p>
        @else
        <div class="divide-y divide-slate-100">
            @forelse(array_slice($sessions, 0, 10) as $s)
            @php $start = VU::date($s['started_at'] ?? null); $stop = VU::date($s['stopped_at'] ?? null); $on = !empty($s['is_active']); @endphp
            <div class="px-4 py-3 {{ $on ? 'bg-emerald-50' : '' }}">
                <div class="flex justify-between gap-3">
                    <span class="text-slate-700">{{ $date($start) }} – {{ $on ? 'sekarang' : ($stop ? $stop->format($start && $stop->isSameDay($start) ? 'H:i' : 'd/m H:i') : '—') }}</span>
                    <span class="font-semibold text-slate-800 text-right">{{ VU::duration((int) ($s['duration'] ?? 0)) }}</span>
                </div>
                <p class="text-xs text-slate-400 mt-0.5">↓ {{ VU::bytes((int) ($s['download'] ?? 0)) }} · ↑ {{ VU::bytes((int) ($s['upload'] ?? 0)) }} · <span class="font-mono">{{ $s['mac'] ?? '—' }}</span></p>
                @if($on)<p class="text-xs text-emerald-700 font-semibold mt-0.5">● Terhubung · IP {{ $s['framed_ip'] ?? '—' }}</p>@endif
            </div>
            @empty
            <p class="px-4 py-4 text-slate-400">Belum ada sesi.</p>
            @endforelse
        </div>
        @if(count($sessions) > 10)<p class="px-4 py-2 text-xs text-slate-400 border-t border-slate-100">Menampilkan 10 sesi terbaru.</p>@endif
        @endif
    </div>

    <dl class="bg-white rounded-2xl border border-slate-200/70 divide-y divide-slate-100 text-sm">
        @foreach([
            'Login pertama' => $usage['first_login'] ? $date($usage['first_login']) . ' WIB' : 'Belum pernah login',
            'Kecepatan' => $product['bandwidth_name'] ?? '—',
            'Harga' => 'Rp ' . number_format((float) ($voucher['selling_price'] ?? $product['price'] ?? 0), 0, ',', '.'),
            'Outlet' => $voucher['entity']['name'] ?? '—',
            'Area login' => $voucher['restriction_name'] ?? 'Semua area',
            'Terkunci ke perangkat' => !empty($voucher['mac_binding']) ? ($voucher['mac_address'] ?? 'Ya, saat login pertama') : 'Tidak',
        ] as $label => $value)
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-400 shrink-0">{{ $label }}</dt><dd class="font-semibold text-slate-700 text-right break-all">{{ $value }}</dd></div>
        @endforeach
    </dl>
    <a href="{{ route('mobile.vouchers.check', ['code' => $code]) }}" class="block text-center mt-4 py-3 rounded-2xl bg-slate-100 text-slate-700 text-sm font-bold">Muat ulang</a>
@endif
@endsection
