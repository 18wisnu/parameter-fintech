@extends('layouts.admin')

@section('content')
@include('partials.flash')

@php
    use App\Models\Customer;
    $st = $customer->displayStatus();
    $statusTone = ['active' => 'bg-emerald-50 text-emerald-700', 'isolated' => 'bg-amber-50 text-amber-700', 'inactive' => 'bg-slate-100 text-slate-500'];
    $serviceTypes = ['ppp' => 'PPPoE', 'hotspot' => 'Hotspot', 'dhcp' => 'DHCP', 'static' => 'Static'];
    $serviceStatus = ['active' => 'Aktif', 'pending' => 'Menunggu aktivasi', 'suspended' => 'Isolir', 'expired' => 'Habis masa aktif', 'inactive' => 'Nonaktif', 'terminated' => 'Berhenti'];
    $services = $remote['services'] ?? null;
    $fmtDate = fn ($d) => $d ? \Carbon\Carbon::parse($d)->locale('id')->translatedFormat('d M Y') : '—';
    $wa = $customer->phone ? preg_replace('/^0/', '62', preg_replace('/\D/', '', $customer->phone)) : null;
@endphp

@if($customer->isOutlet())<a href="{{ route('outlets.index') }}" class="text-sm text-slate-500 hover:text-slate-800">← Outlet</a>@else<a href="{{ route('customers.index') }}" class="text-sm text-slate-500 hover:text-slate-800">← Pelanggan</a>@endif

<div class="flex flex-wrap items-start justify-between gap-3 mt-2 mb-6">
    <div>
        <div class="flex items-center gap-2">
            <h2 class="text-2xl font-bold text-slate-800">{{ $customer->name }}</h2>
            <span class="px-2 py-0.5 rounded-md text-xs font-semibold {{ $statusTone[$st] }}">{{ Customer::STATUSES[$st] }}</span>
        </div>
        <p class="text-sm text-slate-500 font-mono">{{ $customer->displayCode() ?? 'Tanpa kode' }}</p>
    </div>
    @php
        $readyChannels = $customer->business ? \App\Services\Notify\Notifier::for($customer->business)->readyChannels() : [];
        $hasUnpaid = $invoices->contains('status', 'unpaid');
    @endphp
    <div class="flex items-center gap-2" x-data="{ kind: '{{ $hasUnpaid ? 'reminder' : 'custom' }}' }">
        @if(!$customer->isOutlet())
        <button type="button" @click="$refs.notifyDialog.showModal()" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-sm font-semibold text-emerald-700 hover:bg-emerald-50">Kirim Pesan</button>
        <dialog x-ref="notifyDialog" class="rounded-2xl p-0 w-full max-w-lg backdrop:bg-slate-900/40">
            <form action="{{ route('customers.notify', $customer) }}" method="POST" class="p-5 space-y-4">
                @csrf
                <div class="flex items-center justify-between">
                    <h3 class="font-bold text-slate-800">Kirim pesan ke {{ $customer->name }}</h3>
                    <button type="button" @click="$refs.notifyDialog.close()" class="text-slate-400 hover:text-slate-700 text-xl leading-none">&times;</button>
                </div>
                @if(!$readyChannels)
                    <p class="text-sm text-amber-700 bg-amber-50 rounded-xl px-3 py-2">Belum ada kanal yang diatur. Atur dulu di <a href="{{ route('admin.notifications.index') }}" class="underline font-semibold">halaman Notifikasi</a>.</p>
                @else
                <div class="space-y-2 text-sm text-slate-700">
                    <label class="flex items-center gap-2 {{ $hasUnpaid ? '' : 'opacity-50' }}"><input type="radio" name="kind" value="reminder" x-model="kind" @disabled(!$hasUnpaid) class="text-sky-600"> Pengingat tagihan belum bayar</label>
                    <label class="flex items-center gap-2 {{ $hasUnpaid ? '' : 'opacity-50' }}"><input type="radio" name="kind" value="invoice" x-model="kind" @disabled(!$hasUnpaid) class="text-sky-600"> Kirim ulang tagihan</label>
                    <label class="flex items-center gap-2"><input type="radio" name="kind" value="custom" x-model="kind" class="text-sky-600"> Pesan bebas</label>
                    @unless($hasUnpaid)<p class="text-xs text-slate-400">Tidak ada tagihan belum bayar, jadi hanya pesan bebas yang tersedia.</p>@endunless
                    <p x-show="kind !== 'custom'" class="text-xs text-slate-400">Memakai template di menu Template Pesan, untuk tagihan belum bayar yang paling lama.</p>
                </div>
                <div x-show="kind === 'custom'" x-cloak class="space-y-2">
                    <textarea name="message" rows="6" maxlength="3000" class="w-full px-3 py-2 rounded-xl border-slate-200 text-sm" placeholder="Halo {nama}, …"></textarea>
                    <p class="text-[11px] text-slate-400">Bisa memakai {nama}, {id_pelanggan}, {paket}, {usaha}, {link_portal}, {info_bayar}. *tebal* dan _miring_ didukung.</p>
                </div>
                <div class="flex flex-wrap gap-4 text-sm text-slate-700">
                    @foreach($readyChannels as $ch)
                    <label class="inline-flex items-center gap-2"><input type="checkbox" name="channels[]" value="{{ $ch }}" @checked($ch === 'whatsapp' || count($readyChannels) === 1) class="rounded border-slate-300 text-sky-600"> {{ \App\Services\Notify\Channels::LABELS[$ch] }}</label>
                    @endforeach
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="$refs.notifyDialog.close()" class="px-4 py-2 rounded-xl border border-slate-200 text-sm font-semibold text-slate-600">Batal</button>
                    <button class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold">Kirim</button>
                </div>
                @endif
            </form>
        </dialog>
        @endif
        <a href="{{ route('customers.edit', $customer) }}" class="px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-sm font-semibold">Edit</a>
        <form method="POST" action="{{ route('customers.destroy', $customer) }}" onsubmit="return confirm('Hapus pelanggan ini dari aplikasi? Riwayat tagihannya ikut terhapus.{{ $customer->isLinked() ? ' Data di server jaringan tidak ikut terhapus.' : '' }}')">
            @csrf @method('DELETE')
            <button class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-sm font-semibold text-rose-600 hover:bg-rose-50">Hapus</button>
        </form>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-4">
    {{-- Profil --}}
    <div class="bg-white rounded-2xl border border-slate-100 p-5">
        <h3 class="font-semibold text-slate-800 mb-4">Profil</h3>
        <dl class="space-y-3 text-sm">
            <div>
                <dt class="text-xs text-slate-400">Telepon / WhatsApp</dt>
                <dd class="text-slate-700">
                    {{ $customer->phone ?: '—' }}
                    @if($wa)<a href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener" class="ml-1 text-emerald-600 text-xs font-semibold hover:underline">Chat</a>@endif
                </dd>
            </div>
            <div><dt class="text-xs text-slate-400">Email</dt><dd class="text-slate-700 break-all">{{ $customer->email ?: '—' }}</dd></div>
            @if(!$customer->isOutlet())
            @php $portalUrl = $customer->portalUrl(); @endphp
            <div x-data="{ copied: false }">
                <dt class="text-xs text-slate-400">Portal Pelanggan</dt>
                <dd class="text-slate-700 text-xs">
                    <span class="text-slate-500">Tautan pribadi untuk cek tagihan tanpa kode.</span>
                    <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                        <button type="button" @click="navigator.clipboard.writeText(@js($portalUrl)); copied = true" class="text-sky-700 font-semibold hover:underline" x-text="copied ? 'Tautan disalin' : 'Salin tautan'"></button>
                        @if($wa)<a href="https://wa.me/{{ $wa }}?text={{ rawurlencode('Cek tagihan & cara bayar internet ' . ($customer->business->name ?? '') . ' di: ' . $portalUrl) }}" target="_blank" rel="noopener" class="text-emerald-600 font-semibold hover:underline">Kirim via WA</a>@endif
                        <form action="{{ route('customers.portal.reset', $customer) }}" method="POST" onsubmit="return confirm('Buat tautan baru? Tautan lama tidak bisa dipakai lagi.')">
                            @csrf
                            <button class="text-slate-400 hover:text-rose-600 font-semibold">Buat tautan baru</button>
                        </form>
                    </div>
                </dd>
            </div>
            <div x-data="{ pw: '', open: false }">
                <dt class="text-xs text-slate-400">Login portal (nomor HP + password)</dt>
                <dd class="text-xs text-slate-700">
                    @if(session('portal_password_plain'))
                        @php
                            $loginText = "Login Portal Pelanggan " . ($customer->business->name ?? '') . "\n" . route('portal.index')
                                . "\nNomor HP: " . $customer->phone . "\nPassword: " . session('portal_password_plain') . "\n\nSilakan ganti password setelah masuk.";
                        @endphp
                        <div class="mt-1 p-2 rounded-lg bg-emerald-50 text-emerald-800">
                            Password: <b class="font-mono">{{ session('portal_password_plain') }}</b> (hanya ditampilkan sekali)
                            @if($wa)<a href="https://wa.me/{{ $wa }}?text={{ rawurlencode($loginText) }}" target="_blank" rel="noopener" class="block mt-1 font-semibold text-emerald-700 hover:underline">Kirim info login via WA →</a>@endif
                        </div>
                    @elseif(!$customer->phone)
                        <span class="text-amber-700">Isi nomor HP pelanggan dulu — nomor HP dipakai sebagai username.</span>
                    @else
                        <span class="{{ $customer->portal_password ? 'text-emerald-700 font-semibold' : 'text-slate-500' }}">{{ $customer->portal_password ? 'Password sudah diatur' : 'Belum ada password' }}</span>
                        <button type="button" @click="open = !open" class="ml-1 text-sky-700 font-semibold hover:underline" x-text="open ? 'Batal' : @js($customer->portal_password ? 'Ganti' : 'Atur password')"></button>
                    @endif
                    <form x-show="open" x-cloak action="{{ route('customers.portal.password', $customer) }}" method="POST" class="mt-2 flex gap-1.5">
                        @csrf @method('PUT')
                        <input name="portal_password" x-model="pw" required minlength="6" maxlength="100" placeholder="min. 6 karakter" class="flex-1 min-w-0 px-2 py-1.5 rounded-lg border-slate-200 text-xs font-mono">
                        <button type="button" @click="pw = String(Math.floor(100000 + Math.random() * 900000))" class="px-2 py-1.5 rounded-lg border border-slate-200 text-xs font-semibold text-slate-600" title="Buat 6 angka acak">Acak</button>
                        <button class="px-2.5 py-1.5 rounded-lg bg-sky-600 text-white text-xs font-semibold">Simpan</button>
                    </form>
                    @error('portal_password')<p class="mt-1 text-rose-600">{{ $message }}</p>@enderror
                    @if($customer->portal_password && !session('portal_password_plain'))
                    <form x-show="open" x-cloak action="{{ route('customers.portal.password', $customer) }}" method="POST" class="mt-1" onsubmit="return confirm('Hapus password portal? Pelanggan hanya bisa masuk lewat tautan atau kode WhatsApp.')">
                        @csrf @method('PUT')
                        <input type="hidden" name="remove" value="1">
                        <button class="text-slate-400 hover:text-rose-600 font-semibold">Hapus password</button>
                    </form>
                    @endif
                </dd>
            </div>
            @endif
            @php $tgLink = $customer->business ?\App\Services\Notify\Notifier::for($customer->business)->telegramLink('c', $customer->id) : null; @endphp
            @if($tgLink)
            <div x-data="{ copied: false }">
                <dt class="text-xs text-slate-400">Telegram</dt>
                <dd class="text-slate-700">
                    @if($customer->telegram_chat_id)
                        <span class="text-emerald-700 text-xs font-semibold">Terhubung</span>
                    @else
                        <span class="text-xs text-slate-500">Belum terhubung</span>
                        <button type="button" @click="navigator.clipboard.writeText(@js($tgLink)); copied = true" class="ml-1 text-sky-700 text-xs font-semibold hover:underline" x-text="copied ? 'Tautan disalin' : 'Salin tautan'"></button>
                        @if($wa)<a href="https://wa.me/{{ $wa }}?text={{ rawurlencode('Hubungkan notifikasi tagihan ' . $customer->business->name . ' ke Telegram Anda: ' . $tgLink) }}" target="_blank" rel="noopener" class="ml-1 text-emerald-600 text-xs font-semibold hover:underline">Kirim via WA</a>@endif
                    @endif
                </dd>
            </div>
            @endif
            <div>
                <dt class="text-xs text-slate-400">Alamat</dt>
                <dd class="text-slate-700">{{ $customer->address ?: '—' }}
                    @if($customer->mapUrl())<a href="{{ $customer->mapUrl() }}" target="_blank" rel="noopener" class="block text-sky-600 text-xs font-semibold hover:underline mt-1">Lihat lokasi di peta</a>@endif
                </dd>
            </div>
            @if($customer->entity_name)
            <div><dt class="text-xs text-slate-400">Reseller / Outlet</dt><dd class="text-slate-700">{{ $customer->entity_name }}</dd></div>
            @endif
            <div><dt class="text-xs text-slate-400">Petugas aktivasi</dt><dd class="text-slate-700">{{ $customer->activatedBy->name ?? '—' }}</dd></div>
            @if($customer->notes)
            <div><dt class="text-xs text-slate-400">Catatan</dt><dd class="text-slate-700 whitespace-pre-line">{{ $customer->notes }}</dd></div>
            @endif
            <div><dt class="text-xs text-slate-400">Terdaftar</dt><dd class="text-slate-700">{{ $fmtDate($customer->created_at) }}</dd></div>
        </dl>
    </div>

    {{-- Layanan --}}
    <div class="bg-white rounded-2xl border border-slate-100 p-5 lg:col-span-2">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold text-slate-800">Layanan Internet</h3>
            @if(!empty($remote['open_tickets_count']))
                <a href="{{ route('network.tickets.index', ['search' => $customer->displayCode()]) }}" class="text-xs font-semibold text-amber-700 bg-amber-50 px-2 py-1 rounded-md">{{ $remote['open_tickets_count'] }} tiket gangguan terbuka</a>
            @endif
        </div>

        @if($remoteError)
            <p class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-4">Detail layanan dari server belum bisa dimuat ({{ $remoteError }}). Menampilkan data terakhir yang tersimpan.</p>
        @endif

        @if($services)
            <div class="space-y-3">
            @foreach($services as $s)
                <div class="border border-slate-100 rounded-xl p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                        <div class="flex items-center gap-2">
                            <span class="w-2 h-2 rounded-full {{ !empty($s['is_online']) ? 'bg-emerald-500' : 'bg-slate-300' }}" title="{{ !empty($s['is_online']) ? 'Online' : 'Offline' }}"></span>
                            <span class="font-mono font-semibold text-slate-800">{{ $s['username'] ?? '—' }}</span>
                            <span class="text-xs text-slate-400">{{ $serviceTypes[$s['service_type'] ?? ''] ?? ($s['service_type'] ?? '') }}</span>
                        </div>
                        <span class="text-xs font-semibold text-slate-600">{{ $serviceStatus[$s['status'] ?? ''] ?? ($s['status'] ?? '—') }}</span>
                    </div>
                    <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                        <div><dt class="text-xs text-slate-400">Paket</dt><dd class="text-slate-700">{{ $s['product_name'] ?? '—' }}<div class="text-xs text-slate-400">{{ $s['bandwidth_name'] ?? '' }}</div></dd></div>
                        <div><dt class="text-xs text-slate-400">Harga</dt><dd class="text-slate-700">Rp {{ number_format($s['price'] ?? 0, 0, ',', '.') }}<div class="text-xs text-slate-400">{{ Customer::BILLING_TYPES[$s['billing_type'] ?? ''] ?? '' }} · {{ Customer::BILLING_CYCLES[$s['billing_cycle'] ?? ''] ?? '' }}</div></dd></div>
                        @if(count($services) > 1)<div><dt class="text-xs text-slate-400">Aktif sampai</dt><dd class="text-slate-700">{{ $fmtDate($s['expiry_date'] ?? null) }}</dd></div>@endif
                        <div><dt class="text-xs text-slate-400">Area / ODP</dt><dd class="text-slate-700">{{ $s['area_name'] ?? '—' }}<div class="text-xs text-slate-400">{{ $s['odp_name'] ?? '' }}</div></dd></div>
                        @if(!empty($s['ip_address']) || !empty($s['mac_address']))
                        <div class="col-span-2"><dt class="text-xs text-slate-400">IP / MAC</dt><dd class="text-slate-700 font-mono text-xs">{{ $s['ip_address'] ?? '—' }} · {{ $s['mac_address'] ?? '—' }}</dd></div>
                        @endif
                    </dl>
                </div>
            @endforeach
            </div>
        @else
            <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                <div><dt class="text-xs text-slate-400">Jenis</dt><dd class="text-slate-700">{{ Customer::TYPES[$customer->type] ?? '—' }}</dd></div>
                <div><dt class="text-xs text-slate-400">Paket</dt><dd class="text-slate-700">{{ $customer->product_name ?: '—' }}<div class="text-xs text-slate-400">{{ $customer->bandwidth }}</div></dd></div>
                <div><dt class="text-xs text-slate-400">Harga / bulan</dt><dd class="text-slate-700">Rp {{ number_format($customer->package_fee, 0, ',', '.') }}</dd></div>
                @if($customer->mixradius_username)
                <div><dt class="text-xs text-slate-400">Username</dt><dd class="text-slate-700 font-mono">{{ $customer->mixradius_username }}</dd></div>
                @endif
            </dl>
        @endif

        @if(!$customer->isOutlet())
        <dl class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm mt-4">
            @foreach($term as $label => [$value, $note])
            <div class="rounded-xl bg-slate-50 px-3 py-2.5">
                <dt class="text-xs text-slate-500">{{ $label }}</dt>
                <dd class="font-bold text-slate-800">{{ $value }}@if($note)<span class="block text-xs font-normal text-slate-500">{{ $note }}</span>@endif</dd>
            </div>
            @endforeach
        </dl>
        @if($hasUsage)
        <div class="mt-3" x-data="{ html: '<p class=&quot;text-xs text-slate-500 py-6 text-center&quot;>Memuat pemakaian data…</p>' }"
             x-init="fetch(@js(route('customers.usage', $customer))).then(r => r.ok ? r.text() : Promise.reject()).then(t => html = t).catch(() => html = '<p class=&quot;text-xs text-slate-500&quot;>Pemakaian data belum bisa dimuat. Muat ulang halaman untuk mencoba lagi.</p>')"
             x-html="html"></div>
        @endif
        @endif

        <p class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-500 mt-4 pt-3 border-t border-slate-100">
            <span>Kolektor: <b class="font-semibold text-slate-600">{{ $customer->collector->name ?? '—' }}</b></span>
            <span>Diskon / bulan: <b class="font-semibold text-slate-600">{{ $customer->discount > 0 ? 'Rp ' . number_format($customer->discount, 0, ',', '.') : '—' }}</b></span>
            <span>Biaya pasang: <b class="font-semibold text-slate-600">{{ $customer->installation_fee > 0 ? 'Rp ' . number_format($customer->installation_fee, 0, ',', '.') . ($customer->installation_billed ? ' (sudah ditagih)' : ' (belum ditagih)') : '—' }}</b></span>
            @if($customer->start_date)<span>Mulai berlangganan: <b class="font-semibold text-slate-600">{{ $fmtDate($customer->start_date) }}</b></span>@endif
        </p>
    </div>
</div>

@if($outlet)
    @include('admin.outlets._packages')
@endif

{{-- Tagihan --}}
<div class="bg-white rounded-2xl border border-slate-100 overflow-hidden">
    <div class="flex items-center justify-between px-5 py-4 border-b border-slate-50">
        <h3 class="font-semibold text-slate-800">Riwayat Tagihan</h3>
        <a href="{{ route('invoices.index', ['search' => $customer->displayCode() ?: $customer->name]) }}" class="text-sm text-sky-600 font-semibold hover:underline">Semua tagihan</a>
    </div>
    <table class="w-full text-sm">
        <tbody class="divide-y divide-slate-50">
        @forelse($invoices as $inv)
            <tr>
                <td class="px-5 py-3">
                    <div class="text-slate-700">{{ \Carbon\Carbon::parse($inv->period_date)->locale('id')->translatedFormat('F Y') }}</div>
                    <div class="text-xs text-slate-400 font-mono">{{ $inv->invoice_number }}</div>
                </td>
                <td class="px-5 py-3 text-right font-semibold text-slate-800 whitespace-nowrap">Rp {{ number_format($inv->amount, 0, ',', '.') }}</td>
                <td class="px-5 py-3">
                    @php $lbl = ['paid' => ['Lunas', 'bg-emerald-50 text-emerald-700'], 'void' => ['Lunas di server', 'bg-slate-100 text-slate-600']][$inv->status] ?? ['Belum bayar', 'bg-rose-50 text-rose-700']; @endphp
                    <span class="px-2 py-0.5 rounded-md text-xs font-semibold {{ $lbl[1] }}">{{ $lbl[0] }}</span>
                </td>
                <td class="px-5 py-3 text-right whitespace-nowrap">
                    <span class="mr-3">@include('admin.invoices._notify_menu', ['inv' => $inv])</span>
                    <a href="{{ route('invoices.print', $inv->id) }}" target="_blank" class="text-sm text-slate-500 hover:text-slate-800 font-semibold">A4</a>
                    <a href="{{ route('invoices.print', ['id' => $inv->id, 'format' => 'pos']) }}" target="_blank" class="ml-3 text-sm text-slate-500 hover:text-slate-800 font-semibold">POS</a>
                </td>
            </tr>
        @empty
            <tr><td class="px-5 py-10 text-center text-slate-400">Belum ada tagihan.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
