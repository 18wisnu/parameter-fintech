{{-- Cek voucher untuk pembeli: alamat + aturan Walled Garden MikroTik yang harus dipasang --}}
@php
    $url = $business->voucherCheckUrl();
    $host = parse_url($url, PHP_URL_HOST);
    $script = "/ip hotspot walled-garden add action=allow dst-host={$host} comment=\"Cek voucher\"\n"
        . "/ip hotspot walled-garden ip add action=accept protocol=tcp dst-port=443 dst-host={$host} comment=\"Cek voucher\"";
    $html = '<a href="' . $url . '">Cek sisa voucher</a>';
@endphp
<div id="cek-voucher" class="bg-white rounded-2xl shadow-sm border border-slate-100 p-6 text-sm text-slate-600 space-y-5 scroll-mt-20">
    <div>
        <h3 class="font-bold text-slate-800">Cek Voucher Publik</h3>
        <p class="text-xs text-slate-500 mt-1">Pembeli voucher hotspot bisa melihat sisa waktu dan pemakaiannya sendiri, tanpa login. Atur MikroTik satu kali supaya halaman ini tetap terbuka walau voucher pembeli belum login atau sudah habis.</p>
    </div>
    @unless($business->hasMixradius())
        <p class="text-xs text-amber-800 bg-amber-50 rounded-xl px-4 py-3">Halaman ini baru bisa dibuka setelah integrasi di atas aktif.</p>
    @endunless

    @foreach([
        ['1. Alamat untuk pembeli', 'Bagikan alamat ini. Voucher yang dicetak dari aplikasi sudah memuat QR ke alamat ini.', $url],
        ['2. Wajib: Walled Garden di MikroTik', 'Buka Winbox → New Terminal, lalu tempel dua baris ini di setiap router hotspot. Tanpa ini, pembeli yang vouchernya habis tidak bisa membuka halaman lewat WiFi Anda.', $script],
        ['3. Disarankan: tautan di halaman login hotspot', 'Di Winbox → Files, buka login.html di folder hotspot, lalu tempel baris ini di bawah tombol login.', $html],
    ] as [$title, $help, $value])
    <div x-data="{ copied: false }">
        <div class="flex items-center justify-between gap-3">
            <p class="font-semibold text-slate-700">{{ $title }}</p>
            <button type="button" @click="navigator.clipboard.writeText($refs.value.textContent); copied = true; setTimeout(() => copied = false, 2000)" class="shrink-0 text-xs font-bold text-sky-700" x-text="copied ? 'Disalin' : 'Salin'">Salin</button>
        </div>
        <p class="text-xs text-slate-500 mt-0.5">{{ $help }}</p>
        <pre x-ref="value" class="mt-2 p-3 rounded-xl bg-slate-900 text-slate-100 text-xs overflow-x-auto whitespace-pre">{{ $value }}</pre>
    </div>
    @endforeach

    <ul class="list-disc ml-5 space-y-1 text-xs text-slate-500">
        <li>Cara mengetes: sambungkan HP ke WiFi hotspot tanpa login, lalu buka alamat di atas.</li>
        <li>Kalau nanti memasang atau mengganti Domain Portal, alamatnya ikut berubah. Pasang ulang langkah 2 dan 3, dan cetak ulang voucher yang belum terjual.</li>
        <li>Kunci API perlu izin <code class="bg-slate-100 px-1 rounded">vouchers.read</code> dan <code class="bg-slate-100 px-1 rounded">radius.read</code>.</li>
    </ul>
</div>
