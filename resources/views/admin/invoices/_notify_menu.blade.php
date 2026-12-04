{{-- Tombol kirim notifikasi manual untuk satu tagihan (dipakai di daftar tagihan & halaman pelanggan) --}}
@php
    $options = match ($inv->status) {
        'unpaid' => ['reminder' => 'Kirim pengingat', 'invoice' => 'Kirim ulang tagihan'],
        'paid' => ['receipt' => 'Kirim bukti bayar'],
        default => [],
    };
@endphp
@if($options)
<div class="relative inline-block text-left" x-data="{ open: false }" @click.outside="open = false">
    <button type="button" @click="open = !open" class="text-xs text-emerald-700 hover:text-emerald-900 font-semibold">Kirim ▾</button>
    <div x-show="open" x-cloak class="absolute right-0 mt-1 w-44 bg-white border border-slate-100 rounded-xl shadow-lg py-1 z-20 text-sm">
        @foreach($options as $kind => $label)
        <form action="{{ route('invoices.notify', $inv->id) }}" method="POST">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}">
            <button class="block w-full text-left px-3 py-2 hover:bg-slate-50 text-slate-700">{{ $label }}</button>
        </form>
        @endforeach
    </div>
</div>
@endif
