{{-- Pemakaian data pelanggan; dimuat terpisah supaya halaman tidak menunggu server jaringan --}}
@php
    $bytes = fn ($n) => \App\Services\Mixradius\VoucherUsage::bytes($n);
    $short = fn ($d) => $d->locale('id')->translatedFormat('d M');
@endphp
@if($error)
    <p class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2">Pemakaian data belum bisa dimuat ({{ $error }})</p>
@else
<div class="grid grid-cols-2 gap-3 text-sm">
    @foreach(['Pemakaian bulan ini' => $usage['this_month'], 'Pemakaian bulan lalu' => $usage['last_month']] as $label => $m)
    <div class="rounded-xl bg-slate-50 px-3 py-2.5">
        <p class="text-xs text-slate-500">{{ $label }}</p>
        @if($m)
            <p class="text-lg font-bold text-slate-800">{{ $bytes($m['total']) }}</p>
            <p class="text-xs text-slate-500">Unduh {{ $bytes($m['download']) }} · Unggah {{ $bytes($m['upload']) }}</p>
            @if($m['since'])<p class="text-xs text-slate-500">Tercatat sejak {{ $short($m['since']) }}</p>@endif
        @else
            <p class="text-sm text-slate-500 mt-1">Belum ada catatan</p>
        @endif
    </div>
    @endforeach
</div>

@if($usage['max'] > 0)
<div class="mt-4">
    <div class="flex items-baseline justify-between gap-2 mb-2">
        <p class="text-xs font-semibold text-slate-600">Trafik per hari, {{ count($usage['days']) }} hari terakhir</p>
        <p class="text-xs text-slate-500">Tertinggi {{ $bytes($usage['max']) }}</p>
    </div>
    <div class="flex items-stretch gap-0.5 h-28 border-b border-slate-200" role="list" aria-label="Trafik per hari">
        @foreach($usage['days'] as $i => $d)
        <div class="group relative flex-1 min-w-0 flex items-end justify-center hover:bg-slate-50 focus:bg-slate-50 outline-none" tabindex="0" role="listitem"
             aria-label="{{ $short($d['date']) }}: {{ $bytes($d['total']) }}">
            <div class="w-full max-w-[16px] rounded-t bg-sky-600 group-hover:bg-sky-700 group-focus:bg-sky-700" style="height: {{ $d['total'] > 0 ? max(2, round($d['total'] / $usage['max'] * 100, 1)) : 0 }}%"></div>
            <div class="hidden group-hover:block group-focus:block absolute bottom-full mb-1 {{ $i < count($usage['days']) / 2 ? 'left-0' : 'right-0' }} z-10 whitespace-nowrap rounded-lg bg-slate-800 text-white text-xs px-2.5 py-1.5 pointer-events-none">
                <b>{{ $bytes($d['total']) }}</b> · {{ $short($d['date']) }}
                <div class="text-slate-300">Unduh {{ $bytes($d['download']) }} · Unggah {{ $bytes($d['upload']) }}</div>
            </div>
        </div>
        @endforeach
    </div>
    <div class="flex justify-between text-[11px] text-slate-500 mt-1">
        <span>{{ $short($usage['days'][0]['date']) }}</span><span>{{ $short($usage['days'][intdiv(count($usage['days']), 2)]['date']) }}</span><span>Hari ini</span>
    </div>
    <p class="text-[11px] text-slate-500 mt-2">Angka per hari adalah perkiraan: sesi yang berjalan beberapa hari dibagi rata.</p>
</div>
@endif
@endif
