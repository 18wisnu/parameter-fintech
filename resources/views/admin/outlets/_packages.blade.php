{{-- Paket voucher outlet: aturan keuntungan, selisih nilai voucher vs harga paket, perkiraan sisa voucher. --}}
@php
    use App\Services\Finance\OutletVoucherPackages as Pkg;
    $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
    $sum = $outlet['summary'];
    $unit = (float) $customer->voucher_unit_price;
    $ruleMargin = $unit > 0 ? Pkg::marginPerVoucher($customer, $unit) : null;
@endphp
<div class="bg-white rounded-2xl border border-slate-100 p-5 mb-4">
    <div class="flex flex-wrap items-start justify-between gap-2 mb-4">
        <div>
            <h3 class="font-semibold text-slate-800">Paket Voucher</h3>
            <p class="text-xs text-slate-500">Selisih antara nilai voucher (harga jual saat dipakai) dan harga paket yang dibayar outlet. Selisih ini keuntungan outlet; pendapatan di buku kas tetap sebesar setoran.</p>
        </div>
    </div>

    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
        <div class="rounded-xl bg-slate-50 px-3 py-2.5">
            <div class="text-xs text-slate-500">Voucher dibeli</div>
            <div class="font-bold text-slate-800">{{ number_format($sum['qty'] ?? 0, 0, ',', '.') }}</div>
            <div class="text-[11px] text-slate-400">{{ $sum['packages'] ?? 0 }} paket</div>
        </div>
        <div class="rounded-xl bg-slate-50 px-3 py-2.5">
            <div class="text-xs text-slate-500">Nilai voucher</div>
            <div class="font-bold text-slate-800">{{ $rp($sum['face'] ?? 0) }}</div>
            <div class="text-[11px] text-slate-400">dibayar {{ $rp($sum['paid'] ?? 0) }}</div>
        </div>
        <div class="rounded-xl bg-emerald-50 px-3 py-2.5">
            <div class="text-xs text-emerald-700">Selisih (untung outlet)</div>
            <div class="font-bold text-emerald-800">{{ $rp($sum['gap'] ?? 0) }}</div>
            <div class="text-[11px] text-emerald-700">{{ isset($sum['gap_percent']) ? number_format($sum['gap_percent'], 1, ',', '.') . '% dari nilai voucher' : '—' }}</div>
        </div>
        <div class="rounded-xl bg-slate-50 px-3 py-2.5">
            <div class="text-xs text-slate-500">Untung outlet / voucher</div>
            <div class="font-bold text-slate-800">{{ isset($sum['gap_per_voucher']) ? $rp($sum['gap_per_voucher']) : '—' }}</div>
            <div class="text-[11px] text-slate-400">aturan: {{ $ruleMargin !== null ? $rp($ruleMargin) : 'belum diatur' }}</div>
        </div>
        <div class="rounded-xl bg-amber-50 px-3 py-2.5">
            <div class="text-xs text-amber-700">Sisa voucher di outlet</div>
            @if($outlet['serverStock'] !== null)
                <div class="font-bold text-amber-800">{{ number_format($outlet['serverStock'], 0, ',', '.') }}</div>
                <div class="text-[11px] text-amber-700">stok di server{{ !empty($sum['estimate']) ? ' · perkiraan pola beli ' . $sum['estimate']['remaining'] : '' }}</div>
            @elseif(!empty($sum['estimate']))
                <div class="font-bold text-amber-800">± {{ number_format($sum['estimate']['remaining'], 0, ',', '.') }}</div>
                <div class="text-[11px] text-amber-700">perkiraan · laku ± {{ str_replace('.', ',', $sum['estimate']['per_day']) }}/hari{{ $sum['estimate']['days_left'] !== null ? ' · habis ± ' . $sum['estimate']['days_left'] . ' hari lagi' : '' }}</div>
            @else
                <div class="font-bold text-amber-800">—</div>
                <div class="text-[11px] text-amber-700">perlu minimal 2 paket tercatat</div>
            @endif
        </div>
    </div>

    {{-- Aturan keuntungan outlet --}}
    <form method="POST" action="{{ route('outlets.margin', $customer) }}" class="flex flex-wrap items-end gap-3 p-3 rounded-xl border border-slate-100 mb-4"
          x-data="{ type: @js(old('voucher_margin_type', $customer->voucher_margin_type ?? '')) }">
        @csrf @method('PUT')
        <div>
            <label class="block text-xs text-slate-500 mb-1">Keuntungan outlet per voucher</label>
            <select name="voucher_margin_type" x-model="type" class="py-2 rounded-xl border-slate-200 text-sm">
                <option value="">Belum diatur</option>
                @foreach(Pkg::MARGIN_TYPES as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
            </select>
        </div>
        <div x-show="type" x-cloak>
            <label class="block text-xs text-slate-500 mb-1"><span x-text="type === 'percent' ? 'Persen (%)' : 'Rupiah per voucher'"></span></label>
            <input type="number" step="0.01" min="0" name="voucher_margin_value" value="{{ old('voucher_margin_value', $customer->voucher_margin_value) }}" class="w-32 py-2 rounded-xl border-slate-200 text-sm">
        </div>
        <div>
            <label class="block text-xs text-slate-500 mb-1">Harga 1 voucher (Rp)</label>
            <input type="number" min="0" name="voucher_unit_price" value="{{ old('voucher_unit_price', $customer->voucher_unit_price) }}" class="w-32 py-2 rounded-xl border-slate-200 text-sm" placeholder="3000">
        </div>
        <button class="px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan</button>
        @if($ruleMargin !== null)
            <p class="w-full text-xs text-slate-500">Contoh: 200 voucher × {{ $rp($unit) }} = {{ $rp(200 * $unit) }}, outlet membayar {{ $rp(Pkg::expectedPrice($customer, 200, $unit)) }}, untung {{ $rp($ruleMargin) }} per voucher. Nominal ini terisi otomatis di form setoran.</p>
        @endif
        @error('voucher_margin_value')<p class="w-full text-xs text-rose-600">{{ $message }}</p>@enderror
    </form>

    {{-- Riwayat setoran paket --}}
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-xs text-slate-400 border-b border-slate-100">
                <tr>
                    <th class="px-3 py-2 font-semibold">Tanggal</th>
                    <th class="px-3 py-2 font-semibold text-right">Dibayar</th>
                    <th class="px-3 py-2 font-semibold">Isi paket</th>
                    <th class="px-3 py-2 font-semibold text-right">Nilai voucher</th>
                    <th class="px-3 py-2 font-semibold text-right">Selisih</th>
                    <th class="px-3 py-2 font-semibold text-right">Per voucher</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
            @forelse($outlet['deposits'] as $d)
                @php $p = Pkg::package($d); $exp = $p ? Pkg::expectedPrice($customer, $p['qty'], $p['unit_price']) : null; @endphp
                <tr x-data="{ edit: false }">
                    <td class="px-3 py-2 whitespace-nowrap text-slate-600">{{ ($d->approved_at ?? $d->created_at)->locale('id')->translatedFormat('d M Y') }}</td>
                    <td class="px-3 py-2 text-right font-semibold text-slate-800 whitespace-nowrap">{{ $rp($d->amount) }}</td>
                    <td class="px-3 py-2">
                        <div x-show="!edit" class="flex items-center gap-2">
                            <span class="text-slate-700">{{ $p ? number_format($p['qty'], 0, ',', '.') . ' × ' . $rp($p['unit_price']) : 'belum diisi' }}</span>
                            <button type="button" @click="edit = true" class="text-xs text-sky-700 font-semibold hover:underline">{{ $p ? 'Ubah' : 'Isi' }}</button>
                        </div>
                        <form x-show="edit" x-cloak method="POST" action="{{ route('outlets.package', $d) }}" class="flex flex-wrap items-center gap-1">
                            @csrf @method('PUT')
                            <input type="number" name="voucher_qty" min="1" value="{{ $d->voucher_qty }}" placeholder="Jumlah" class="w-20 py-1 px-2 rounded-lg border-slate-200 text-sm">
                            <span class="text-slate-400">×</span>
                            <input type="number" name="voucher_unit_price" min="100" value="{{ $d->voucher_unit_price ? (int) $d->voucher_unit_price : ($unit ? (int) $unit : '') }}" placeholder="Harga" class="w-24 py-1 px-2 rounded-lg border-slate-200 text-sm">
                            <button class="px-2 py-1 rounded-lg bg-sky-600 text-white text-xs font-semibold">Simpan</button>
                            <button type="button" @click="edit = false" class="text-xs text-slate-500">Batal</button>
                        </form>
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap text-slate-600">{{ $p ? $rp($p['face']) : '—' }}</td>
                    <td class="px-3 py-2 text-right whitespace-nowrap {{ $p && $p['gap'] < 0 ? 'text-rose-600' : 'text-emerald-700' }}">
                        {{ $p ? $rp($p['gap']) . ' (' . number_format($p['gap_percent'], 1, ',', '.') . '%)' : '—' }}
                        @if($exp !== null && abs($exp - $p['paid']) >= 1)
                            <div class="text-[11px] text-amber-600">aturan: bayar {{ $rp($exp) }}</div>
                        @endif
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap text-slate-600">{{ $p ? $rp($p['gap_per_voucher']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-3 py-8 text-center text-slate-400">Belum ada setoran dari outlet ini.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if(($sum['unrecorded'] ?? 0) > 0)
        <p class="text-xs text-slate-500 mt-2">{{ $sum['unrecorded'] }} setoran belum diisi isi paketnya, jadi belum ikut dihitung. Klik <b>Isi</b> untuk melengkapi.</p>
    @endif
</div>
