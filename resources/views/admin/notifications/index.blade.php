@extends('layouts.admin')

@php
    $labels = \App\Services\Notify\Channels::LABELS;
    $input = 'w-full px-3 py-2 rounded-xl border-slate-200 text-sm focus:border-sky-500 focus:ring-sky-500/30';
    $lbl = 'block text-xs font-semibold text-slate-600 mb-1';
    $statusTone = ['sent' => 'bg-emerald-50 text-emerald-700', 'failed' => 'bg-rose-50 text-rose-700', 'queued' => 'bg-amber-50 text-amber-700', 'cancelled' => 'bg-slate-100 text-slate-500'];
    $statusLabel = ['sent' => 'Terkirim', 'failed' => 'Gagal', 'queued' => 'Antre', 'cancelled' => 'Dibatalkan'];
@endphp

@section('content')
@include('partials.flash')

<div class="mb-5">
    <h2 class="text-2xl font-bold text-slate-800">Notifikasi</h2>
    <p class="text-sm text-slate-500">Kirim tagihan, pengingat, dan kabar pekerjaan otomatis lewat WhatsApp, Telegram, dan Email. 30 hari terakhir:
        <b class="text-emerald-700">{{ $stats['sent'] ?? 0 }} terkirim</b> · <b class="text-rose-700">{{ $stats['failed'] ?? 0 }} gagal</b> · {{ $stats['queued'] ?? 0 }} antre.</p>
</div>

@if($errors->any())
    <div class="mb-5 p-4 bg-rose-50 border border-rose-100 text-rose-800 rounded-xl text-sm space-y-1">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
@endif

{{-- ================= KANAL ================= --}}
<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
    {{-- WhatsApp --}}
    <div class="bg-white rounded-2xl border border-slate-100 p-5" x-data="{ provider: @js(old('provider', $cfg['whatsapp']['provider'] ?? 'mpwa')) }">
        <div class="flex items-center justify-between">
            <h3 class="font-bold text-slate-800">WhatsApp</h3>
            <span class="text-xs font-semibold px-2 py-0.5 rounded-md {{ $ready['whatsapp'] ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $ready['whatsapp'] ? 'Aktif' : 'Belum diatur' }}</span>
        </div>
        @if($isOwner)
        <form action="{{ route('admin.notifications.channel', 'whatsapp') }}" method="POST" class="mt-4 space-y-3">
            @csrf @method('PUT')
            <div>
                <label class="{{ $lbl }}">Layanan</label>
                <select name="provider" x-model="provider" class="{{ $input }}">
                    @foreach(\App\Services\Notify\Channels::WA_PROVIDERS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                </select>
            </div>
            <p x-show="provider === 'mpwa'" class="text-xs text-slate-500">Buka dashboard MPWA Anda, pastikan perangkat (nomor WA) sudah <b>Connected</b>, lalu salin <b>API Key</b> dari menu profil/API. URL adalah alamat dashboard MPWA, mis. <code>https://wa.domainanda.com</code>.</p>
            <p x-show="provider === 'wablas'" x-cloak class="text-xs text-slate-500">Login ke wablas.com, pastikan perangkat sudah terhubung, lalu salin <b>Token</b> dan <b>Secret Key</b> dari menu Device → Settings. URL server sesuai akun Anda, mis. <code>https://jogja.wablas.com</code> atau <code>https://texas.wablas.com</code>.</p>
            <p x-show="provider === 'gowa'" x-cloak class="text-xs text-slate-500">Untuk server <b>go-whatsapp-web-multidevice</b> yang Anda pasang sendiri. Pastikan nomor WA sudah login (scan QR) di dashboard-nya. URL adalah alamat server, mis. <code>https://wa.domainanda.com</code> atau <code>http://ip-server:3000</code>. Isi username & password bila server memakai Basic Auth (<code>--basic-auth</code>).</p>
            <div x-show="['mpwa', 'wablas', 'gowa'].includes(provider)" x-cloak class="space-y-3">
                <div><label class="{{ $lbl }}" x-text="{ wablas: 'URL server Wablas', mpwa: 'URL server MPWA', gowa: 'URL server Go-WhatsApp' }[provider]">URL server</label><input name="url" type="url" value="{{ old('url', $cfg['whatsapp']['url'] ?? '') }}" placeholder="https://wa.domainanda.com" class="{{ $input }}"></div>
                <div x-show="provider === 'mpwa'"><label class="{{ $lbl }}">Nomor pengirim (perangkat)</label><input name="sender" value="{{ old('sender', $cfg['whatsapp']['sender'] ?? '') }}" placeholder="6281xxxxxxxxx" class="{{ $input }}"></div>
                <div x-show="provider === 'gowa'" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div><label class="{{ $lbl }}">Username Basic Auth <span class="font-normal text-slate-400">(jika ada)</span></label><input name="username" autocomplete="off" value="{{ old('username', $cfg['whatsapp']['username'] ?? '') }}" class="{{ $input }}"></div>
                    <div><label class="{{ $lbl }}">Device ID <span class="font-normal text-slate-400">(jika banyak perangkat)</span></label><input name="device" value="{{ old('device', $cfg['whatsapp']['device'] ?? '') }}" placeholder="kosongkan bila 1 perangkat" class="{{ $input }}"></div>
                </div>
            </div>
            <p x-show="provider === 'fonnte'" x-cloak class="text-xs text-slate-500">Daftar di fonnte.com, sambungkan nomor WA dengan scan QR, lalu salin <b>Token</b> perangkat. Pakai nomor khusus usaha: kirim massal lewat gateway tidak resmi berisiko diblokir WhatsApp.</p>
            <p x-show="provider === 'cloud'" x-cloak class="text-xs text-slate-500">Dari Meta Business (developers.facebook.com → WhatsApp). Buat template kategori <i>Utility</i> berisi satu variabel <code>@{{1}}</code>, tunggu disetujui, lalu isi namanya di bawah.</p>
            <div>
                <label class="{{ $lbl }}" x-text="{ cloud: 'Access token (permanen)', fonnte: 'Token Fonnte', mpwa: 'API Key MPWA', wablas: 'Token Wablas', gowa: 'Password Basic Auth (jika ada)' }[provider]"></label>
                <input type="password" name="token" autocomplete="new-password" placeholder="{{ ($cfg['whatsapp']['has_token'] ?? false) ? '•••••••• (kosongkan jika tidak diganti)' : '' }}" class="{{ $input }}">
            </div>
            <div x-show="provider === 'wablas'" x-cloak>
                <label class="{{ $lbl }}">Secret Key Wablas <span class="font-normal text-slate-400">(jika ada)</span></label>
                <input type="password" name="secret" autocomplete="new-password" placeholder="{{ ($cfg['whatsapp']['has_secret'] ?? false) ? '•••••••• (kosongkan jika tidak diganti)' : '' }}" class="{{ $input }}">
            </div>
            <div x-show="provider === 'cloud'" x-cloak class="space-y-3">
                <div><label class="{{ $lbl }}">Phone number ID</label><input name="phone_number_id" value="{{ old('phone_number_id', $cfg['whatsapp']['phone_number_id'] ?? '') }}" class="{{ $input }}"></div>
                <div class="grid grid-cols-3 gap-2">
                    <div class="col-span-2"><label class="{{ $lbl }}">Nama template</label><input name="template" value="{{ old('template', $cfg['whatsapp']['template'] ?? 'notifikasi') }}" class="{{ $input }}"></div>
                    <div><label class="{{ $lbl }}">Bahasa</label><input name="language" value="{{ old('language', $cfg['whatsapp']['language'] ?? 'id') }}" class="{{ $input }}"></div>
                </div>
            </div>
            <button class="w-full py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan WhatsApp</button>
        </form>
        @endif
        @include('admin.notifications._test', ['channel' => 'whatsapp', 'placeholder' => '08xxxxxxxxxx'])
    </div>

    {{-- Telegram --}}
    <div class="bg-white rounded-2xl border border-slate-100 p-5">
        <div class="flex items-center justify-between">
            <h3 class="font-bold text-slate-800">Telegram</h3>
            <span class="text-xs font-semibold px-2 py-0.5 rounded-md {{ $ready['telegram'] ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $ready['telegram'] ? '@' . $cfg['telegram']['username'] : 'Belum diatur' }}</span>
        </div>
        @if($isOwner)
        <form action="{{ route('admin.notifications.channel', 'telegram') }}" method="POST" class="mt-4 space-y-3">
            @csrf @method('PUT')
            <p class="text-xs text-slate-500">Gratis. Di Telegram buka <b>@BotFather</b> → <code>/newbot</code>, beri nama (mis. "{{ $business->name }} Notifikasi"), lalu tempel token-nya di sini.</p>
            <div>
                <label class="{{ $lbl }}">Token bot</label>
                <input type="password" name="token" autocomplete="new-password" placeholder="{{ ($cfg['telegram']['has_token'] ?? false) ? '•••••••• (kosongkan jika tidak diganti)' : '123456:ABC-DEF…' }}" class="{{ $input }}">
            </div>
            <button class="w-full py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan & pasang bot</button>
        </form>
        @endif
        <p class="text-xs text-slate-500 mt-3">Penerima harus menekan tautan <b>Hubungkan Telegram</b> dulu: pegawai di halaman Profil, pelanggan dari tautan di halaman detail pelanggan.</p>
        @include('admin.notifications._test', ['channel' => 'telegram', 'placeholder' => 'Chat ID (mis. 123456789)'])
    </div>

    {{-- Email --}}
    <div class="bg-white rounded-2xl border border-slate-100 p-5">
        <div class="flex items-center justify-between">
            <h3 class="font-bold text-slate-800">Email</h3>
            <span class="text-xs font-semibold px-2 py-0.5 rounded-md {{ $ready['email'] ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $ready['email'] ? 'Aktif' : 'Belum diatur' }}</span>
        </div>
        @if($isOwner)
        <form action="{{ route('admin.notifications.channel', 'email') }}" method="POST" class="mt-4 space-y-3">
            @csrf @method('PUT')
            <p class="text-xs text-slate-500">Pakai SMTP email usaha Anda. Untuk Gmail: host <code>smtp.gmail.com</code>, port 587 TLS, dan <b>App Password</b> (bukan kata sandi Gmail biasa).</p>
            <div class="grid grid-cols-3 gap-2">
                <div class="col-span-2"><label class="{{ $lbl }}">Host SMTP</label><input name="host" value="{{ old('host', $cfg['email']['host'] ?? '') }}" placeholder="smtp.gmail.com" class="{{ $input }}"></div>
                <div><label class="{{ $lbl }}">Port</label><input name="port" value="{{ old('port', $cfg['email']['port'] ?? 587) }}" class="{{ $input }}"></div>
            </div>
            <div class="grid grid-cols-3 gap-2">
                <div class="col-span-2"><label class="{{ $lbl }}">Username</label><input name="username" value="{{ old('username', $cfg['email']['username'] ?? '') }}" autocomplete="off" class="{{ $input }}"></div>
                <div><label class="{{ $lbl }}">Enkripsi</label>
                    <select name="encryption" class="{{ $input }}">
                        @foreach(['tls' => 'TLS', 'ssl' => 'SSL', '' => 'Tanpa'] as $k => $v)<option value="{{ $k }}" @selected(old('encryption', $cfg['email']['encryption'] ?? 'tls') === $k)>{{ $v }}</option>@endforeach
                    </select>
                </div>
            </div>
            <div><label class="{{ $lbl }}">Password / App Password</label><input type="password" name="password" autocomplete="new-password" placeholder="{{ ($cfg['email']['has_password'] ?? false) ? '•••••••• (kosongkan jika tidak diganti)' : '' }}" class="{{ $input }}"></div>
            <div class="grid grid-cols-2 gap-2">
                <div><label class="{{ $lbl }}">Email pengirim</label><input name="from_address" value="{{ old('from_address', $cfg['email']['from_address'] ?? '') }}" class="{{ $input }}"></div>
                <div><label class="{{ $lbl }}">Nama pengirim</label><input name="from_name" value="{{ old('from_name', $cfg['email']['from_name'] ?? $business->name) }}" class="{{ $input }}"></div>
            </div>
            <button class="w-full py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan Email</button>
        </form>
        @endif
        @include('admin.notifications._test', ['channel' => 'email', 'placeholder' => 'alamat@email.com'])
    </div>
</div>

@unless($isOwner)
    <p class="mb-6 text-sm text-slate-500">Token & kata sandi kanal hanya bisa diatur oleh pemilik usaha. Anda tetap bisa mengatur event dan teks pesan di bawah.</p>
@endunless

{{-- ================= EVENT & TEKS ================= --}}
<form action="{{ route('admin.notifications.events') }}" method="POST" class="bg-white rounded-2xl border border-slate-100 p-5 mb-6">
    @csrf @method('PUT')
    <div class="flex flex-wrap items-end justify-between gap-3 mb-4">
        <div>
            <h3 class="font-bold text-slate-800">Kapan dikirim</h3>
            <p class="text-xs text-slate-500">Centang kanal per kejadian. Kanal yang belum diatur dilewati. Isi pesan diatur di <a href="{{ route('admin.notifications.templates') }}" class="font-semibold text-sky-700 hover:underline">Template Pesan</a>.</p>
        </div>
        <label class="text-xs text-slate-600">Jatuh tempo pelanggan tanpa masa aktif server: tanggal
            <input type="number" name="due_day" min="1" max="28" value="{{ $settings['due_day'] }}" class="w-16 ml-1 px-2 py-1 rounded-lg border-slate-200 text-sm"> tiap bulan</label>
    </div>

    {{-- Jeda WhatsApp --}}
    <div class="mb-4 rounded-xl bg-slate-50 p-4" x-data="{ min: {{ (int) $settings['wa_delay_min'] }}, max: {{ (int) $settings['wa_delay_max'] }} }">
        <div class="flex flex-wrap items-center gap-2 text-sm text-slate-700">
            <span class="font-semibold">Jeda antar pesan WhatsApp:</span>
            <input type="number" name="wa_delay_min" x-model.number="min" min="0" max="300" class="w-20 px-2 py-1 rounded-lg border-slate-200 text-sm">
            <span>sampai</span>
            <input type="number" name="wa_delay_max" x-model.number="max" min="0" max="300" class="w-20 px-2 py-1 rounded-lg border-slate-200 text-sm">
            <span>detik (acak)</span>
        </div>
        <p class="text-xs text-slate-500 mt-1.5">Pesan otomatis ke pelanggan dikirim satu per satu dengan jeda acak supaya nomor WhatsApp tidak dianggap spam / diblokir.
            <span x-show="max > 0">Perkiraan: 100 pesan selesai dalam ±<b x-text="Math.max(1, Math.round(100 * (min + max) / 2 / 60))"></b> menit.</span>
            <span x-show="max === 0" class="text-amber-700">Tanpa jeda: tidak disarankan untuk gateway tidak resmi.</span>
            Telegram & email tidak dijeda.</p>
    </div>

    <div class="divide-y divide-slate-100">
        @foreach($events as $key => $ev)
        <div class="py-3 flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-sm font-semibold text-slate-800">{{ $ev['label'] }}</p>
                <p class="text-xs text-slate-500">Untuk: {{ $ev['audience'] === 'customer' ? 'pelanggan' : collect($ev['audience'])->map(fn ($r) => ['owner' => 'pemilik', 'admin' => 'admin', 'teknisi' => 'teknisi', 'kolektor' => 'kolektor'][$r])->implode(', ') }}</p>
                <div class="flex flex-wrap gap-3 mt-2">
                    @foreach($labels as $ch => $chLabel)
                    <label class="inline-flex items-center gap-1.5 text-xs {{ $ready[$ch] ? 'text-slate-700' : 'text-slate-400' }}">
                        <input type="checkbox" name="events[{{ $key }}][{{ $ch }}]" value="1" @checked($settings['events'][$key][$ch] ?? false) class="rounded border-slate-300 text-sky-600">
                        {{ $chLabel }}
                    </label>
                    @endforeach
                </div>
            </div>
            <a href="{{ route('admin.notifications.templates') }}#{{ $key }}" class="text-xs font-semibold text-sky-700 hover:underline">Ubah teks pesan →</a>
        </div>
        @endforeach
    </div>

    <button class="mt-4 px-5 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Simpan pengaturan</button>
</form>

{{-- ================= RIWAYAT ================= --}}
<div class="bg-white rounded-2xl border border-slate-100 overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100">
        <h3 class="font-bold text-slate-800">Riwayat kirim (50 terakhir)</h3>
        <p class="text-xs text-slate-500">Pesan diproses dalam ±1 menit setelah kejadian.</p>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-xs text-slate-400 border-b border-slate-100">
                <tr>
                    <th class="px-4 py-2.5 font-semibold">Waktu</th>
                    <th class="px-4 py-2.5 font-semibold">Kejadian</th>
                    <th class="px-4 py-2.5 font-semibold">Kanal</th>
                    <th class="px-4 py-2.5 font-semibold">Penerima</th>
                    <th class="px-4 py-2.5 font-semibold">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse($logs as $log)
                <tr>
                    <td class="px-4 py-2.5 whitespace-nowrap text-slate-500">{{ $log->created_at->timezone('Asia/Jakarta')->format('d/m H:i') }}</td>
                    <td class="px-4 py-2.5 text-slate-700">{{ $events[$log->event]['label'] ?? (['test' => 'Pesan uji', 'manual' => 'Pesan manual', 'broadcast' => 'Broadcast'][$log->event] ?? $log->event) }}</td>
                    <td class="px-4 py-2.5 text-slate-600">{{ $labels[$log->channel] ?? $log->channel }}</td>
                    <td class="px-4 py-2.5 text-slate-600">{{ $log->recipient_name }} <span class="text-xs text-slate-400">{{ $log->recipient }}</span></td>
                    <td class="px-4 py-2.5">
                        <span class="px-2 py-0.5 rounded-md text-xs font-semibold {{ $statusTone[$log->status] ?? '' }}">{{ $statusLabel[$log->status] ?? $log->status }}</span>
                        @if($log->error)<div class="text-xs {{ $log->status === 'sent' ? 'text-amber-700' : 'text-rose-600' }} mt-0.5 max-w-xs">{{ $log->error }}</div>@endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">Belum ada notifikasi terkirim.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
