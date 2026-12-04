@extends('layouts.admin')

@php
    $input = 'w-full px-3 py-2 rounded-xl border-slate-200 text-sm focus:border-sky-500 focus:ring-sky-500/30';
    $lbl = 'block text-xs font-semibold text-slate-600 mb-1';
    $chLabels = \App\Services\Notify\Channels::LABELS;
    $varHelp = ['nama' => 'Nama pelanggan', 'id_pelanggan' => 'ID pelanggan', 'paket' => 'Nama paket', 'alamat' => 'Alamat', 'telepon' => 'No. HP',
        'usaha' => 'Nama usaha', 'info_bayar' => 'Cara pembayaran', 'link_portal' => 'Tautan pribadi Portal Pelanggan'];
@endphp

@section('content')
@include('partials.flash')

<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="text-2xl font-bold text-slate-800">Broadcast</h2>
        <p class="text-sm text-slate-500">Kirim satu pesan ke banyak pelanggan: info gangguan, jadwal maintenance, promo. Pesan WhatsApp dikirim bertahap memakai jeda anti-spam.</p>
    </div>
    <a href="{{ route('admin.notifications.index') }}" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-sm font-semibold text-slate-600 hover:bg-slate-50">Kanal & riwayat</a>
</div>

@if($errors->any())
    <div class="mb-5 p-4 bg-rose-50 border border-rose-100 text-rose-800 rounded-xl text-sm space-y-1">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

@if(!$ready)
    <div class="mb-5 p-4 bg-amber-50 border border-amber-100 text-amber-800 rounded-xl text-sm">
        Belum ada kanal yang diatur. Atur WhatsApp, Telegram, atau Email dulu di <a href="{{ route('admin.notifications.index') }}" class="font-semibold underline">halaman Notifikasi</a>.
    </div>
@else
<form action="{{ route('admin.broadcast.store') }}" method="POST" enctype="multipart/form-data"
      x-data="broadcastForm(@js($filters), @js($counts), @js($ready), @js($sample), @js($delay), @js(route('admin.broadcast.count')))"
      @submit="if (!confirm(confirmText())) $event.preventDefault()"
      class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-8">
    @csrf
    <div class="bg-white rounded-2xl border border-slate-100 p-5 space-y-4 min-w-0">
        <div>
            <h3 class="font-bold text-slate-800 mb-3">1. Penerima</h3>
            <div class="grid grid-cols-2 gap-3">
                <label class="block"><span class="{{ $lbl }}">Status layanan</span>
                    <select name="status" x-model="f.status" @change="recount()" class="{{ $input }}">
                        <option value="active">Aktif</option><option value="isolated">Terisolir</option><option value="inactive">Nonaktif</option><option value="all">Semua</option>
                    </select>
                </label>
                <label class="block"><span class="{{ $lbl }}">Tagihan</span>
                    <select name="billing" x-model="f.billing" @change="recount()" class="{{ $input }}">
                        <option value="all">Semua</option><option value="unpaid">Punya tagihan belum bayar</option><option value="paid">Tidak ada tunggakan</option>
                    </select>
                </label>
                <label class="block"><span class="{{ $lbl }}">Paket</span>
                    <select name="package" x-model="f.package" @change="recount()" class="{{ $input }}">
                        <option value="">Semua paket</option>
                        @foreach($packages as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach
                    </select>
                </label>
                <label class="block"><span class="{{ $lbl }}">Kolektor</span>
                    <select name="collector" x-model="f.collector" @change="recount()" class="{{ $input }}">
                        <option value="">Semua</option><option value="none">Tanpa kolektor</option>
                        @foreach($collectors as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach
                    </select>
                </label>
            </div>
            <p class="mt-3 text-sm text-slate-600" :class="loading && 'opacity-50'">
                <b x-text="c.total"></b> pelanggan cocok ·
                <span>WhatsApp <b x-text="c.whatsapp"></b></span> ·
                <span>Telegram <b x-text="c.telegram"></b></span> ·
                <span>Email <b x-text="c.email"></b></span>
            </p>
        </div>

        <div>
            <h3 class="font-bold text-slate-800 mb-2">2. Kanal</h3>
            <div class="flex flex-wrap gap-4">
                @foreach($ready as $ch)
                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="channels[]" value="{{ $ch }}" x-model="channels" class="rounded border-slate-300 text-sky-600"> {{ $chLabels[$ch] }}
                </label>
                @endforeach
            </div>
        </div>

        <div>
            <h3 class="font-bold text-slate-800 mb-2">3. Pesan</h3>
            <div x-show="channels.includes('email')" x-cloak class="mb-3">
                <label class="{{ $lbl }}">Judul email</label>
                <input name="subject" x-model="subject" maxlength="200" class="{{ $input }}" placeholder="Informasi dari {{ $business->name }}">
            </div>
            <textarea name="message" x-ref="text" x-model="text" rows="10" maxlength="3000" required class="{{ $input }} font-mono text-xs leading-relaxed"
                      placeholder="Contoh:&#10;Yth. *{nama}*,&#10;&#10;Akan ada pemeliharaan jaringan hari Minggu pukul 01.00–03.00 WIB. Internet mungkin terputus sementara.&#10;&#10;Mohon maaf atas ketidaknyamanannya.&#10;*{usaha}*">{{ old('message') }}</textarea>
            <div class="flex flex-wrap gap-1.5 mt-2">
                @foreach($vars as $v)
                <button type="button" @click="insert('{{ '{' . $v . '}' }}')" title="{{ $varHelp[$v] ?? $v }}"
                        class="px-2 py-0.5 rounded-md bg-sky-50 text-sky-700 text-[11px] font-mono hover:bg-sky-100">{{ '{' . $v . '}' }}</button>
                @endforeach
            </div>
            <div class="mt-4 rounded-xl border border-dashed border-slate-200 p-3">
                <label class="{{ $lbl }}">Banner gambar <span class="font-normal text-slate-400">(opsional · JPG/PNG/WebP, maks. 1 MB)</span></label>
                <input type="file" name="banner" accept="image/jpeg,image/png,image/webp" x-ref="banner" @change="pickBanner($event)"
                       class="block w-full text-xs text-slate-600 file:mr-3 file:px-3 file:py-1.5 file:rounded-lg file:border-0 file:bg-sky-50 file:text-sky-700 file:font-semibold">
                <button type="button" x-show="banner" x-cloak @click="banner = null; $refs.banner.value = ''" class="mt-2 text-xs font-semibold text-rose-600 hover:underline">Hapus banner</button>
            </div>
        </div>
    </div>

    <div class="min-w-0 space-y-4">
        <div class="bg-white rounded-2xl border border-slate-100 p-5">
            <p class="{{ $lbl }}">Pratinjau (contoh data)</p>
            <div class="rounded-2xl bg-[#e5ddd5] p-3 sm:p-4">
                <div class="max-w-md ml-auto rounded-xl rounded-tr-sm bg-[#dcf8c6] shadow-sm overflow-hidden">
                    <template x-if="banner"><img :src="banner" alt="Banner" class="block w-full max-h-72 object-cover p-1 rounded-xl"></template>
                    <div class="px-3 py-2 text-[13px] text-slate-800 whitespace-pre-wrap break-words min-h-[2.5rem]" x-html="preview()"></div>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-100 p-5 text-sm text-slate-600 space-y-2">
            <p>Akan dikirim ke <b x-text="recipients()"></b> tujuan.</p>
            <p x-show="channels.includes('whatsapp') && c.whatsapp > 1" x-cloak>
                WhatsApp dikirim satu per satu dengan jeda {{ $delay[0] }}–{{ $delay[1] }} detik, perkiraan selesai <b x-text="estimate()"></b>.
                Selama itu pesan otomatis (tagihan, bukti bayar) ikut mengantre di belakangnya.
            </p>
            <p class="text-xs text-slate-400">Pelanggan tanpa No. HP / Telegram / email untuk kanal yang dipilih dilewati. Sisa pesan yang belum terkirim bisa dibatalkan dari riwayat di bawah.</p>
            <button class="w-full mt-2 px-4 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold disabled:opacity-50"
                    :disabled="!text.trim() || !channels.length || c.total === 0">Kirim broadcast</button>
        </div>
    </div>
</form>
@endif

<h3 class="text-sm font-bold text-slate-500 uppercase tracking-wide mb-3">Riwayat broadcast</h3>
<div class="bg-white rounded-2xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm min-w-[640px]">
        <thead class="bg-slate-50 text-xs text-slate-500 text-left">
            <tr><th class="px-4 py-2.5">Waktu</th><th class="px-4 py-2.5">Pesan</th><th class="px-4 py-2.5">Penerima</th><th class="px-4 py-2.5">Status</th><th class="px-4 py-2.5"></th></tr>
        </thead>
        <tbody class="divide-y divide-slate-50">
        @forelse($broadcasts as $b)
            @php $s = $stats[$b->id] ?? collect(); $queued = (int) ($s['queued'] ?? 0); @endphp
            <tr>
                <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ $b->created_at->timezone('Asia/Jakarta')->format('d M Y H:i') }}<div class="text-xs text-slate-400">{{ $b->user->name ?? '—' }}</div></td>
                <td class="px-4 py-3 text-slate-700 max-w-xs"><div class="line-clamp-2 break-words">{{ \Illuminate\Support\Str::limit($b->message, 140) }}</div>
                    <div class="text-xs text-slate-400">{{ collect($b->channels)->map(fn ($c) => $chLabels[$c] ?? $c)->implode(', ') }}{{ $b->image ? ' · dengan banner' : '' }}</div></td>
                <td class="px-4 py-3 text-slate-600 whitespace-nowrap">{{ $b->recipients }} pelanggan<div class="text-xs text-slate-400">{{ $b->queued }} pesan</div></td>
                <td class="px-4 py-3 text-xs space-x-1 whitespace-nowrap">
                    <span class="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 font-semibold">{{ (int) ($s['sent'] ?? 0) }} terkirim</span>
                    @if($queued)<span class="px-2 py-0.5 rounded-md bg-amber-50 text-amber-700 font-semibold">{{ $queued }} antre</span>@endif
                    @if($s['failed'] ?? 0)<span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 font-semibold">{{ $s['failed'] }} gagal</span>@endif
                    @if($s['cancelled'] ?? 0)<span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-500 font-semibold">{{ $s['cancelled'] }} batal</span>@endif
                </td>
                <td class="px-4 py-3 text-right">
                    @if($queued)
                    <form action="{{ route('admin.broadcast.cancel', $b) }}" method="POST" onsubmit="return confirm('Batalkan {{ $queued }} pesan yang belum terkirim? Pesan yang sudah terkirim tidak bisa ditarik.')">
                        @csrf
                        <button class="text-xs font-semibold text-rose-600 hover:underline">Batalkan sisa</button>
                    </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">Belum ada broadcast.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<script>
function broadcastForm(f, counts, ready, sample, delay, countUrl) {
    const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    return {
        f, c: counts, channels: ready.includes('whatsapp') ? ['whatsapp'] : [ready[0]], text: @js(old('message', '')), subject: @js(old('subject', '')),
        banner: null, loading: false, timer: null,
        recount() {
            clearTimeout(this.timer);
            this.timer = setTimeout(async () => {
                this.loading = true;
                try {
                    const r = await fetch(countUrl + '?' + new URLSearchParams(this.f), { headers: { Accept: 'application/json' } });
                    if (r.ok) this.c = await r.json();
                } finally { this.loading = false; }
            }, 250);
        },
        recipients() { return this.channels.reduce((n, ch) => n + (this.c[ch] || 0), 0); },
        estimate() {
            const secs = (this.c.whatsapp || 0) * (delay[0] + delay[1]) / 2;
            if (secs < 90) return '±1 menit';
            const m = Math.ceil(secs / 60);
            return m < 60 ? `±${m} menit` : `±${Math.floor(m / 60)} jam ${m % 60} menit`;
        },
        confirmText() { return `Kirim broadcast ke ${this.c.total} pelanggan (${this.recipients()} pesan)?`; },
        pickBanner(e) {
            const file = e.target.files[0];
            if (!file) return;
            if (file.size > 1024 * 1024) { alert('Ukuran banner maksimal 1 MB.'); e.target.value = ''; return; }
            this.banner = URL.createObjectURL(file);
        },
        fill(s) { return String(s).replace(/\{(\w+)\}/g, (m, k) => k in sample ? sample[k] : m); },
        preview() {
            if (!this.text.trim()) return '<span class="text-slate-400">Tulis pesan di sebelah kiri…</span>';
            return esc(this.fill(this.text))
                .replace(/(^|[^\w*])\*([^*\n]+?)\*(?![\w*])/g, '$1<b>$2</b>')
                .replace(/(^|[^\w_])_([^_\n]+?)_(?![\w_])/g, '$1<i>$2</i>');
        },
        insert(token) {
            const el = this.$refs.text, start = el.selectionStart ?? this.text.length, end = el.selectionEnd ?? start;
            this.text = this.text.slice(0, start) + token + this.text.slice(end);
            this.$nextTick(() => { el.focus(); el.selectionStart = el.selectionEnd = start + token.length; });
        },
    };
}
</script>
@endsection
