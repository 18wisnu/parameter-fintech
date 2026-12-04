<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\NotificationLog;
use App\Services\Notify\Channels;
use App\Services\Notify\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Pengaturan notifikasi otomatis. Pemilik & admin mengatur event dan teks pesan;
 * kredensial kanal (token WhatsApp/Telegram, SMTP) khusus pemilik, sama seperti API Integrasi.
 */
class NotificationSettingsController extends Controller
{
    private function business(): Business
    {
        return Business::findOrFail(auth()->user()->current_business_id);
    }

    private function ensureOwner(): void
    {
        if (auth()->user()->roleIn(auth()->user()->current_business_id) !== 'owner') {
            abort(403, 'Kredensial notifikasi hanya bisa diatur oleh pemilik usaha.');
        }
    }

    public function index()
    {
        $business = $this->business();
        $channels = new Channels($business);
        $cfg = (array) ($business->notification_channels ?? []);

        // Rahasia tidak pernah dikirim ke halaman; hanya status "sudah diisi"
        $masked = [
            'whatsapp' => Arr::only($cfg['whatsapp'] ?? [], ['provider', 'url', 'sender', 'username', 'device', 'phone_number_id', 'template', 'language']) + ['has_token' => filled($cfg['whatsapp']['token'] ?? null), 'has_secret' => filled($cfg['whatsapp']['secret'] ?? null)],
            'telegram' => ['username' => $cfg['telegram']['username'] ?? null, 'has_token' => filled($cfg['telegram']['token'] ?? null)],
            'email' => Arr::only($cfg['email'] ?? [], ['host', 'port', 'encryption', 'username', 'from_address', 'from_name']) + ['has_password' => filled($cfg['email']['password'] ?? null)],
        ];

        return view('admin.notifications.index', [
            'business' => $business,
            'cfg' => $masked,
            'ready' => collect(Notifier::CHANNELS)->mapWithKeys(fn ($c) => [$c => $channels->ready($c)])->all(),
            'settings' => Notifier::for($business)->settings(),
            'events' => Notifier::EVENTS,
            'notifier' => Notifier::for($business),
            'isOwner' => auth()->user()->roleIn($business->id) === 'owner',
            'logs' => NotificationLog::where('business_id', $business->id)->latest('id')->limit(50)->get(),
            'stats' => NotificationLog::where('business_id', $business->id)->where('created_at', '>=', now()->subDays(30))
                ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    /** Simpan kredensial satu kanal (khusus pemilik). Kolom rahasia yang dikosongkan = tidak diubah. */
    public function updateChannel(Request $request, string $channel)
    {
        $this->ensureOwner();
        abort_unless(in_array($channel, Notifier::CHANNELS, true), 404);
        $business = $this->business();
        $all = (array) ($business->notification_channels ?? []);
        $old = (array) ($all[$channel] ?? []);

        if ($request->boolean('disable')) {
            unset($all[$channel]);
            $business->forceFill(['notification_channels' => $all])->save();

            return back()->with('success', Channels::LABELS[$channel] . ' dinonaktifkan.');
        }

        $keep = fn (string $key) => filled($request->input($key)) ? trim($request->input($key)) : ($old[$key] ?? null);

        if ($channel === 'whatsapp') {
            $data = $request->validate([
                'provider' => 'required|in:' . implode(',', array_keys(Channels::WA_PROVIDERS)),
                'token' => 'nullable|string|max:1000',
                'url' => 'required_if:provider,mpwa,wablas,gowa|nullable|url:http,https|max:255',
                'username' => 'nullable|string|max:100',
                'device' => 'nullable|string|max:100',
                'secret' => 'nullable|string|max:255',
                'sender' => 'required_if:provider,mpwa|nullable|string|max:20',
                'phone_number_id' => 'required_if:provider,cloud|nullable|string|max:64',
                'template' => 'required_if:provider,cloud|nullable|string|max:100',
                'language' => 'nullable|string|max:10',
            ]);
            $new = [
                'provider' => $data['provider'],
                'token' => $keep('token'),
                'url' => filled($data['url'] ?? null) ? rtrim(trim($data['url']), '/') : null,
                'sender' => Channels::normalizePhone($data['sender'] ?? null),
                'secret' => $data['provider'] === 'wablas' ? $keep('secret') : null,
                'username' => $data['provider'] === 'gowa' ? (trim($data['username'] ?? '') ?: null) : null,
                'device' => $data['provider'] === 'gowa' ? (trim($data['device'] ?? '') ?: null) : null,
                'phone_number_id' => $data['phone_number_id'] ?? null,
                'template' => $data['template'] ?? null,
                'language' => ($data['language'] ?? null) ?: 'id',
            ];
            // Go-WhatsApp boleh tanpa Basic Auth (server di jaringan sendiri)
            if (blank($new['token']) && $new['provider'] !== 'gowa') {
                return back()->withInput()->withErrors(['token' => 'Token / API key WhatsApp wajib diisi.']);
            }
            if ($new['provider'] === 'mpwa' && !$new['sender']) {
                return back()->withInput()->withErrors(['sender' => 'Nomor pengirim MPWA tidak valid.']);
            }
        } elseif ($channel === 'telegram') {
            $request->validate(['token' => 'nullable|string|max:200']);
            $new = [
                'token' => $keep('token'),
                'secret' => $old['secret'] ?? Str::random(40),
                'username' => $old['username'] ?? null,
            ];
            if (blank($new['token'])) {
                return back()->withInput()->withErrors(['token' => 'Token bot Telegram wajib diisi.']);
            }

            // Cek token & pasang webhook
            $probe = clone $business;
            $probe->notification_channels = array_merge($all, ['telegram' => $new]);
            try {
                $new['username'] = (new Channels($probe))->setupTelegram(route('telegram.webhook', $business), $new['secret']);
            } catch (\RuntimeException $e) {
                return back()->withInput()->with('error', 'Bot Telegram belum bisa dipasang: ' . $e->getMessage());
            }
        } else {
            $data = $request->validate([
                'host' => 'required|string|max:255',
                'port' => 'required|integer|min:1|max:65535',
                'encryption' => 'nullable|in:tls,ssl',
                'username' => 'nullable|string|max:255',
                'password' => 'nullable|string|max:255',
                'from_address' => 'required|email|max:255',
                'from_name' => 'nullable|string|max:100',
            ]);
            $new = Arr::except($data, ['password']) + ['password' => $keep('password')];
        }

        // Alamat gateway / SMTP tidak boleh mengarah ke jaringan internal server (kecuali diizinkan)
        $target = match (true) {
            $channel === 'whatsapp' && in_array($new['provider'], ['mpwa', 'wablas', 'gowa'], true) => ['url', $new['url']],
            $channel === 'email' => ['host', $new['host']],
            default => null,
        };
        if ($target && filled($target[1])) {
            try {
                \App\Support\NetworkGuard::check($target[1], $business->allowsPrivateNetwork());
            } catch (\RuntimeException $e) {
                return back()->withInput()->withErrors([$target[0] => $e->getMessage()]);
            }
        }

        $all[$channel] = $new;
        $business->forceFill(['notification_channels' => $all])->save();

        $msg = Channels::LABELS[$channel] . ' tersimpan.';
        if ($channel === 'telegram') {
            $msg .= ' Bot @' . $new['username'] . ' siap. Pegawai menghubungkan Telegram dari halaman Profil; pelanggan lewat tautan di halaman pelanggan.';
        }

        return back()->with('success', $msg . ' Coba kirim pesan uji.');
    }

    public function test(Request $request, string $channel)
    {
        $this->ensureOwner();
        abort_unless(in_array($channel, Notifier::CHANNELS, true), 404);
        $request->validate(['to' => 'required|string|max:255']);

        $log = Notifier::for($this->business())->sendTest($channel, trim($request->to));

        return $log->status === 'sent'
            ? back()->with('success', 'Pesan uji ' . Channels::LABELS[$channel] . " terkirim ke {$log->recipient}.")
            : back()->with('error', 'Pesan uji gagal: ' . $log->error);
    }

    /** Event aktif per kanal + tanggal jatuh tempo bawaan (pemilik & admin). Teks pesan diatur di halaman Template Pesan. */
    public function updateEvents(Request $request)
    {
        $business = $this->business();
        $request->validate([
            'due_day' => 'nullable|integer|min:1|max:28',
            'wa_delay_min' => 'nullable|integer|min:0|max:300',
            'wa_delay_max' => 'nullable|integer|min:0|max:300|gte:wa_delay_min',
        ], ['wa_delay_max.gte' => 'Jeda maksimal harus sama atau lebih besar dari jeda minimal.']);

        $events = [];
        foreach (array_keys(Notifier::EVENTS) as $event) {
            foreach (Notifier::CHANNELS as $ch) {
                $events[$event][$ch] = (bool) data_get($request->input('events'), "{$event}.{$ch}");
            }
        }

        $this->saveSettings($business, [
            'events' => $events,
            'due_day' => (int) ($request->due_day ?: 10),
            'wa_delay_min' => (int) ($request->wa_delay_min ?? 10),
            'wa_delay_max' => (int) ($request->wa_delay_max ?? 30),
        ]);

        return back()->with('success', 'Pengaturan notifikasi disimpan.');
    }

    // ---------------- Template Pesan ----------------

    public function templates()
    {
        $business = $this->business();
        $notifier = Notifier::for($business);

        return view('admin.notifications.templates', [
            'business' => $business,
            'notifier' => $notifier,
            'events' => Notifier::EVENTS,
            'settings' => $notifier->settings(),
            // Contoh tautan memakai alamat portal usaha ini (domain sendiri bila aktif)
            'sample' => ['usaha' => $business->name, 'info_bayar' => $notifier->paymentInfo(),
                'link_portal' => ($business->portalBaseUrl() ?? rtrim((string) config('app.url'), '/')) . '/p/Xy7…'] + Notifier::SAMPLE,
        ]);
    }

    /** Simpan (atau kembalikan ke bawaan) teks & subjek satu template. */
    public function updateTemplate(Request $request, string $event)
    {
        abort_unless(isset(Notifier::EVENTS[$event]), 404);
        $business = $this->business();
        $data = $request->validate([
            'template' => 'nullable|string|max:3000',
            'subject' => 'nullable|string|max:200',
            'banner' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:1024',
        ], [
            'banner.image' => 'Banner harus berupa gambar.',
            'banner.mimes' => 'Banner harus JPG, PNG, atau WebP.',
            'banner.max' => 'Ukuran banner maksimal 1 MB.',
        ]);

        $settings = (array) ($business->notification_settings ?? []);
        $templates = (array) ($settings['templates'] ?? []);
        $subjects = (array) ($settings['subjects'] ?? []);
        $banners = (array) ($settings['banners'] ?? []);
        unset($templates[$event], $subjects[$event]);

        // Banner gambar: ganti atau hapus (file lama dibuang)
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if ($request->hasFile('banner') || $request->boolean('remove_banner')) {
            if (!empty($banners[$event])) {
                $disk->delete($banners[$event]);
            }
            unset($banners[$event]);
        }
        if ($request->hasFile('banner')) {
            $banners[$event] = $request->file('banner')->store("banners/{$business->id}", 'public');
        }

        if (!$request->boolean('reset')) {
            // Teks yang sama dengan bawaan tidak disimpan, supaya ikut pembaruan teks bawaan
            $text = str_replace("\r\n", "\n", trim((string) ($data['template'] ?? '')));
            $subject = trim((string) ($data['subject'] ?? ''));
            if ($text !== '' && $text !== Notifier::EVENTS[$event]['template']) {
                $templates[$event] = $text;
            }
            if ($subject !== '' && $subject !== Notifier::EVENTS[$event]['subject']) {
                $subjects[$event] = $subject;
            }
        }

        $this->saveSettings($business, ['templates' => $templates, 'subjects' => $subjects, 'banners' => $banners]);
        $label = Notifier::EVENTS[$event]['label'];

        return redirect()->to(route('admin.notifications.templates') . '#' . $event)
            ->with('success', $request->boolean('reset') ? "Template \"{$label}\" dikembalikan ke bawaan." : "Template \"{$label}\" disimpan.");
    }

    /** Cara pembayaran untuk placeholder {info_bayar}. */
    public function updatePaymentInfo(Request $request)
    {
        $data = $request->validate(['payment_info' => 'nullable|string|max:1000']);
        $this->saveSettings($this->business(), ['payment_info' => str_replace("\r\n", "\n", trim((string) ($data['payment_info'] ?? '')))]);

        return back()->with('success', 'Info pembayaran disimpan.');
    }

    /** Gabungkan sebagian pengaturan tanpa menghapus bagian lain. */
    private function saveSettings(Business $business, array $changes): void
    {
        $business->forceFill(['notification_settings' => array_replace((array) ($business->notification_settings ?? []), $changes)])->save();
    }

    /** Pegawai memutus Telegram-nya sendiri di usaha aktif. */
    public function disconnectTelegram()
    {
        \Illuminate\Support\Facades\DB::table('business_user')
            ->where('business_id', auth()->user()->current_business_id)->where('user_id', auth()->id())
            ->update(['telegram_chat_id' => null]);

        return back()->with('success', 'Telegram diputus dari usaha ini.');
    }
}
