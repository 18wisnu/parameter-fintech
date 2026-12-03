<?php

namespace App\Services\Notify;

use App\Jobs\SendNotification;
use App\Models\Business;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pintu tunggal notifikasi otomatis. Membuat baris antrean (notification_logs) per penerima
 * & kanal yang aktif, lalu mengirimnya lewat queue. Tidak pernah menggagalkan proses utama.
 */
class Notifier
{
    public const CHANNELS = ['whatsapp', 'telegram', 'email'];

    /**
     * audience: 'customer' atau daftar peran pegawai penerima.
     * vars: placeholder yang bisa dipakai di teks pesan.
     */
    public const EVENTS = [
        'invoice_created' => [
            'audience' => 'customer', 'label' => 'Tagihan baru terbit',
            'subject' => 'Tagihan internet {periode}',
            'vars' => ['nama', 'usaha', 'periode', 'no_tagihan', 'jumlah', 'jatuh_tempo'],
            'template' => "Halo {nama},\n\nTagihan internet {usaha} periode {periode} sudah terbit.\nNo. tagihan: {no_tagihan}\nJumlah: {jumlah}\nJatuh tempo: {jatuh_tempo}\n\nTerima kasih.",
        ],
        'due_reminder' => [
            'audience' => 'customer', 'label' => 'Pengingat jatuh tempo (H-3, H-1, hari H)',
            'subject' => 'Pengingat tagihan internet {periode}',
            'vars' => ['nama', 'usaha', 'periode', 'no_tagihan', 'jumlah', 'jatuh_tempo', 'sisa_hari'],
            'template' => "Halo {nama},\n\nTagihan internet {periode} sebesar {jumlah} jatuh tempo {sisa_hari} ({jatuh_tempo}). Mohon segera dibayar agar layanan tidak terputus.\n\nTerima kasih,\n{usaha}",
        ],
        'payment_received' => [
            'audience' => 'customer', 'label' => 'Pembayaran diterima (lunas)',
            'subject' => 'Pembayaran diterima — {no_tagihan}',
            'vars' => ['nama', 'usaha', 'periode', 'no_tagihan', 'jumlah', 'tanggal'],
            'template' => "Halo {nama},\n\nPembayaran tagihan {no_tagihan} periode {periode} sebesar {jumlah} sudah kami terima pada {tanggal}. Terima kasih!\n\n{usaha}",
        ],
        'staff_payment' => [
            'audience' => ['owner', 'admin'], 'label' => 'Pembayaran masuk',
            'subject' => 'Pembayaran masuk — {nama}',
            'vars' => ['usaha', 'nama', 'periode', 'no_tagihan', 'jumlah', 'petugas'],
            'template' => "[{usaha}] Pembayaran masuk\n{nama} — {no_tagihan} ({periode})\nJumlah: {jumlah}\nDicatat oleh: {petugas}",
        ],
        'staff_deposit_pending' => [
            'audience' => ['owner', 'admin'], 'label' => 'Setoran kolektor menunggu persetujuan',
            'subject' => 'Setoran menunggu persetujuan — {petugas}',
            'vars' => ['usaha', 'petugas', 'nama', 'jumlah', 'keterangan'],
            'template' => "[{usaha}] Setoran baru menunggu persetujuan\nDari: {petugas}\nPelanggan/outlet: {nama}\nJumlah: {jumlah}\n{keterangan}",
        ],
        'staff_new_customer' => [
            'audience' => ['owner', 'admin'], 'label' => 'Pelanggan baru',
            'subject' => 'Pelanggan baru — {nama}',
            'vars' => ['usaha', 'nama', 'layanan', 'paket', 'telepon'],
            'template' => "[{usaha}] Pelanggan baru\n{nama} ({layanan})\nPaket: {paket}\nHP: {telepon}",
        ],
        'staff_subscription' => [
            'audience' => ['owner'], 'label' => 'Langganan NetBill segera berakhir (H-7, H-3, H-1)',
            'subject' => 'Langganan NetBill {usaha} segera berakhir',
            'vars' => ['usaha', 'tanggal', 'sisa_hari'],
            'template' => "[{usaha}] Langganan NetBill berakhir {sisa_hari} ({tanggal}). Perpanjang di menu Langganan NetBill agar aplikasi tetap bisa dipakai.",
        ],
        'staff_ticket' => [
            'audience' => ['teknisi'], 'label' => 'Tiket gangguan baru',
            'subject' => 'Tiket gangguan — {nama}',
            'vars' => ['usaha', 'nama', 'judul', 'keterangan', 'petugas'],
            'template' => "[{usaha}] Tiket gangguan baru\nPelanggan: {nama}\nMasalah: {judul}\n{keterangan}\nDibuat oleh: {petugas}",
        ],
        'staff_installation' => [
            'audience' => ['teknisi'], 'label' => 'Pemasangan baru',
            'subject' => 'Pemasangan baru — {nama}',
            'vars' => ['usaha', 'nama', 'alamat', 'telepon', 'paket', 'petugas'],
            'template' => "[{usaha}] Pemasangan baru\nNama: {nama}\nAlamat: {alamat}\nHP: {telepon}\nPaket: {paket}\nDidaftarkan oleh: {petugas}",
        ],
        'staff_collector_daily' => [
            'audience' => ['kolektor'], 'label' => 'Daftar tagihan harian kolektor (pagi)',
            'subject' => 'Tagihan yang perlu ditagih hari ini',
            'vars' => ['usaha', 'nama', 'jumlah_tagihan', 'total', 'daftar'],
            'template' => "[{usaha}] Selamat pagi {nama}, ada {jumlah_tagihan} tagihan belum lunas ({total}):\n{daftar}",
        ],
    ];

    public function __construct(private Business $business)
    {
    }

    public static function for(Business $business): self
    {
        return new self($business);
    }

    /** Notifier untuk usaha aktif user yang login (null bila tidak ada). */
    public static function current(): ?self
    {
        $id = auth()->user()?->current_business_id;
        $business = $id ? Business::find($id) : null;

        return $business ? new self($business) : null;
    }

    /** Jatuh tempo tagihan: masa aktif dari server, atau tanggal jatuh tempo bawaan usaha di bulan periode. */
    public function dueDate(Customer $customer, $periodDate): \Carbon\Carbon
    {
        if ($customer->due_date) {
            return \Carbon\Carbon::parse($customer->due_date)->startOfDay();
        }

        return \Carbon\Carbon::parse($periodDate)->startOfMonth()->day((int) $this->settings()['due_day']);
    }

    /** Variabel standar untuk pesan terkait tagihan. */
    public function invoiceVars(\App\Models\Invoice $invoice): array
    {
        $invoice->loadMissing('customer');

        return [
            'nama' => $invoice->customer?->name,
            'periode' => \Carbon\Carbon::parse($invoice->period_date)->locale('id')->translatedFormat('F Y'),
            'no_tagihan' => $invoice->invoice_number,
            'jumlah' => self::rupiah($invoice->amount),
            'jatuh_tempo' => $invoice->customer
                ? $this->dueDate($invoice->customer, $invoice->period_date)->locale('id')->translatedFormat('d F Y') : '-',
        ];
    }

    // ---------------- Pengaturan ----------------

    public static function defaultSettings(): array
    {
        return [
            'events' => collect(self::EVENTS)->map(fn () => array_fill_keys(self::CHANNELS, true))->all(),
            'templates' => [],
            'due_day' => 10,
        ];
    }

    public function settings(): array
    {
        return array_replace_recursive(self::defaultSettings(), (array) ($this->business->notification_settings ?? []));
    }

    public function template(string $event): string
    {
        $custom = $this->settings()['templates'][$event] ?? null;

        return filled($custom) ? $custom : self::EVENTS[$event]['template'];
    }

    /** Kanal yang aktif untuk event ini dan sudah diatur kredensialnya. */
    public function activeChannels(string $event): array
    {
        $flags = $this->settings()['events'][$event] ?? [];
        $channels = new Channels($this->business);

        return array_values(array_filter(self::CHANNELS, fn ($ch) => ($flags[$ch] ?? false) && $channels->ready($ch)));
    }

    public static function render(string $text, array $vars): string
    {
        return strtr($text, collect($vars)->mapWithKeys(fn ($v, $k) => ['{' . $k . '}' => (string) $v])->all());
    }

    public static function rupiah($n): string
    {
        return 'Rp ' . number_format((float) $n, 0, ',', '.');
    }

    // ---------------- Kirim ----------------

    public function toCustomer(string $event, Customer $customer, array $vars, ?string $dedupe = null): int
    {
        return $this->guard(function () use ($event, $customer, $vars, $dedupe) {
            $targets = [
                'whatsapp' => $customer->phone,
                'telegram' => $customer->telegram_chat_id,
                'email' => $customer->email,
            ];

            return $this->queue($event, $vars + ['nama' => $customer->name], [[$customer->name, $targets]], $dedupe);
        });
    }

    /** Ke pegawai sesuai peran event (atau daftar user tertentu, mis. kolektor yang bersangkutan). */
    public function toStaff(string $event, array $vars, ?array $userIds = null, ?string $dedupe = null): int
    {
        return $this->guard(function () use ($event, $vars, $userIds, $dedupe) {
            $roles = self::EVENTS[$event]['audience'];
            $members = User::membersOf($this->business->id, $roles)
                ->addSelect('bu.telegram_chat_id as tg_chat')
                ->when($userIds, fn ($q) => $q->whereIn('users.id', $userIds))
                ->get();

            $recipients = $members->map(fn ($u) => [$u->name, [
                'whatsapp' => $u->phone,
                'telegram' => $u->tg_chat,
                'email' => $u->email,
            ], $u->id])->all();

            return $this->queue($event, $vars, $recipients, $dedupe);
        });
    }

    /** @param array<int, array{0:string,1:array<string,?string>,2?:int}> $recipients */
    private function queue(string $event, array $vars, array $recipients, ?string $dedupe): int
    {
        $channels = $this->activeChannels($event);
        if (!$channels || !$recipients) {
            return 0;
        }

        $vars += ['usaha' => $this->business->name];
        $count = 0;

        foreach ($recipients as $r) {
            [$name, $targets] = $r;
            $message = self::render($this->template($event), $vars);
            $subject = self::render(self::EVENTS[$event]['subject'], $vars);

            foreach ($channels as $channel) {
                $to = trim((string) ($targets[$channel] ?? ''));
                if ($to === '' || ($channel === 'whatsapp' && !Channels::normalizePhone($to))) {
                    continue;
                }

                try {
                    $log = NotificationLog::create([
                        'business_id' => $this->business->id,
                        'event' => $event,
                        'channel' => $channel,
                        'recipient' => $to,
                        'recipient_name' => $name,
                        'subject' => $subject,
                        'message' => $message,
                        'status' => 'queued',
                        'dedupe_key' => $dedupe ? "{$dedupe}:{$channel}:" . md5($to) : null,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    continue; // sudah pernah dikirim (pengingat harian dsb.)
                }

                DB::afterCommit(fn () => SendNotification::dispatch($log->id));
                $count++;
            }
        }

        return $count;
    }

    /** Antrekan satu pesan uji ke tujuan yang diketik pemilik, lalu kirim langsung. */
    public function sendTest(string $channel, string $to): NotificationLog
    {
        $log = NotificationLog::create([
            'business_id' => $this->business->id,
            'event' => 'test',
            'channel' => $channel,
            'recipient' => $to,
            'recipient_name' => 'Uji coba',
            'subject' => 'Uji notifikasi ' . $this->business->name,
            'message' => "Ini pesan uji dari NetBill untuk {$this->business->name}. Kalau pesan ini sampai, notifikasi " . Channels::LABELS[$channel] . ' sudah siap dipakai.',
            'status' => 'queued',
        ]);
        (new SendNotification($log->id))->handle();

        return $log->fresh();
    }

    private function guard(callable $fn): int
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('Notifikasi gagal diantrekan: ' . $e->getMessage(), ['business_id' => $this->business->id]);

            return 0;
        }
    }

    // ---------------- Telegram: tautan "Hubungkan" ----------------

    /** Parameter /start untuk pelanggan ('c') atau pegawai ('u'). Ditandatangani supaya tidak bisa ditebak. */
    public function telegramStartParam(string $type, int $id): string
    {
        return $type . $id . '_' . substr(hash_hmac('sha256', "{$this->business->id}|{$type}|{$id}", config('app.key')), 0, 16);
    }

    public function telegramLink(string $type, int $id): ?string
    {
        $username = ($this->business->notification_channels['telegram']['username'] ?? null);

        return $username ? "https://t.me/{$username}?start=" . $this->telegramStartParam($type, $id) : null;
    }

    /** @return array{0:string,1:int}|null [tipe, id] bila tanda tangan cocok */
    public function parseStartParam(string $param): ?array
    {
        if (!preg_match('/^([cu])(\d+)_([a-f0-9]{16})$/', $param, $m)) {
            return null;
        }

        return hash_equals($this->telegramStartParam($m[1], (int) $m[2]), $param) ? [$m[1], (int) $m[2]] : null;
    }
}
