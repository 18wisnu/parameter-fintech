@extends('layouts.admin')

@php
    $input = 'w-full px-3 py-2 rounded-xl border-slate-200 text-sm focus:border-sky-500 focus:ring-sky-500/30';
    $lbl = 'block text-xs font-semibold text-slate-600 mb-1';
    $roleNames = ['owner' => 'pemilik', 'admin' => 'admin', 'teknisi' => 'teknisi', 'kolektor' => 'kolektor'];
    $varHelp = [
        'nama' => 'Nama pelanggan', 'id_pelanggan' => 'ID pelanggan', 'paket' => 'Nama paket', 'alamat' => 'Alamat',
        'telepon' => 'No. HP', 'usaha' => 'Nama usaha', 'info_bayar' => 'Cara pembayaran', 'link_portal' => 'Tautan pribadi Portal Pelanggan (langsung masuk tanpa login)', 'periode' => 'Periode tagihan',
        'no_tagihan' => 'Nomor tagihan', 'jumlah' => 'Jumlah (Rp)', 'jatuh_tempo' => 'Tanggal jatuh tempo',
        'sisa_hari' => 'hari ini / besok / dalam 3 hari', 'tanggal' => 'Tanggal', 'petugas' => 'Nama petugas',
        'keterangan' => 'Keterangan', 'layanan' => 'Jenis layanan', 'judul' => 'Judul masalah',
        'jumlah_tagihan' => 'Banyaknya tagihan', 'total' => 'Total (Rp)', 'daftar' => 'Daftar tagihan',
    ];
    $groups = collect($events)->groupBy(fn ($ev) => $ev['group'], true);
@endphp

@section('content')
@include('partials.flash')

<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="text-2xl font-bold text-slate-800">Template Pesan</h2>
        <p class="text-sm text-slate-500">Isi pesan otomatis untuk WhatsApp, Telegram, dan Email. Klik variabel untuk menyisipkannya; pratinjau memakai contoh data.</p>
    </div>
    <a href="{{ route('admin.notifications.index') }}" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-sm font-semibold text-slate-600 hover:bg-slate-50">Kanal & jadwal kirim</a>
</div>

@if($errors->any())
    <div class="mb-5 p-4 bg-rose-50 border border-rose-100 text-rose-800 rounded-xl text-sm space-y-1">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
    {{-- Info pembayaran --}}
    <form action="{{ route('admin.notifications.payment_info') }}" method="POST" class="lg:col-span-2 bg-white rounded-2xl border border-slate-100 p-5">
        @csrf @method('PUT')
        <h3 class="font-bold text-slate-800">Info pembayaran <code class="text-xs font-normal text-sky-700">{info_bayar}</code></h3>
        <p class="text-xs text-slate-500 mb-3">Ditampilkan di pesan tagihan & pengingat. Tulis rekening, e-wallet, atau tempat bayar.</p>
        <textarea name="payment_info" rows="4" class="{{ $input }} font-mono text-xs" placeholder="• Transfer BCA 1234567890 a.n. {{ $business->name }}&#10;• DANA/OVO 0812xxxxxxx&#10;• Tunai ke petugas penagihan">{{ old('payment_info', $settings['payment_info']) }}</textarea>
        <p class="text-[11px] text-slate-400 mt-1">Kalau dikosongkan: "{{ 'Petugas penagihan kami atau langsung ke kantor ' . $business->name . '.' }}"</p>
        <button class="mt-3 px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan info pembayaran</button>
    </form>

    {{-- Panduan format --}}
    <div class="bg-white rounded-2xl border border-slate-100 p-5 text-sm text-slate-600">
        <h3 class="font-bold text-slate-800 mb-2">Format teks</h3>
        <ul class="space-y-1.5 text-xs">
            <li><code>*teks*</code> → <b>tebal</b></li>
            <li><code>_teks_</code> → <i>miring</i></li>
            <li><code>{nama}</code> → diganti data asli saat dikirim</li>
        </ul>
        <p class="text-xs text-slate-500 mt-3">Format tebal/miring tampil di WhatsApp & Telegram. Di email, tanda bintang & garis bawah otomatis dibuang.</p>
        <p class="text-xs text-slate-500 mt-2">WhatsApp Cloud API resmi memakai template yang disetujui Meta; teks di sini dikirim sebagai isi variabelnya.</p>
    </div>
</div>

@foreach($groups as $group => $items)
<h3 class="text-sm font-bold text-slate-500 uppercase tracking-wide mb-3 mt-2">Pesan ke {{ strtolower($group) }}</h3>
<div class="space-y-4 mb-6">
    @foreach($items as $key => $ev)
    @php $vars = \App\Services\Notify\Notifier::varsFor($key); @endphp
    @php $bannerUrl = $notifier->bannerUrl($key); @endphp
    <form id="{{ $key }}" action="{{ route('admin.notifications.template', $key) }}" method="POST" enctype="multipart/form-data"
          class="bg-white rounded-2xl border border-slate-100 p-5 scroll-mt-20"
          x-data="tplEditor(@js($notifier->template($key)), @js($ev['template']), @js($notifier->subject($key)), @js($ev['subject']), @js($sample), @js($bannerUrl))">
        @csrf @method('PUT')
        <div class="flex flex-wrap items-start justify-between gap-2 mb-3">
            <div>
                <p class="font-bold text-slate-800">{{ $ev['label'] }}</p>
                <p class="text-xs text-slate-500">Untuk: {{ $ev['audience'] === 'customer' ? 'pelanggan' : collect($ev['audience'])->map(fn ($r) => $roleNames[$r])->implode(', ') }}</p>
            </div>
            <span class="text-xs font-semibold px-2 py-0.5 rounded-md" :class="changed ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-500'"
                  x-text="changed ? 'Diubah' : 'Teks bawaan'"></span>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <div class="min-w-0">
                <label class="{{ $lbl }}">Subjek email</label>
                <input name="subject" x-model="subject" maxlength="200" class="{{ $input }} mb-3">

                <label class="{{ $lbl }}">Isi pesan</label>
                <textarea name="template" x-ref="text" x-model="text" rows="14" maxlength="3000" class="{{ $input }} font-mono text-xs leading-relaxed"></textarea>

                <div class="flex flex-wrap gap-1.5 mt-2">
                    @foreach($vars as $v)
                    <button type="button" @click="insert('{{ '{' . $v . '}' }}')" title="{{ $varHelp[$v] ?? $v }}"
                            class="px-2 py-0.5 rounded-md bg-sky-50 text-sky-700 text-[11px] font-mono hover:bg-sky-100">{{ '{' . $v . '}' }}</button>
                    @endforeach
                </div>

                {{-- Banner gambar --}}
                <div class="mt-4 rounded-xl border border-dashed border-slate-200 p-3">
                    <label class="{{ $lbl }}">Banner gambar <span class="font-normal text-slate-400">(opsional · JPG/PNG/WebP, otomatis diperkecil)</span></label>
                    <input type="file" name="banner" accept="image/jpeg,image/png,image/webp" x-ref="banner" @change="pickBanner($event)"
                           class="block w-full text-xs text-slate-600 file:mr-3 file:px-3 file:py-1.5 file:rounded-lg file:border-0 file:bg-sky-50 file:text-sky-700 file:font-semibold">
                    <template x-if="banner && !removeBanner">
                        <button type="button" @click="clearBanner()" class="mt-2 text-xs font-semibold text-rose-600 hover:underline">Hapus banner</button>
                    </template>
                    <input type="hidden" name="remove_banner" :value="removeBanner ? 1 : 0">
                    <p class="text-[11px] text-slate-400 mt-1.5">Dikirim sebagai foto dengan isi pesan sebagai keterangan (WhatsApp gateway & Telegram). WhatsApp Cloud API resmi dan email tetap teks saja.</p>
                </div>
            </div>

            <div class="min-w-0">
                <p class="{{ $lbl }}">Pratinjau</p>
                <div class="rounded-2xl bg-[#e5ddd5] p-3 sm:p-4">
                    <div class="max-w-md ml-auto rounded-xl rounded-tr-sm bg-[#dcf8c6] shadow-sm overflow-hidden">
                        <template x-if="banner && !removeBanner"><img :src="banner" alt="Banner" class="block w-full max-h-72 object-cover p-1 rounded-xl"></template>
                        <div class="px-3 py-2 text-[13px] text-slate-800 whitespace-pre-wrap break-words" x-html="preview()"></div>
                    </div>
                </div>
                <p class="text-[11px] text-slate-400 mt-1">Email — subjek: <span class="text-slate-600" x-text="fill(subject)"></span></p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 mt-4 pt-4 border-t border-slate-100">
            <button class="px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan template</button>
            <button type="button" @click="useDefault()" x-show="changed" class="px-4 py-2 rounded-xl border border-slate-200 text-sm font-semibold text-slate-600 hover:bg-slate-50">Pakai teks bawaan</button>
            @if($notifier->isCustom($key))
            <button name="reset" value="1" onclick="return confirm('Kembalikan template ini ke teks bawaan?')" class="px-4 py-2 rounded-xl text-sm font-semibold text-rose-600 hover:bg-rose-50">Reset ke bawaan</button>
            @endif
        </div>
    </form>
    @endforeach
</div>
@endforeach

<script>
function tplEditor(text, def, subject, defSubject, sample, banner) {
    const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    return {
        text, def, subject, defSubject, banner, removeBanner: false,
        async pickBanner(e) {
            const f = await shrinkBanner(e.target);
            if (!f) return;
            if (f.size > 1024 * 1024) { alert('Ukuran banner maksimal 1 MB.'); e.target.value = ''; return; }
            this.banner = URL.createObjectURL(f);
            this.removeBanner = false;
        },
        clearBanner() { this.$refs.banner.value = ''; this.removeBanner = true; },
        get changed() { return this.text.trim() !== this.def || this.subject.trim() !== this.defSubject; },
        fill(s) { return String(s).replace(/\{(\w+)\}/g, (m, k) => k in sample ? sample[k] : m); },
        preview() {
            return esc(this.fill(this.text))
                .replace(/(^|[^\w*])\*([^*\n]+?)\*(?![\w*])/g, '$1<b>$2</b>')
                .replace(/(^|[^\w_])_([^_\n]+?)_(?![\w_])/g, '$1<i>$2</i>');
        },
        insert(token) {
            const el = this.$refs.text, start = el.selectionStart ?? this.text.length, end = el.selectionEnd ?? start;
            this.text = this.text.slice(0, start) + token + this.text.slice(end);
            this.$nextTick(() => { el.focus(); el.selectionStart = el.selectionEnd = start + token.length; });
        },
        useDefault() { this.text = this.def; this.subject = this.defSubject; },
    };
}
</script>
@endsection
