{{-- Paket voucher outlet: aturan keuntungan, selisih nilai voucher vs harga paket (per jenis harga), perkiraan sisa voucher. --}}
@php
    use App\Services\Finance\OutletVoucherPackages as Pkg;
    $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
    $num = fn ($n) => number_format((float) $n, 0, ',', '.');
    $sum = $outlet['summary'];
    $types = $sum['types'] ?? [];
    $hasRule = $customer->voucher_margin_type && (float) $customer->voucher_margin_value > 0;
@endphp
<div class="bg-white rounded-2xl border border-slate-100 p-5 mb-4">
    <div class="mb-4">
        <h3 class="font-semibold text-slate-800">Paket Voucher</h3>
        <p class="text-xs text-slate-500">Selisih antara nilai voucher (harga jual saat dipakai) dan harga paket yang dibayar outlet. Selisih ini keuntungan outlet; pendapatan di buku kas tetap sebesar setoran.</p>
    </div>

    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
        <div class="rounded-xl bg-slate-50 px-3 py-2.5">
            <div class="text-xs text-slate-500">Voucher dibeli</div>
            <div class="font-bold text-slate-800">{{ $num($sum['qty'] ?? 0) }}</div>
            <div class="text-[11px] text-slate-400">{{ $sum['packages'] ?? 0 }} paket · {{ count($types) }} jenis harga</div>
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
            <div class="text-xs text-slate-500">Aturan untung outlet</div>
            <div class="font-bold text-slate-800">{{ $hasRule ? ($customer->voucher_margin_type === 'percent' ? number_format($customer->voucher_margin_value, 1, ',', '.') . '%' : $rp($customer->voucher_margin_value) . ' / voucher') : 'Belum diatur' }}</div>
            <div class="text-[11px] text-slate-400">rata-rata nyata {{ isset($sum['gap_per_voucher']) ? $rp($sum['gap_per_voucher']) . ' / voucher' : '—' }}</div>
        </div>
        <div class="rounded-xl bg-amber-50 px-3 py-2.5">
            <div class="text-xs text-amber-700">Sisa voucher di outlet</div>
            @if($outlet['serverStock'] !== null)
                <div class="font-bold text-amber-800">{{ $num($outlet['serverStock']) }}</div>
                <div class="text-[11px] text-amber-700">stok di server{{ !empty($sum['estimate']) ? ' · perkiraan pola beli ' . $num($sum['estimate']['remaining']) : '' }}</div>
            @elseif(!empty($sum['estimate']))
                <div class="font-bold text-amber-800">± {{ $num($sum['estimate']['remaining']) }}</div>
                <div class="text-[11px] text-amber-700">perkiraan dari pola beli{{ $sum['estimate']['partial'] ? ', sebagian jenis' : '' }}</div>
            @else
                <div class="font-bold text-amber-800">—</div>
                <div class="text-[11px] text-amber-700">perlu minimal 2 paket per jenis</div>
            @endif
        </div>
    </div>

    {{-- Per jenis harga voucher --}}
    @if($types)
    <div class="overflow-x-auto mb-4">
        <table class="w-full text-sm">
            <thead class="text-left text-xs text-slate-400 border-b border-slate-100">
                <tr>
                    <th class="px-3 py-2 font-semibold">Jenis voucher</th>
                    <th class="px-3 py-2 font-semibold text-right">Harga</th>
                    <th class="px-3 py-2 font-semibold text-right">Dibeli</th>
                    <th class="px-3 py-2 font-semibold text-right">Nilai voucher</th>
                    <th class="px-3 py-2 font-semibold text-right" title="Selisih setoran dibagi sebanding nilai voucher tiap jenis">Untung outlet</th>
                    <th class="px-3 py-2 font-semibold text-right">Per voucher (aturan)</th>
                    <th class="px-3 py-2 font-semibold text-right">Perkiraan sisa</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
            @foreach($types as $t)
                @php $rule = Pkg::marginPerVoucher($customer, $t['unit_price']); @endphp
                <tr>
                    <td class="px-3 py-2 text-slate-700">{{ $t['label'] }}</td>
                    <td class="px-3 py-2 text-right text-slate-600 whitespace-nowrap">{{ $rp($t['unit_price']) }}</td>
                    <td class="px-3 py-2 text-right text-slate-600">{{ $num($t['qty']) }}</td>
                    <td class="px-3 py-2 text-right text-slate-600 whitespace-nowrap">{{ $rp($t['face']) }}</td>
                    <td class="px-3 py-2 text-right text-emerald-700 whitespace-nowrap">{{ $rp($t['gap']) }}</td>
                    <td class="px-3 py-2 text-right whitespace-nowrap text-slate-600">{{ $rp($t['gap_per_voucher']) }}<span class="text-xs text-slate-400"> ({{ $rule !== null ? $rp($rule) : '—' }})</span></td>
                    <td class="px-3 py-2 text-right whitespace-nowrap text-slate-600">
                        @if($t['estimate'])± {{ $num($t['estimate']['remaining']) }}<div class="text-[11px] text-slate-400">laku ± {{ str_replace('.', ',', $t['estimate']['per_day']) }}/hari</div>@else — @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="text-[11px] text-slate-400 mt-1">Outlet membayar satu nominal untuk semua jenis dalam satu paket, jadi untung per jenis dibagi sebanding nilai vouchernya.</p>
    </div>
    @endif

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
        <button class="px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan</button>
        <p class="w-full text-xs text-slate-500">Persen cocok bila outlet menjual voucher dengan harga beragam (3.000, 20.000, bulanan): untungnya ikut naik sesuai harga. Rupiah berlaku sama untuk semua jenis. Nominal setoran terisi otomatis dari aturan ini.</p>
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
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
            @forelse($outlet['deposits'] as $d)
                @php
                    $p = Pkg::package($d);
                    $exp = $p ? Pkg::expectedForLines($customer, $p['lines']) : null;
                    $editLines = $d->voucherLines->map(fn ($l) => ['product_name' => $l->product_name, 'qty' => $l->qty, 'unit_price' => (int) $l->unit_price])->all()
                        ?: [['product_name' => '', 'qty' => '', 'unit_price' => '']];
                @endphp
                <tr x-data="{ edit: false, lines: @js($editLines) }" class="align-top">
                    <td class="px-3 py-2 whitespace-nowrap text-slate-600">{{ ($d->approved_at ?? $d->created_at)->locale('id')->translatedFormat('d M Y') }}</td>
                    <td class="px-3 py-2 text-right font-semibold text-slate-800 whitespace-nowrap">{{ $rp($d->amount) }}</td>
                    <td class="px-3 py-2">
                        <div x-show="!edit">
                            @if($p)
                                @foreach($p['lines'] as $l)<div class="text-slate-700">{{ $num($l['qty']) }} × {{ $rp($l['unit_price']) }} <span class="text-xs text-slate-400">{{ $l['label'] !== 'Voucher ' . $rp($l['unit_price']) ? $l['label'] : '' }}</span></div>@endforeach
                            @else
                                <span class="text-slate-400">belum diisi</span>
                            @endif
                            <button type="button" @click="edit = true" class="text-xs text-sky-700 font-semibold hover:underline">{{ $p ? 'Ubah' : 'Isi' }}</button>
                        </div>
                        <form x-show="edit" x-cloak method="POST" action="{{ route('outlets.package', $d) }}" class="space-y-1">
                            @csrf @method('PUT')
                            <template x-for="(l, i) in lines" :key="i">
                                <div class="flex flex-wrap items-center gap-1">
                                    <input type="number" :name="`lines[${i}][qty]`" x-model="l.qty" min="1" placeholder="Jumlah" class="w-20 py-1 px-2 rounded-lg border-slate-200 text-sm">
                                    <span class="text-slate-400">×</span>
                                    <input type="number" :name="`lines[${i}][unit_price]`" x-model="l.unit_price" min="100" placeholder="Harga" class="w-24 py-1 px-2 rounded-lg border-slate-200 text-sm">
                                    <input type="text" :name="`lines[${i}][product_name]`" x-model="l.product_name" placeholder="Nama (opsional)" class="w-32 py-1 px-2 rounded-lg border-slate-200 text-sm">
                                    <button type="button" x-show="lines.length > 1" @click="lines.splice(i, 1)" class="text-rose-500 px-1">&times;</button>
                                </div>
                            </template>
                            <div class="flex items-center gap-2 pt-1">
                                <button type="button" @click="lines.push({ product_name: '', qty: '', unit_price: '' })" class="text-xs text-sky-700 font-semibold">+ Jenis</button>
                                <button class="px-2 py-1 rounded-lg bg-sky-600 text-white text-xs font-semibold">Simpan</button>
                                <button type="button" @click="edit = false" class="text-xs text-slate-500">Batal</button>
                            </div>
                        </form>
                    </td>
                    <td class="px-3 py-2 text-right whitespace-nowrap text-slate-600">{{ $p ? $rp($p['face']) : '—' }}</td>
                    <td class="px-3 py-2 text-right whitespace-nowrap {{ $p && $p['gap'] < 0 ? 'text-rose-600' : 'text-emerald-700' }}">
                        {{ $p ? $rp($p['gap']) . ' (' . number_format($p['gap_percent'], 1, ',', '.') . '%)' : '—' }}
                        @if($exp !== null && abs($exp - $p['paid']) >= 1)
                            <div class="text-[11px] text-amber-600">aturan: bayar {{ $rp($exp) }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-3 py-8 text-center text-slate-400">Belum ada setoran dari outlet ini.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if(($sum['unrecorded'] ?? 0) > 0)
        <p class="text-xs text-slate-500 mt-2">{{ $sum['unrecorded'] }} setoran belum diisi isi paketnya, jadi belum ikut dihitung. Klik <b>Isi</b> untuk melengkapi.</p>
    @endif
</div>
