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
                            @if($c->isOutlet()) data-unit-price="{{ (float) $c->voucher_unit_price ?: '' }}" data-margin-type="{{ $c->voucher_margin_type }}" data-margin-value="{{ (float) $c->voucher_margin_value ?: '' }}" @endif
                            @selected(old('customer_id', $preset['customer_id']) == $c->id)>
                            {{ $c->name }}{{ $c->displayCode() ? ' · ' . $c->displayCode() : '' }} ({{ \App\Models\Customer::TYPES[$c->type] ?? strtoupper($c->type) }})
                        </option>
                    @endforeach
                </select>
            </div>


            {{-- Outlet: isi paket voucher yang dibayar (opsional) --}}
            <div id="package_box" class="mb-4 hidden p-4 rounded-lg bg-sky-50 border border-sky-200">
                <p class="text-sm font-bold text-sky-900 mb-1">Isi paket voucher (opsional)</p>
                <p class="text-xs text-sky-800 mb-3">Isi bila outlet membeli voucher borongan. Dipakai untuk menghitung selisih nilai voucher dengan harga paket.</p>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-gray-700 text-xs font-bold mb-1">Jumlah voucher</label>
                        <input type="number" name="voucher_qty" id="input_qty" min="1" value="{{ old('voucher_qty') }}" class="w-full px-3 py-3 border rounded-lg text-lg font-bold text-gray-700" placeholder="200">
                    </div>
                    <div>
                        <label class="block text-gray-700 text-xs font-bold mb-1">Harga 1 voucher (Rp)</label>
                        <input type="number" name="voucher_unit_price" id="input_unit" min="100" value="{{ old('voucher_unit_price') }}" class="w-full px-3 py-3 border rounded-lg text-lg font-bold text-gray-700" placeholder="3000">
                    </div>
                </div>
                <p id="package_info" class="text-sm text-sky-900 mt-3"></p>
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
        (function () {
            const select = document.getElementById('select_pelanggan');
            const box = document.getElementById('package_box');
            const qty = document.getElementById('input_qty');
            const unit = document.getElementById('input_unit');
            const info = document.getElementById('package_info');
            const amount = document.getElementById('input_amount');
            const rupiah = (n) => 'Rp ' + Math.round(n).toLocaleString('id-ID');
            let amountTouched = amount.value !== '';
            amount.addEventListener('input', () => { amountTouched = true; });

            function outlet() {
                const o = select.selectedOptions[0];
                return o && o.dataset.type === 'VOUCHER' ? o : null;
            }

            function margin(o, price) {
                const v = parseFloat(o.dataset.marginValue || '0');
                if (!o.dataset.marginType || !v) return null;
                return Math.min(price, o.dataset.marginType === 'percent' ? price * v / 100 : v);
            }

            function render(fromSelect) {
                const o = outlet();
                box.classList.toggle('hidden', !o);
                if (!o) return;
                if (fromSelect && unit.value === '' && o.dataset.unitPrice) unit.value = Math.round(o.dataset.unitPrice);

                const n = parseInt(qty.value || '0', 10), price = parseFloat(unit.value || '0');
                if (!n || !price) { info.textContent = ''; return; }

                const face = n * price, m = margin(o, price);
                if (m !== null && !amountTouched) amount.value = Math.round(n * (price - m));
                const paid = parseFloat(amount.value || '0');
                const gap = face - paid;
                info.textContent = 'Nilai voucher ' + rupiah(face) + ' · bayar ' + rupiah(paid)
                    + ' · selisih ' + rupiah(gap) + ' (' + rupiah(gap / n) + ' per voucher untuk outlet)'
                    + (m !== null ? '. Aturan outlet: ' + rupiah(m) + ' per voucher.' : '.');
            }

            select.addEventListener('change', () => { if (outlet()) amountTouched = false; render(true); });
            [qty, unit, amount].forEach((el) => el.addEventListener('input', () => render(false)));
            render(true);
        })();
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
