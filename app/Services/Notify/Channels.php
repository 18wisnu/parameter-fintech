<?php

namespace App\Services\Notify;

use App\Models\Business;
use App\Support\NetworkGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Pengirim per kanal. Kredensial diambil dari businesses.notification_channels (terenkripsi).
 * Setiap metode melempar RuntimeException berisi alasan yang bisa dibaca pemilik usaha.
 */
class Channels
{
    public const WA_PROVIDERS = ['mpwa' => 'MPWA (gateway sendiri)', 'gowa' => 'Go-WhatsApp (gateway sendiri)', 'wablas' => 'Wablas', 'fonnte' => 'Gateway lokal (Fonnte)', 'cloud' => 'WhatsApp Cloud API resmi (Meta)'];

    public const LABELS = ['whatsapp' => 'WhatsApp', 'telegram' => 'Telegram', 'email' => 'Email'];

    /** Catatan bila banner gagal tapi teks tetap terkirim (dicatat di riwayat). */
    public ?string $warning = null;

    public function __construct(private Business $business)
    {
    }

    private function cfg(string $channel): array
    {
        return (array) (($this->business->notification_channels ?? [])[$channel] ?? []);
    }

    /** Kanal sudah diisi kredensialnya? */
    public function ready(string $channel): bool
    {
        $c = $this->cfg($channel);

        return match ($channel) {
            'whatsapp' => match ($c['provider'] ?? null) {
                'mpwa' => filled($c['token'] ?? null) && filled($c['url'] ?? null) && filled($c['sender'] ?? null),
                'wablas' => filled($c['token'] ?? null) && filled($c['url'] ?? null),
                'gowa' => filled($c['url'] ?? null),
                'fonnte' => filled($c['token'] ?? null),
                'cloud' => filled($c['token'] ?? null) && filled($c['phone_number_id'] ?? null) && filled($c['template'] ?? null),
                default => false,
            },
            'telegram' => filled($c['token'] ?? null),
            'email' => filled($c['host'] ?? null) && filled($c['from_address'] ?? null),
            default => false,
        };
    }

    public function send(string $channel, string $to, string $message, ?string $subject = null, ?string $image = null): void
    {
        $this->warning = null;
        if (!$this->ready($channel)) {
            throw new RuntimeException(self::LABELS[$channel] . ' belum diatur.');
        }

        match ($channel) {
            'whatsapp' => $this->whatsapp($to, $message, $image),
            'telegram' => $this->telegram($to, $message, $image),
            'email' => $this->email($to, $subject ?: $this->business->name, $message),
        };
    }

    // ---------------- WhatsApp ----------------

    /** 08xx / +62 8xx / 8xx → 628xx. Null bila bukan nomor yang masuk akal. */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62' . $digits;
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    private function whatsapp(string $to, string $message, ?string $image = null): void
    {
        $c = $this->cfg('whatsapp');
        $phone = self::normalizePhone($to) ?? throw new RuntimeException("Nomor WhatsApp tidak valid: {$to}");

        // Banner: kirim gambar dengan isi pesan sebagai keterangan. Gagal → kirim teks saja.
        if ($image && ($c['provider'] ?? null) !== 'cloud') {
            try {
                $this->whatsappImage($c, $phone, $image, $message);

                return;
            } catch (\Throwable $e) {
                $slow = $e instanceof \Illuminate\Http\Client\ConnectionException || str_contains($e->getMessage(), 'deadline exceeded');
                $this->warning = 'Banner tidak terkirim (' . ($slow ? 'unggah gambar ke WhatsApp terlalu lama' : mb_substr($e->getMessage(), 0, 300)) . '); pesan dikirim sebagai teks.';
            }
        }

        if (($c['provider'] ?? null) === 'mpwa') {
            // MPWA dipasang sendiri: POST {url}/send-message dengan api_key, sender (nomor perangkat), number, message
            $res = $this->gateway($c, 20)->acceptJson()->post(rtrim($c['url'], '/') . '/send-message', [
                'api_key' => $c['token'],
                'sender' => $c['sender'],
                'number' => $phone,
                'message' => $message,
            ]);
            $json = $res->json() ?? [];
            if (!$res->successful() || !filter_var($json['status'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new RuntimeException('MPWA: ' . ($json['msg'] ?? $json['message'] ?? ('HTTP ' . $res->status())));
            }

            return;
        }

        if (($c['provider'] ?? null) === 'gowa') {
            // go-whatsapp-web-multidevice: POST {url}/send/message, Basic Auth (opsional), X-Device-Id bila multi perangkat
            $res = $this->gowaRequest($c)->post(rtrim($c['url'], '/') . '/send/message', ['phone' => $phone . '@s.whatsapp.net', 'message' => $message]);
            $json = $res->json() ?? [];
            if (!$res->successful() || strtoupper((string) ($json['code'] ?? '')) !== 'SUCCESS') {
                throw new RuntimeException('Go-WhatsApp: ' . ($json['message'] ?? ('HTTP ' . $res->status())));
            }

            return;
        }

        if (($c['provider'] ?? null) === 'wablas') {
            // Wablas: POST {server}/api/send-message, header Authorization: token (atau token.secret_key)
            $auth = $c['token'] . (filled($c['secret'] ?? null) ? '.' . $c['secret'] : '');
            $res = $this->gateway($c, 20)->acceptJson()->withHeaders(['Authorization' => $auth])->asForm()
                ->post(rtrim($c['url'], '/') . '/api/send-message', ['phone' => $phone, 'message' => $message]);
            $json = $res->json() ?? [];
            if (!$res->successful() || !filter_var($json['status'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new RuntimeException('Wablas: ' . ($json['message'] ?? $json['msg'] ?? ('HTTP ' . $res->status())));
            }

            return;
        }

        if (($c['provider'] ?? null) === 'fonnte') {
            $res = Http::timeout(20)->withHeaders(['Authorization' => $c['token']])->asForm()
                ->post('https://api.fonnte.com/send', ['target' => $phone, 'message' => $message, 'countryCode' => '62']);
            $json = $res->json() ?? [];
            if (!$res->successful() || !($json['status'] ?? false)) {
                throw new RuntimeException('Fonnte: ' . ($json['reason'] ?? $json['detail'] ?? ('HTTP ' . $res->status())));
            }

            return;
        }

        // Cloud API resmi: pesan yang dimulai usaha wajib memakai template yang sudah disetujui Meta.
        // Template berisi satu variabel {{1}} = isi pesan. Meta menolak baris baru di variabel, jadi dirapikan.
        $text = trim(preg_replace('/\s*\n+\s*/', ' — ', $message));
        $res = Http::timeout(20)->withToken($c['token'])
            ->post('https://graph.facebook.com/v21.0/' . rawurlencode($c['phone_number_id']) . '/messages', [
                'messaging_product' => 'whatsapp',
                'to' => $phone,
                'type' => 'template',
                'template' => [
                    'name' => $c['template'],
                    'language' => ['code' => $c['language'] ?? 'id'],
                    'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => mb_substr($text, 0, 1000)]]]],
                ],
            ]);
        if (!$res->successful()) {
            throw new RuntimeException('WhatsApp Cloud API: ' . ($res->json('error.message') ?? ('HTTP ' . $res->status())));
        }
    }

    /** Permintaan ke gateway milik usaha (MPWA/Go-WhatsApp/Wablas): alamat diperiksa & IP dikunci. */
    private function gateway(array $c, int $timeout): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withOptions(NetworkGuard::httpOptions((string) $c['url'], $this->business->allowsPrivateNetwork()))->timeout($timeout);
    }

    private function gowaRequest(array $c, int $timeout = 30)
    {
        $req = $this->gateway($c, $timeout)->acceptJson();
        if (filled($c['username'] ?? null) || filled($c['token'] ?? null)) {
            $req = $req->withBasicAuth((string) ($c['username'] ?? ''), (string) ($c['token'] ?? ''));
        }
        if (filled($c['device'] ?? null)) {
            $req = $req->withHeaders(['X-Device-Id' => $c['device']]);
        }

        return $req;
    }

    /** Kirim gambar (URL publik) + keterangan lewat gateway WhatsApp. */
    private function whatsappImage(array $c, string $phone, string $image, string $caption): void
    {
        switch ($c['provider'] ?? null) {
            case 'mpwa':
                $res = $this->gateway($c, 30)->acceptJson()->post(rtrim($c['url'], '/') . '/send-media', [
                    'api_key' => $c['token'], 'sender' => $c['sender'], 'number' => $phone,
                    'media_type' => 'image', 'caption' => $caption, 'url' => $image,
                ]);
                $json = $res->json() ?? [];
                if (!$res->successful() || !filter_var($json['status'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    throw new RuntimeException('MPWA: ' . ($json['msg'] ?? $json['message'] ?? ('HTTP ' . $res->status())));
                }

                return;
            case 'gowa':
                // Go-WhatsApp sendiri menyerah setelah ±45 detik. Tunggu sampai ada jawaban pasti: kalau kita berhenti lebih dulu
                // lalu mengirim teks, gambar yang ternyata berhasil membuat pelanggan menerima pesan dobel.
                $res = $this->gowaRequest($c, 50)->asMultipart()->post(rtrim($c['url'], '/') . '/send/image', [
                    'phone' => $phone . '@s.whatsapp.net', 'caption' => $caption, 'image_url' => $image, 'compress' => 'false',
                ]);
                $json = $res->json() ?? [];
                if (!$res->successful() || strtoupper((string) ($json['code'] ?? '')) !== 'SUCCESS') {
                    throw new RuntimeException('Go-WhatsApp: ' . ($json['message'] ?? ('HTTP ' . $res->status())));
                }

                return;
            case 'wablas':
                $auth = $c['token'] . (filled($c['secret'] ?? null) ? '.' . $c['secret'] : '');
                $res = $this->gateway($c, 30)->acceptJson()->withHeaders(['Authorization' => $auth])->asForm()
                    ->post(rtrim($c['url'], '/') . '/api/send-image', ['phone' => $phone, 'image' => $image, 'caption' => $caption]);
                $json = $res->json() ?? [];
                if (!$res->successful() || !filter_var($json['status'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    throw new RuntimeException('Wablas: ' . ($json['message'] ?? $json['msg'] ?? ('HTTP ' . $res->status())));
                }

                return;
            case 'fonnte':
                $res = Http::timeout(30)->withHeaders(['Authorization' => $c['token']])->asForm()
                    ->post('https://api.fonnte.com/send', ['target' => $phone, 'message' => $caption, 'url' => $image, 'countryCode' => '62']);
                $json = $res->json() ?? [];
                if (!$res->successful() || !($json['status'] ?? false)) {
                    throw new RuntimeException('Fonnte: ' . ($json['reason'] ?? $json['detail'] ?? ('HTTP ' . $res->status())));
                }

                return;
        }

        throw new RuntimeException('Layanan ini tidak mendukung gambar.');
    }

    // ---------------- Telegram ----------------

    private function telegramApi(string $method, array $payload = []): array
    {
        $token = $this->cfg('telegram')['token'] ?? '';
        $res = Http::timeout(20)->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        $json = $res->json() ?? [];
        if (!($json['ok'] ?? false)) {
            throw new RuntimeException('Telegram: ' . ($json['description'] ?? ('HTTP ' . $res->status())));
        }

        return $json;
    }

    private function telegram(string $chatId, string $message, ?string $image = null): void
    {
        if ($image) {
            $html = self::toTelegramHtml($message);
            try {
                // Keterangan foto Telegram maks. 1024 karakter: lebih panjang → foto lalu teks terpisah
                if (mb_strlen($html) <= 1024) {
                    $this->telegramApi('sendPhoto', ['chat_id' => $chatId, 'photo' => $image, 'caption' => $html, 'parse_mode' => 'HTML']);

                    return;
                }
                $this->telegramApi('sendPhoto', ['chat_id' => $chatId, 'photo' => $image]);
            } catch (\Throwable $e) {
                $this->warning = 'Banner tidak terkirim (' . mb_substr($e->getMessage(), 0, 300) . '); pesan dikirim sebagai teks.';
            }
        }
        $this->telegramApi('sendMessage', ['chat_id' => $chatId, 'text' => self::toTelegramHtml($message), 'parse_mode' => 'HTML', 'disable_web_page_preview' => true]);
    }

    /** Format WhatsApp (*tebal*, _miring_) → HTML Telegram. Teks lain di-escape supaya aman. */
    public static function toTelegramHtml(string $message): string
    {
        $html = htmlspecialchars($message, ENT_NOQUOTES);
        $html = preg_replace('/(?<![\w*])\*([^*\n]+?)\*(?![\w*])/u', '<b>$1</b>', $html);

        return preg_replace('/(?<![\w_])_([^_\n]+?)_(?![\w_])/u', '<i>$1</i>', $html);
    }

    /** Buang tanda format WhatsApp untuk email teks biasa. */
    public static function stripFormatting(string $message): string
    {
        $plain = preg_replace('/(?<![\w*])\*([^*\n]+?)\*(?![\w*])/u', '$1', $message);

        return preg_replace('/(?<![\w_])_([^_\n]+?)_(?![\w_])/u', '$1', $plain);
    }

    /** Cek token bot & pasang webhook supaya tombol "Hubungkan Telegram" bekerja. Mengembalikan username bot. */
    public function setupTelegram(string $webhookUrl, string $secret): string
    {
        $me = $this->telegramApi('getMe');
        $this->telegramApi('setWebhook', ['url' => $webhookUrl, 'secret_token' => $secret, 'allowed_updates' => ['message']]);

        return $me['result']['username'] ?? '';
    }

    // ---------------- Email ----------------

    private function email(string $to, string $subject, string $message): void
    {
        $c = $this->cfg('email');
        NetworkGuard::check((string) $c['host'], $this->business->allowsPrivateNetwork());

        try {
            Mail::build([
                'transport' => 'smtp',
                'host' => $c['host'],
                'port' => (int) ($c['port'] ?? 587),
                'encryption' => ($c['encryption'] ?? 'tls') ?: null,
                'username' => $c['username'] ?? null,
                'password' => $c['password'] ?? null,
                'timeout' => 20,
            ])->raw(self::stripFormatting($message), function ($m) use ($c, $to, $subject) {
                $m->to($to)->subject($subject)->from($c['from_address'], $c['from_name'] ?? $this->business->name);
            });
        } catch (\Throwable $e) {
            throw new RuntimeException('Email: ' . $e->getMessage());
        }
    }
}
