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
                        <option value="{{ $c->id }}" data-type="{{ $c->type === 'reseller' ? 'VOUCHER' : 'MONTHLY' }}" data-status-url="{{ route('mobile.deposits.status', $c->id) }}" @selected(old('customer_id', $preset['customer_id']) == $c->id)>
                            {{ $c->name }}{{ $c->displayCode() ? ' · ' . $c->displayCode() : '' }} ({{ \App\Models\Customer::TYPES[$c->type] ?? strtoupper($c->type) }})
                        </option>
                    @endforeach
                </select>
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
