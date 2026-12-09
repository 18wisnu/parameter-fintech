@extends('layouts.mobile')

@section('content')
    <div class="mb-6">
        <a href="{{ route('mobile.home') }}" class="text-gray-500 text-sm flex items-center">
            <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path></svg>
            Kembali
        </a>
        <h2 class="text-2xl font-bold text-gray-800 mt-2">Setor Tunai</h2>
        <p class="text-gray-500 text-sm">Laporkan uang yang Anda terima dari pelanggan.</p>
    </div>

    <div class="bg-white p-5 rounded-xl shadow-sm border border-gray-100">
        @if ($errors->any())
            <div class="mb-4 p-4 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm font-semibold">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <form action="{{ route('mobile.deposits.store') }}" method="POST" enctype="multipart/form-data">
            @csrf
            
            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2">Nominal (Rp)</label>
                <input type="number" name="amount" id="input_amount" value="{{ old('amount', $preset['amount'] ?? '') }}" class="w-full px-3 py-3 border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 text-lg font-bold text-gray-700" placeholder="0" required>
            </div>

            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2">Tipe Layanan</label>
                <select id="filter_tipe" class="w-full px-3 py-3 border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white">
                    <option value="">-- Semua --</option>
                    <option value="MONTHLY" @selected($preset['group'] === 'MONTHLY')>Langganan bulanan (PPPoE / Hotspot / DHCP / Static)</option>
                    <option value="VOUCHER" @selected($preset['group'] === 'VOUCHER')>Voucher (Outlet)</option>
                </select>
            </div>

            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2">Terima Dari Siapa?</label>
                <select name="customer_id" id="select_pelanggan" class="w-full px-3 py-3 border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white" required>
                    <option value="" disabled @selected(!$preset['customer_id'])>-- Pilih Nama Pelanggan --</option>
                    @foreach($customers as $c)
                        {{-- Atribut data-type inilah yang akan dibaca oleh Javascript di bawah --}}
                        <option value="{{ $c->id }}" data-type="{{ $c->type === 'reseller' ? 'VOUCHER' : 'MONTHLY' }}" data-status-url="{{ route('mobile.deposits.status', $c->id) }}"
                            @if($c->isOutlet()) data-margin-type="{{ $c->voucher_margin_type }}" data-margin-value="{{ (float) $c->voucher_margin_value ?: '' }}" @endif
                            @selected(old('customer_id', $preset['customer_id']) == $c->id)>
                            {{ $c->name }}{{ $c->displayCode() ? ' · ' . $c->displayCode() : '' }} ({{ \App\Models\Customer::TYPES[$c->type] ?? strtoupper($c->type) }})
                        </option>
                    @endforeach
                </select>
            </div>


            {{-- Outlet: isi paket voucher yang dibayar (opsional), bisa beberapa jenis harga --}}
            @php
                $oldLines = collect(old('lines', []))->filter(fn ($l) => is_array($l))->values()->all();
                $startLines = $oldLines ?: [['product_id' => '', 'product_name' => '', 'qty' => '', 'unit_price' => '']];
            @endphp
            <div id="package_box" class="mb-4 hidden p-4 rounded-lg bg-sky-50 border border-sky-200"
                 x-data="voucherPackage(@js($voucherTypes), @js($startLines))" x-init="init()">
                <p class="text-sm font-bold text-sky-900 mb-1">Isi paket voucher (opsional)</p>
                <p class="text-xs text-sky-800 mb-3">Isi bila outlet membeli voucher borongan. Satu baris untuk tiap jenis harga voucher.</p>

                <template x-for="(line, i) in lines" :key="line.key">
                    <div class="mb-3 p-3 rounded-lg bg-white border border-sky-100">
                        <div class="flex items-center gap-2 mb-2">
                            <select x-show="types.length" x-model="line.product_id" @change="pick(line)" :name="`lines[${i}][product_id]`" class="flex-1 px-2 py-2 border rounded-lg bg-white text-sm">
                                <option value="">Jenis voucher…</option>
                                <template x-for="t in types" :key="t.id"><option :value="String(t.id)" x-text="t.name + ' · ' + rupiah(t.price)"></option></template>
                            </select>
                            <input type="hidden" :name="`lines[${i}][product_name]`" :value="line.product_name">
                            <input x-show="!types.length" type="text" x-model="line.product_name" placeholder="Nama (mis. 1 hari)" class="flex-1 px-2 py-2 border rounded-lg text-sm">
                            <button type="button" x-show="lines.length > 1" @click="remove(i)" class="px-2 text-red-500 text-lg leading-none">&times;</button>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-gray-700 text-xs font-bold mb-1">Jumlah</label>
                                <input type="number" min="1" x-model="line.qty" @input="changed()" :name="`lines[${i}][qty]`" class="w-full px-3 py-2 border rounded-lg text-lg font-bold text-gray-700" placeholder="200">
                            </div>
                            <div>
                                <label class="block text-gray-700 text-xs font-bold mb-1">Harga 1 voucher</label>
                                <input type="number" min="100" x-model="line.unit_price" @input="changed()" :name="`lines[${i}][unit_price]`" class="w-full px-3 py-2 border rounded-lg text-lg font-bold text-gray-700" placeholder="3000">
                            </div>
                        </div>
                    </div>
                </template>
                <button type="button" @click="add()" class="w-full py-2 rounded-lg border-2 border-dashed border-sky-300 text-sky-700 font-bold text-sm">+ Tambah jenis voucher</button>
                <p class="text-sm text-sky-900 mt-3" x-text="info"></p>
            </div>

            {{-- Status bayar pelanggan + pilihan bayar beberapa bulan (diisi otomatis setelah pelanggan dipilih) --}}
            <div id="pay_status" class="mb-4 hidden"></div>

            <div id="months_box" class="mb-4 hidden">
                <label class="block text-gray-700 text-sm font-bold mb-2">Bayar Untuk Berapa Bulan?</label>
                <div class="grid grid-cols-4 gap-2">
                    @foreach (\App\Services\Finance\DepositAllocator::MONTH_OPTIONS as $m)
                        <label class="cursor-pointer">
                            <input type="radio" name="months" value="{{ $m }}" class="peer sr-only" @checked((int) old('months', 1) === $m)>
                            <span class="block text-center py-3 rounded-lg border-2 border-gray-200 font-bold text-gray-700 peer-checked:border-blue-600 peer-checked:bg-blue-50 peer-checked:text-blue-700">{{ $m }}<br><span class="text-xs font-normal">bulan</span></span>
                        </label>
                    @endforeach
                </div>
                <p id="months_info" class="text-sm text-gray-600 mt-2"></p>

                <label id="prepay_box" class="hidden mt-3 flex items-start gap-2 p-3 rounded-lg bg-yellow-50 border border-yellow-200 text-sm text-yellow-800">
                    <input type="checkbox" name="prepay" value="1" id="input_prepay" class="mt-1 w-5 h-5" @checked(old('prepay'))>
                    <span>Pelanggan <b>membayar di muka</b> untuk bulan berikutnya (bukan bayar ulang bulan yang sudah lunas).</span>
                </label>
            </div>

            <div class="mb-4">
                <label class="block text-gray-700 text-sm font-bold mb-2">Catatan (Opsional)</label>
                <input type="text" name="notes" class="w-full px-3 py-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Contoh: Bayar di rumah / Pasang Baru" value="{{ old('notes') }}">
            </div>

            <div class="mb-6">
                <label class="block text-gray-700 text-sm font-bold mb-2">Foto Bukti / Uang (Opsional)</label>
                <input type="file" name="proof_image" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100">
            </div>

            <button type="submit" class="w-full bg-blue-600 text-white font-bold py-3 px-4 rounded-xl hover:bg-blue-700 transition duration-300 shadow-lg">
                Kirim Setoran
            </button>
        </form>
    </div>

    {{-- LOGIKA JAVASCRIPT: Biar saringannya jalan otomatis --}}
    <script>
        document.getElementById('filter_tipe').addEventListener('change', function() {
            const selectedTipe = this.value;
            const selectPelanggan = document.getElementById('select_pelanggan');
            const options = selectPelanggan.options;

            // Reset pilihan pelanggan bila tidak cocok dengan tipe
            const current = selectPelanggan.selectedOptions[0];
            if (current && selectedTipe && current.getAttribute('data-type') !== selectedTipe) selectPelanggan.value = "";

            for (let i = 0; i < options.length; i++) {
                const optionTipe = options[i].getAttribute('data-type');
                
                // Tampilkan hanya yang cocok dengan tipe yang dipilih
                if (!optionTipe || selectedTipe === "" || optionTipe === selectedTipe) {
                    options[i].style.display = "block";
                } else {
                    options[i].style.display = "none";
                }
            }
        });
    </script>

    {{-- Paket voucher outlet: nilai voucher, selisih, isian nominal dari aturan keuntungan outlet --}}
    <script>
        function voucherPackage(types, start) {
            const select = document.getElementById('select_pelanggan');
            const amount = document.getElementById('input_amount');
            let key = 0;
            const row = (l) => ({ key: ++key, product_id: String(l.product_id || ''), product_name: l.product_name || '', qty: l.qty || '', unit_price: l.unit_price || '' });
            return {
                types, lines: start.map(row), info: '', amountTouched: amount.value !== '',
                rupiah: (n) => 'Rp ' + Math.round(n).toLocaleString('id-ID'),
                init() {
                    amount.addEventListener('input', () => { this.amountTouched = true; this.render(); });
                    select.addEventListener('change', () => { if (this.outlet()) this.amountTouched = false; this.render(); });
                    this.render();
                },
                outlet() { const o = select.selectedOptions[0]; return o && o.dataset.type === 'VOUCHER' ? o : null; },
                margin(o, price) {
                    const v = parseFloat(o.dataset.marginValue || '0');
                    if (!o.dataset.marginType || !v) return null;
                    return Math.min(price, o.dataset.marginType === 'percent' ? price * v / 100 : v);
                },
                pick(line) {
                    const t = this.types.find((t) => String(t.id) === line.product_id);
                    line.product_name = t ? t.name : '';
                    if (t) line.unit_price = Math.round(t.price);
                    this.changed();
                },
                add() { this.lines.push(row({})); },
                remove(i) { this.lines.splice(i, 1); this.changed(); },
                changed() { this.render(); },
                render() {
                    const o = this.outlet();
                    this.$el.classList.toggle('hidden', !o);
                    if (!o) return;
                    const filled = this.lines.map((l) => [parseInt(l.qty || '0', 10), parseFloat(l.unit_price || '0')]).filter(([n, p]) => n > 0 && p > 0);
                    if (!filled.length) { this.info = ''; return; }
                    let n = 0, face = 0, expected = 0, hasRule = true;
                    filled.forEach(([q, p]) => {
                        n += q; face += q * p;
                        const m = this.margin(o, p);
                        if (m === null) hasRule = false; else expected += q * (p - m);
                    });
                    if (hasRule && !this.amountTouched) amount.value = Math.round(expected);
                    const paid = parseFloat(amount.value || '0'), gap = face - paid;
                    this.info = n.toLocaleString('id-ID') + ' voucher · nilai ' + this.rupiah(face) + ' · bayar ' + this.rupiah(paid)
                        + ' · selisih ' + this.rupiah(gap) + ' (rata-rata ' + this.rupiah(gap / n) + ' per voucher untuk outlet)'
                        + (hasRule ? '. Sesuai aturan outlet: bayar ' + this.rupiah(expected) + '.' : '.');
                },
            };
        }
    </script>

    {{-- Status bayar & pilihan 1/3/6/12 bulan --}}
    <script>
        (function () {
            const select = document.getElementById('select_pelanggan');
            const statusBox = document.getElementById('pay_status');
            const monthsBox = document.getElementById('months_box');
            const info = document.getElementById('months_info');
            const prepayBox = document.getElementById('prepay_box');
            const amount = document.getElementById('input_amount');
            const rupiah = (n) => 'Rp ' + Math.round(n).toLocaleString('id-ID');
            let summary = null;

            function selectedMonths() {
                const r = document.querySelector('input[name="months"]:checked');
                return r ? parseInt(r.value, 10) : 1;
            }

            function render(fillAmount) {
                if (!summary || !summary.billable) {
                    statusBox.classList.add('hidden');
                    monthsBox.classList.add('hidden');
                    return;
                }
                statusBox.classList.remove('hidden');
                monthsBox.classList.remove('hidden');

                if (summary.already_paid) {
                    statusBox.className = 'mb-4 p-4 rounded-lg bg-green-50 border border-green-300 text-green-800 text-sm';
                    statusBox.innerHTML = '<b>✅ SUDAH TERBAYAR</b><br>';
                    statusBox.append(document.createTextNode(summary.paid_info || ''));
                    statusBox.insertAdjacentHTML('beforeend', '<br><span class="text-xs">Jangan terima uang lagi untuk bulan ini. Isi setoran hanya jika pelanggan membayar di muka.</span>');
                    prepayBox.classList.remove('hidden');
                } else {
                    statusBox.className = 'mb-4 p-4 rounded-lg bg-orange-50 border border-orange-200 text-orange-800 text-sm';
                    statusBox.innerHTML = '<b>Belum bayar:</b> ';
                    statusBox.append(document.createTextNode(summary.unpaid.length ? summary.unpaid.join(', ') : 'bulan ini'));
                    prepayBox.classList.add('hidden');
                    document.getElementById('input_prepay').checked = false;
                }

                const opt = summary.options.find((o) => o.months === selectedMonths());
                if (opt) {
                    info.textContent = 'Melunasi: ' + opt.label + ' · Total ' + rupiah(opt.total);
                    if (fillAmount || amount.value === '') amount.value = Math.round(opt.total);
                }
            }

            async function load(fillAmount) {
                summary = null;
                render(false);
                const option = select.selectedOptions[0];
                if (!option || !option.dataset.statusUrl) return;
                try {
                    const res = await fetch(option.dataset.statusUrl, { headers: { 'Accept': 'application/json' } });
                    if (res.ok) summary = await res.json();
                } catch (e) { /* tanpa koneksi: server tetap mengecek saat setoran dikirim */ }
                render(fillAmount);
            }

            select.addEventListener('change', () => load(true));
            document.querySelectorAll('input[name="months"]').forEach((r) => r.addEventListener('change', () => render(true)));
            if (select.value) load(false); // nominal bawaan (dari daftar tagih / input sebelumnya) dipertahankan
        })();
    </script>
@endsection
