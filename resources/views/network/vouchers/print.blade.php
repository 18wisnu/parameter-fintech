{{-- $cards: [['code', 'password' (null bila sama dengan kode), 'package', 'price']] --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cetak Voucher {{ $title }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; margin: 0; padding: 12px; color: #0f172a; background: #fff; }
        .toolbar { display: flex; gap: 8px 14px; align-items: center; margin-bottom: 12px; flex-wrap: wrap; font-size: 13px; }
        .toolbar button, .toolbar a { background: #13656f; color: #fff; border: 0; padding: 8px 16px; border-radius: 8px; font-weight: bold; cursor: pointer; text-decoration: none; font-size: 13px; }
        .toolbar a { background: #e2e8f0; color: #0f172a; }
        .toolbar select { padding: 6px; border-radius: 6px; border: 1px solid #cbd5e1; }
        .toolbar .info { color: #64748b; font-size: 12px; }
        .warn { background: #fffbeb; color: #92400e; padding: 8px 12px; border-radius: 8px; font-size: 13px; margin-bottom: 12px; }
        .grid { display: grid; grid-template-columns: repeat(var(--cols, 4), minmax(0, 1fr)); gap: 4px; }
        .card { border: 1px dashed #64748b; border-radius: 6px; padding: 6px; text-align: center; page-break-inside: avoid; break-inside: avoid; }
        .biz { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; color: #13656f; }
        .pkg { font-size: 10px; color: #475569; margin-top: 2px; }
        .code { font-family: "Courier New", monospace; font-size: 16px; font-weight: bold; letter-spacing: 1px; margin: 4px 0 2px; word-break: break-all; }
        .pass { font-family: "Courier New", monospace; font-size: 12px; }
        .qr { width: 24mm; height: 24mm; margin: 2px auto 0; }
        .qr svg { display: block; width: 100%; height: 100%; }
        .check { font-size: 8px; color: #475569; margin-top: 2px; overflow-wrap: anywhere; }
        .price { font-size: 13px; font-weight: bold; margin-top: 3px; }
        .no-qr .qr, .no-qr .scan, .no-price .price { display: none; }
        .roll .grid { display: block; width: 48mm; margin: 0 auto; }
        .roll .card { border: 0; border-bottom: 1px dashed #000; border-radius: 0; padding: 3mm 0; }
        .roll .card * { color: #000; }
        .roll .qr { width: 30mm; height: 30mm; }
        .empty { text-align: center; color: #64748b; padding: 48px 12px; }
        @media print { .toolbar, .warn { display: none; } body { padding: 0; } .roll .card:not(:last-child) { break-after: page; } }
    </style>
    <style id="page-size">@page { size: A4; margin: 8mm; }</style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Cetak</button>
        <label>Ukuran
            <select id="layout">
                <option value="3">A4 · 3 kolom</option><option value="4" selected>A4 · 4 kolom</option><option value="5">A4 · 5 kolom</option><option value="roll">Printer struk 58 mm</option>
            </select>
        </label>
        <label><input type="checkbox" id="qr" checked> QR cek sisa</label>
        <label><input type="checkbox" id="price" checked> Harga</label>
        <span class="info">{{ $info }}</span>
        @foreach($links ?? [] as [$label, $href])<a href="{{ $href }}">{{ $label }}</a>@endforeach
    </div>
    @if(!empty($warning))<div class="warn">{{ $warning }}</div>@endif

    <div class="grid">
        @foreach($cards as $c)
        <div class="card">
            <div class="biz">{{ $businessName }}</div>
            <div class="pkg">{{ $c['package'] }}</div>
            <div class="code">{{ $c['code'] }}</div>
            @if(!empty($c['password']))<div class="pass">Password: {{ $c['password'] }}</div>@endif
            <div class="price">Rp {{ number_format((float) $c['price'], 0, ',', '.') }}</div>
            <div class="qr" data-qr="{{ $checkUrl }}?code={{ rawurlencode($c['code']) }}"></div>
            <div class="check"><span class="scan">Scan untuk cek sisa voucher<br></span>{{ preg_replace('#^https?://#', '', $checkUrl) }}</div>
        </div>
        @endforeach
    </div>
    @if(!$cards)<p class="empty">Tidak ada voucher belum dipakai yang bisa dicetak untuk pilihan ini.</p>@endif

    <script>
        (function () {
            const $ = id => document.getElementById(id), key = 'voucher-print';
            let saved = {};
            try { saved = JSON.parse(localStorage.getItem(key)) || {}; } catch (e) {}
            if (saved.layout) $('layout').value = saved.layout;
            if ('qr' in saved) $('qr').checked = saved.qr;
            if ('price' in saved) $('price').checked = saved.price;
            function apply() {
                const roll = $('layout').value === 'roll', b = document.body;
                b.classList.toggle('roll', roll);
                b.classList.toggle('no-qr', !$('qr').checked);
                b.classList.toggle('no-price', !$('price').checked);
                if (!roll) b.style.setProperty('--cols', $('layout').value);
                // Struk: satu voucher per halaman, tinggi kertas mengikuti voucher tertinggi (CSS tidak mengenal tinggi "auto" di sini)
                const tall = Math.max(0, ...[...document.querySelectorAll('.card')].map(c => c.getBoundingClientRect().height));
                $('page-size').textContent = roll ? `@page { size: 58mm ${Math.max(59, Math.ceil(tall * 25.4 / 96) + 1)}mm; margin: 0 5mm; }` : '@page { size: A4; margin: 8mm; }';
                try { localStorage.setItem(key, JSON.stringify({ layout: $('layout').value, qr: $('qr').checked, price: $('price').checked })); } catch (e) {}
            }
            ['layout', 'qr', 'price'].forEach(id => $(id).addEventListener('change', apply));
            apply();
        })();
    </script>
    @vite('resources/js/voucher-print.js')
</body>
</html>
