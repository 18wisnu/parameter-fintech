<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Broadcast;
use App\Models\Business;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Notify\Channels;
use App\Services\Notify\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Broadcast: satu pesan ke banyak pelanggan dan/atau outlet voucher (gangguan massal, maintenance, promo, info stok).
 * Pesan masuk antrean biasa dengan jeda WhatsApp, tercatat di riwayat, dan sisa antrean bisa dibatalkan.
 */
class BroadcastController extends Controller
{
    public const MAX_RECIPIENTS = 5000;

    /** Sasaran broadcast => sebutan penerima di layar. */
    public const AUDIENCES = ['customer' => 'pelanggan', 'outlet' => 'outlet', 'all' => 'pelanggan & outlet'];

    /** Variabel yang tidak punya isi untuk outlet (tanpa paket, tagihan, dan portal). */
    private const CUSTOMER_ONLY_VARS = ['id_pelanggan', 'paket', 'link_portal'];

    private function business(): Business
    {
        return Business::findOrFail(auth()->user()->current_business_id);
    }

    /** Filter penerima dari form (nilai tak dikenal diabaikan). */
    private function filters(Request $request): array
    {
        $audience = is_string($request->input('audience')) && isset(self::AUDIENCES[$request->input('audience')]) ? $request->input('audience') : 'customer';
        if ($audience !== 'customer') {
            // Outlet tidak punya isolir, tagihan, paket, atau kolektor: hanya status yang berlaku
            return [
                'audience' => $audience,
                'status' => in_array($request->input('status'), ['all', 'active', 'inactive'], true) ? $request->input('status') : 'active',
                'billing' => 'all', 'package' => '', 'collector' => '',
            ];
        }

        return [
            'audience' => $audience,
            'status' => in_array($request->input('status'), ['all', 'active', 'isolated', 'inactive'], true) ? $request->input('status') : 'active',
            'billing' => in_array($request->input('billing'), ['all', 'unpaid', 'paid'], true) ? $request->input('billing') : 'all',
            'package' => mb_substr(trim((string) $request->input('package')), 0, 255),
            'collector' => preg_match('/^(none|\d+)$/', (string) $request->input('collector')) ? (string) $request->input('collector') : '',
        ];
    }

    private function recipientsQuery(array $f): Builder
    {
        if ($f['audience'] !== 'customer') {
            $q = Customer::query()->when($f['audience'] === 'outlet', fn ($w) => $w->outlets());

            return match ($f['status']) {
                'active' => $q->where('status', '!=', 'inactive'),
                'inactive' => $q->where('status', 'inactive'),
                default => $q,
            };
        }

        $q = Customer::query()->subscribers();

        match ($f['status']) {
            'active' => $q->where('status', '!=', 'inactive')->where('is_isolated', false)->where('status', '!=', 'isolated'),
            'isolated' => $q->where('status', '!=', 'inactive')->where(fn ($w) => $w->where('is_isolated', true)->orWhere('status', 'isolated')),
            'inactive' => $q->where('status', 'inactive'),
            default => null,
        };
        if ($f['billing'] === 'unpaid') {
            $q->whereHas('invoices', fn ($i) => $i->where('status', 'unpaid'));
        } elseif ($f['billing'] === 'paid') {
            $q->whereDoesntHave('invoices', fn ($i) => $i->where('status', 'unpaid'));
        }
        if ($f['package'] !== '') {
            $q->where('product_name', $f['package']);
        }
        if ($f['collector'] === 'none') {
            $q->whereNull('collector_id');
        } elseif ($f['collector'] !== '') {
            $q->where('collector_id', (int) $f['collector']);
        }

        return $q;
    }

    /** Hitung penerima per kanal (yang punya nomor / chat Telegram / email), plus outlet yang nomornya masih kosong. */
    private function counts(array $f): array
    {
        $q = $this->recipientsQuery($f);

        return [
            'total' => (clone $q)->count(),
            'whatsapp' => (clone $q)->whereNotNull('phone')->where('phone', '!=', '')->count(),
            'telegram' => (clone $q)->whereNotNull('telegram_chat_id')->count(),
            'email' => (clone $q)->whereNotNull('email')->where('email', '!=', '')->count(),
            'no_phone' => $f['audience'] === 'customer' ? [] : (clone $q)->outlets()
                ->where(fn ($w) => $w->whereNull('phone')->orWhere('phone', ''))->orderBy('name')->limit(20)->get(['id', 'name'])
                ->map(fn ($o) => ['name' => $o->name, 'url' => route('customers.edit', $o->id)])->all(),
        ];
    }

    public function index(Request $request)
    {
        $business = $this->business();
        $notifier = Notifier::for($business);
        // Setelah validasi gagal, pilihan penerima harus tetap sama (jangan kembali ke "Pelanggan")
        if ($old = array_intersect_key((array) $request->old(), array_flip(['audience', 'status', 'billing', 'package', 'collector']))) {
            $request->merge($old);
        }
        $filters = $this->filters($request);

        $broadcasts = Broadcast::with('user:id,name')->latest('id')->limit(20)->get();
        $stats = NotificationLog::where('business_id', $business->id)->whereIn('broadcast_id', $broadcasts->pluck('id'))
            ->selectRaw('broadcast_id, status, COUNT(*) as n')->groupBy('broadcast_id', 'status')->get()
            ->groupBy('broadcast_id')->map(fn ($rows) => $rows->pluck('n', 'status'));

        return view('admin.notifications.broadcast', [
            'business' => $business,
            'ready' => $notifier->readyChannels(),
            'filters' => $filters,
            'counts' => $this->counts($filters),
            'packages' => Customer::query()->subscribers()->whereNotNull('product_name')->where('product_name', '!=', '')->distinct()->orderBy('product_name')->pluck('product_name'),
            'collectors' => User::membersOf($business->id, ['kolektor'])->orderBy('users.name')->get(['users.id', 'users.name']),
            'delay' => $notifier->waDelay(),
            'vars' => Notifier::CUSTOMER_VARS,
            'customerOnlyVars' => self::CUSTOMER_ONLY_VARS,
            'audiences' => self::AUDIENCES,
            'sample' => ['usaha' => $business->name, 'info_bayar' => $notifier->paymentInfo(),
                'link_portal' => ($business->portalBaseUrl() ?? rtrim((string) config('app.url'), '/')) . '/p/Xy7…'] + Notifier::SAMPLE,
            'broadcasts' => $broadcasts,
            'stats' => $stats,
        ]);
    }

    /** Jumlah penerima untuk filter (dipanggil saat filter diubah). */
    public function count(Request $request)
    {
        return response()->json($this->counts($this->filters($request)));
    }

    public function store(Request $request)
    {
        $business = $this->business();
        $notifier = Notifier::for($business);
        $ready = $notifier->readyChannels();

        $data = $request->validate([
            'message' => 'required|string|max:3000',
            'subject' => 'nullable|string|max:200',
            'channels' => 'required|array|min:1',
            'channels.*' => 'in:' . implode(',', $ready ?: ['-']),
            'banner' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:1024',
        ], [
            'channels.required' => 'Pilih minimal satu kanal pengiriman.',
            'channels.*.in' => 'Kanal yang dipilih belum diatur di halaman Notifikasi.',
            'banner.max' => 'Ukuran banner maksimal 1 MB.',
        ]);

        $filters = $this->filters($request);
        $noun = self::AUDIENCES[$filters['audience']];
        if ($filters['audience'] !== 'customer') {
            $text = $data['message'] . ($data['subject'] ?? '');
            $bad = array_filter(self::CUSTOMER_ONLY_VARS, fn ($v) => str_contains($text, '{' . $v . '}'));
            if ($bad) {
                return back()->withInput()->with('error', 'Variabel {' . implode('}, {', $bad) . '} hanya berlaku untuk pelanggan. Hapus dari pesan, atau kirim ke Pelanggan saja.');
            }
        }
        $customers = $this->recipientsQuery($filters)->orderBy('name')->get();
        if ($customers->isEmpty()) {
            return back()->withInput()->with('error', "Tidak ada {$noun} yang cocok dengan filter.");
        }
        if ($customers->count() > self::MAX_RECIPIENTS) {
            return back()->withInput()->with('error', 'Penerima terlalu banyak (' . $customers->count() . '). Persempit filter, maksimal ' . self::MAX_RECIPIENTS . ' penerima per broadcast.');
        }

        $broadcast = Broadcast::create([
            'business_id' => $business->id,
            'user_id' => auth()->id(),
            'subject' => $data['subject'] ?? null,
            'message' => $data['message'],
            'image' => $request->hasFile('banner') ? $request->file('banner')->store("banners/{$business->id}/broadcast", 'public') : null,
            'channels' => array_values($data['channels']),
            'filters' => $filters,
            'recipients' => $customers->count(),
        ]);

        $queued = $notifier->broadcast($broadcast, $customers);
        $broadcast->update(['queued' => $queued]);

        if ($queued === 0) {
            return redirect()->route('admin.broadcast.index')->with('error', "Tidak ada pesan yang diantrekan: {$noun} terpilih belum punya nomor WhatsApp / Telegram / email untuk kanal yang dipilih.");
        }

        $msg = "Broadcast diantrekan: {$queued} pesan ke {$customers->count()} {$noun}.";
        if (in_array('whatsapp', $broadcast->channels, true)) {
            [$min, $max] = $notifier->waDelay();
            $minutes = (int) ceil($queued * (($min + $max) / 2) / 60);
            $msg .= $minutes > 1 ? " WhatsApp dikirim bertahap, perkiraan selesai ±{$minutes} menit." : '';
        }

        return redirect()->route('admin.broadcast.index')->with('success', $msg);
    }

    /** Batalkan pesan yang belum terkirim. Pesan yang sudah terkirim tidak bisa ditarik. */
    public function cancel(Broadcast $broadcast)
    {
        $n = NotificationLog::where('business_id', $broadcast->business_id)->where('broadcast_id', $broadcast->id)
            ->where('status', 'queued')->update(['status' => 'cancelled', 'error' => 'Dibatalkan oleh ' . auth()->user()->name]);
        $broadcast->update(['cancelled_at' => now()]);
        Notifier::for($this->business())->resetWhatsappSlot();

        return back()->with('success', "{$n} pesan yang belum terkirim dibatalkan.");
    }
}
