<?php

namespace App\Services\Notify;

use App\Jobs\SendNotification;
use App\Models\Business;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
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
     * Format WhatsApp: *tebal*, _miring_ (di Telegram ikut ditebalkan, di email tanda bintang dibuang).
     */
    public const CUSTOMER_VARS = ['nama', 'id_pelanggan', 'paket', 'alamat', 'telepon', 'usaha', 'info_bayar', 'link_portal'];

    public const EVENTS = [
        'invoice_created' => [
            'audience' => 'customer', 'label' => 'Tagihan baru terbit', 'group' => 'Pelanggan',
            'subject' => 'Tagihan internet {periode} — {no_tagihan}',
            'vars' => ['periode', 'no_tagihan', 'jumlah', 'jatuh_tempo'],
            'template' => "*INFORMASI TAGIHAN INTERNET*\n\nPelanggan Yth.\nBapak/Ibu *{nama}*\nID Pelanggan: {id_pelanggan}\n\nTagihan internet Anda untuk periode *{periode}* sudah terbit dengan rincian:\nNo. Tagihan : {no_tagihan}\nPaket : {paket}\nTotal Tagihan : *{jumlah}*\nJatuh Tempo : {jatuh_tempo}\n\nPembayaran dapat dilakukan melalui:\n{info_bayar}\n\nMohon lakukan pembayaran sebelum jatuh tempo agar layanan internet tidak terisolir otomatis.\n\nLihat tagihan & cara bayar:\n{link_portal}\n\nTerima kasih atas kepercayaan Anda.\n*{usaha}*\n\n_Pesan ini dikirim otomatis oleh sistem._",
        ],
        'due_reminder' => [
            'audience' => 'customer', 'label' => 'Pengingat jatuh tempo (H-3, H-1, hari H)', 'group' => 'Pelanggan',
            'subject' => 'Pengingat tagihan internet {periode}',
            'vars' => ['periode', 'no_tagihan', 'jumlah', 'jatuh_tempo', 'sisa_hari'],
            'template' => "*PENGINGAT TAGIHAN INTERNET*\n\nPelanggan Yth.\nBapak/Ibu *{nama}*\nID Pelanggan: {id_pelanggan}\n\nKami informasikan bahwa tagihan internet Anda periode *{periode}* akan jatuh tempo *{sisa_hari}* ({jatuh_tempo}).\nNo. Tagihan : {no_tagihan}\nPaket : {paket}\nTotal Tagihan : *{jumlah}*\n\nPembayaran dapat dilakukan melalui:\n{info_bayar}\n\nLihat tagihan & cara bayar:\n{link_portal}\n\nAbaikan pesan ini apabila Anda sudah melakukan pembayaran.\n\nTerima kasih.\n*{usaha}*\n\n_Pesan ini dikirim otomatis oleh sistem._",
        ],
        'payment_received' => [
            'audience' => 'customer', 'label' => 'Pembayaran diterima (lunas)', 'group' => 'Pelanggan',
            'subject' => 'Pembayaran diterima — {no_tagihan}',
            'vars' => ['periode', 'no_tagihan', 'jumlah', 'tanggal'],
            'template' => "*PEMBAYARAN DITERIMA*\n\nPelanggan Yth.\nBapak/Ibu *{nama}*\nID Pelanggan: {id_pelanggan}\n\nTerima kasih, pembayaran tagihan internet Anda telah kami terima dengan rincian:\nNo. Tagihan : {no_tagihan}\nPeriode : {periode}\nPaket : {paket}\nJumlah Bayar : *{jumlah}*\nTanggal Bayar : {tanggal}\nStatus : *LUNAS*\n\nSimpan pesan ini sebagai bukti pembayaran.\nRiwayat pembayaran: {link_portal}\n\nTerima kasih.\n*{usaha}*\n\n_Pesan ini dikirim otomatis oleh sistem._",
        ],
        'staff_payment' => [
            'audience' => ['owner', 'admin'], 'label' => 'Pembayaran masuk', 'group' => 'Pegawai',
            'subject' => 'Pembayaran masuk — {nama}',
            'vars' => ['usaha', 'nama', 'periode', 'no_tagihan', 'jumlah', 'petugas'],
            'template' => "*PEMBAYARAN MASUK*\n*{usaha}*\n\nPelanggan : {nama}\nNo. Tagihan : {no_tagihan}\nPeriode : {periode}\nJumlah : *{jumlah}*\nDicatat oleh : {petugas}",
        ],
        'staff_deposit_pending' => [
            'audience' => ['owner', 'admin'], 'label' => 'Setoran kolektor menunggu persetujuan', 'group' => 'Pegawai',
            'subject' => 'Setoran menunggu persetujuan — {petugas}',
            'vars' => ['usaha', 'petugas', 'nama', 'jumlah', 'keterangan'],
            'template' => "*SETORAN MENUNGGU PERSETUJUAN*\n*{usaha}*\n\nDari : {petugas}\nPelanggan/Outlet : {nama}\nJumlah : *{jumlah}*\nKeterangan : {keterangan}\n\nSilakan periksa dan setujui di menu Setoran.",
        ],
        'staff_new_customer' => [
            'audience' => ['owner', 'admin'], 'label' => 'Pelanggan baru', 'group' => 'Pegawai',
            'subject' => 'Pelanggan baru — {nama}',
            'vars' => ['usaha', 'nama', 'layanan', 'paket', 'telepon'],
            'template' => "*PELANGGAN BARU*\n*{usaha}*\n\nNama : {nama}\nLayanan : {layanan}\nPaket : {paket}\nNo. HP : {telepon}",
        ],
        'staff_subscription' => [
            'audience' => ['owner'], 'label' => 'Langganan NetBill segera berakhir (H-7, H-3, H-1)', 'group' => 'Pegawai',
            'subject' => 'Langganan NetBill {usaha} segera berakhir',
            'vars' => ['usaha', 'tanggal', 'sisa_hari'],
            'template' => "*LANGGANAN NETBILL SEGERA BERAKHIR*\n*{usaha}*\n\nMasa langganan aplikasi berakhir *{sisa_hari}* ({tanggal}).\nPerpanjang di menu Langganan NetBill agar aplikasi tetap bisa dipakai.",
        ],
        'staff_ticket' => [
            'audience' => ['teknisi'], 'label' => 'Tiket gangguan baru', 'group' => 'Pegawai',
            'subject' => 'Tiket gangguan — {nama}',
            'vars' => ['usaha', 'nama', 'judul', 'keterangan', 'petugas'],
            'template' => "*TIKET GANGGUAN BARU*\n*{usaha}*\n\nPelanggan : {nama}\nMasalah : *{judul}*\nKeterangan : {keterangan}\nDibuat oleh : {petugas}\n\nMohon segera ditindaklanjuti.",
        ],
        'staff_installation' => [
            'audience' => ['teknisi'], 'label' => 'Pemasangan baru', 'group' => 'Pegawai',
            'subject' => 'Pemasangan baru — {nama}',
            'vars' => ['usaha', 'nama', 'alamat', 'telepon', 'paket', 'petugas'],
            'template' => "*JADWAL PEMASANGAN BARU*\n*{usaha}*\n\nNama : {nama}\nAlamat : {alamat}\nNo. HP : {telepon}\nPaket : {paket}\nDidaftarkan oleh : {petugas}",
        ],
        'staff_collector_daily' => [
            'audience' => ['kolektor'], 'label' => 'Daftar tagihan harian kolektor (pagi)', 'group' => 'Pegawai',
            'subject' => 'Tagihan yang perlu ditagih hari ini',
            'vars' => ['usaha', 'nama', 'jumlah_tagihan', 'total', 'daftar'],
            'template' => "*DAFTAR TAGIHAN HARI INI*\n*{usaha}*\n\nSelamat pagi {nama}, ada *{jumlah_tagihan} tagihan* belum lunas dengan total *{total}*:\n\n{daftar}\n\nSemangat menagih!",
        ],
    ];

    /** Contoh nilai untuk pratinjau di halaman Template Pesan. */
    public const SAMPLE = [
        'nama' => 'Budi Santoso', 'id_pelanggan' => 'PLG-0012', 'link_portal' => 'https://fintech.itturbo.my.id/p/Xy7…', 'paket' => 'Home 20 Mbps', 'alamat' => 'Jl. Melati No. 5 RT 02/03',
        'telepon' => '081234567890', 'periode' => 'Desember 2026', 'no_tagihan' => 'INV-202612-0012', 'jumlah' => 'Rp 150.000',
        'jatuh_tempo' => '10 Desember 2026', 'sisa_hari' => 'besok', 'tanggal' => '03 Desember 2026', 'petugas' => 'Andi',
        'keterangan' => 'Bayar tunai', 'layanan' => 'PPPoE', 'judul' => 'Internet mati sejak pagi', 'jumlah_tagihan' => '3',
        'total' => 'Rp 450.000', 'daftar' => "• Budi Santoso — Rp 150.000 (Jl. Melati 5)\n• Siti — Rp 150.000 (Jl. Mawar 2)\n• Joko — Rp 150.000 (Gg. Kenanga)",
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
            'subjects' => [],
            'payment_info' => '',
            'banners' => [], // event => path gambar di disk public
            'due_day' => 10,
            // Jeda acak antar pesan WhatsApp (detik) supaya nomor tidak dianggap spam
            'wa_delay_min' => 10,
            'wa_delay_max' => 30,
        ];
    }

    /** [min, max] detik jeda antar pesan WhatsApp usaha ini. */
    public function waDelay(): array
    {
        $s = $this->settings();
        $min = max(0, min(300, (int) $s['wa_delay_min']));
        $max = max($min, min(300, (int) $s['wa_delay_max']));

        return [$min, $max];
    }

    /**
     * Jadwal kirim WhatsApp berikutnya untuk usaha ini: pesan diantrekan berurutan dengan jeda acak,
     * jadi 100 pelanggan tidak menerima pesan pada detik yang sama. Mengembalikan detik penundaan.
     */
    private function nextWhatsappSlot(): int
    {
        [$min, $max] = $this->waDelay();
        if ($max === 0) {
            return 0;
        }

        $key = "wa-slot:{$this->business->id}";

        return Cache::lock($key . ':lock', 10)->block(10, function () use ($key, $min, $max) {
            $now = now()->getTimestamp();
            $at = max($now, (int) Cache::get($key, 0));
            Cache::put($key, $at + random_int($min, $max), now()->addDay());

            return $at - $now;
        });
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

    public function subject(string $event): string
    {
        $custom = $this->settings()['subjects'][$event] ?? null;

        return filled($custom) ? $custom : self::EVENTS[$event]['subject'];
    }

    /** Path banner gambar (disk public) untuk kejadian ini, bila ada. */
    public function banner(string $event): ?string
    {
        $path = $this->settings()['banners'][$event] ?? null;

        return filled($path) ? $path : null;
    }

    /** URL publik banner: dipakai gateway WhatsApp/Telegram untuk mengunduh gambar. */
    public function bannerUrl(string $event): ?string
    {
        $path = $this->banner($event);

        return $path ? \Illuminate\Support\Facades\Storage::disk('public')->url($path) : null;
    }

    public function isCustom(string $event): bool
    {
        $s = $this->settings();

        return filled($s['templates'][$event] ?? null) || filled($s['subjects'][$event] ?? null);
    }

    /** Semua placeholder yang tersedia untuk satu event. */
    public static function varsFor(string $event): array
    {
        $ev = self::EVENTS[$event];

        return array_values(array_unique($ev['audience'] === 'customer' ? array_merge(self::CUSTOMER_VARS, $ev['vars']) : $ev['vars']));
    }

    /** Teks cara pembayaran (rekening, e-wallet, dsb.) untuk {info_bayar}. */
    public function paymentInfo(): string
    {
        $info = trim((string) $this->settings()['payment_info']);

        return $info !== '' ? $info : 'Petugas penagihan kami atau langsung ke kantor ' . $this->business->name . '.';
    }

    /** Variabel data pelanggan yang selalu tersedia di pesan ke pelanggan. */
    public function customerVars(Customer $customer): array
    {
        return [
            'nama' => $customer->name,
            'id_pelanggan' => $customer->customer_id ?: '-',
            'paket' => $customer->product_name ?: '-',
            'alamat' => $customer->address ?: '-',
            'telepon' => $customer->phone ?: '-',
            'info_bayar' => $this->paymentInfo(),
            'link_portal' => $customer->portalUrl(),
        ];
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

            return $this->queue($event, $vars + $this->customerVars($customer), [[$customer->name, $targets]], $dedupe);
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

    /**
     * @param array<int, array{0:string,1:array<string,?string>,2?:int}> $recipients
     * @param array{channels?:array,template?:string,subject?:string,image?:?string,broadcast_id?:int,log_event?:string} $opt
     *        Pesan manual & broadcast memakai kanal/teks sendiri, tidak bergantung centang otomatis.
     */
    private function queue(string $event, array $vars, array $recipients, ?string $dedupe, array $opt = []): int
    {
        $channels = $opt['channels'] ?? $this->activeChannels($event);
        if (!$channels || !$recipients) {
            return 0;
        }

        $vars += ['usaha' => $this->business->name];
        $template = $opt['template'] ?? $this->template($event);
        $subjectTpl = $opt['subject'] ?? $this->subject($event);
        $image = array_key_exists('image', $opt) ? $opt['image'] : $this->bannerUrl($event);
        $count = 0;

        foreach ($recipients as $r) {
            [$name, $targets] = $r;
            $rowVars = ($r['vars'] ?? []) + $vars; // variabel per penerima (broadcast)
            $message = self::render($template, $rowVars);
            $subject = self::render($subjectTpl, $rowVars);

            foreach ($channels as $channel) {
                $to = trim((string) ($targets[$channel] ?? ''));
                if ($to === '' || ($channel === 'whatsapp' && !Channels::normalizePhone($to))) {
                    continue;
                }

                try {
                    $log = NotificationLog::create([
                        'business_id' => $this->business->id,
                        'event' => $opt['log_event'] ?? $event,
                        'broadcast_id' => $opt['broadcast_id'] ?? null,
                        'channel' => $channel,
                        'recipient' => $to,
                        'recipient_name' => $name,
                        'subject' => $subject,
                        'message' => $message,
                        'image' => $channel === 'email' ? null : $image,
                        'status' => 'queued',
                        'dedupe_key' => ($r['dedupe'] ?? $dedupe) ? ($r['dedupe'] ?? $dedupe) . ":{$channel}:" . md5($to) : null,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    continue; // sudah pernah dikirim (pengingat harian dsb.)
                }

                $delay = $channel === 'whatsapp' ? $this->nextWhatsappSlot() : 0;
                DB::afterCommit(fn () => SendNotification::dispatch($log->id)->delay($delay ? now()->addSeconds($delay) : null));
                $count++;
            }
        }

        return $count;
    }

    // ---------------- Kirim manual & broadcast ----------------

    public const MANUAL_KINDS = [
        'invoice' => ['event' => 'invoice_created', 'label' => 'Kirim tagihan'],
        'reminder' => ['event' => 'due_reminder', 'label' => 'Kirim pengingat'],
        'receipt' => ['event' => 'payment_received', 'label' => 'Kirim bukti bayar'],
        'custom' => ['event' => 'manual', 'label' => 'Pesan bebas'],
    ];

    /** Kanal yang sudah diatur kredensialnya (tanpa melihat centang otomatis). */
    public function readyChannels(): array
    {
        $channels = new Channels($this->business);

        return array_values(array_filter(self::CHANNELS, fn ($ch) => $channels->ready($ch)));
    }

    /** "hari ini" / "besok" / "dalam 3 hari" / "sudah lewat 2 hari" dari jatuh tempo tagihan. */
    public function remainingDays(\App\Models\Invoice $invoice): string
    {
        $days = (int) now()->startOfDay()->diffInDays($this->dueDate($invoice->customer, $invoice->period_date), false);

        return match (true) {
            $days === 0 => 'hari ini',
            $days === 1 => 'besok',
            $days > 1 => "dalam {$days} hari",
            default => 'sudah lewat ' . abs($days) . ' hari',
        };
    }

    /**
     * Kirim satu pesan ke pelanggan sekarang juga (tombol "Kirim" di admin). Memakai template yang sama
     * dengan pesan otomatis, atau teks bebas. Tetap lewat antrean & jeda WhatsApp. Mengembalikan jumlah pesan.
     */
    public function sendManual(string $kind, Customer $customer, ?\App\Models\Invoice $invoice = null, ?array $channels = null, ?string $text = null, ?string $subject = null): int
    {
        $event = self::MANUAL_KINDS[$kind]['event'] ?? throw new \InvalidArgumentException("Jenis pesan tidak dikenal: {$kind}");
        $channels = array_values(array_intersect($channels ?? self::CHANNELS, $this->readyChannels()));
        $targets = ['whatsapp' => $customer->phone, 'telegram' => $customer->telegram_chat_id, 'email' => $customer->email];
        $recipients = [[$customer->name, $targets]];
        $vars = $this->customerVars($customer);

        if ($kind === 'custom') {
            return $this->queue('manual', $vars, $recipients, null, [
                'channels' => $channels, 'template' => (string) $text,
                'subject' => filled($subject) ? $subject : 'Informasi dari {usaha}', 'image' => null,
            ]);
        }

        $invoice->setRelation('customer', $customer);
        $vars = $this->invoiceVars($invoice) + $vars;
        if ($kind === 'reminder') {
            $vars['sisa_hari'] = $this->remainingDays($invoice);
        }
        if ($kind === 'receipt') {
            $paidAt = \App\Models\Transaction::withoutGlobalScope('tenant')->where('invoice_id', $invoice->id)->latest('id')->value('date');
            $vars['tanggal'] = ($paidAt ? \Carbon\Carbon::parse($paidAt) : $invoice->updated_at ?? now())->locale('id')->translatedFormat('d F Y');
        }

        return $this->queue($event, $vars, $recipients, null, ['channels' => $channels]);
    }

    /** Antrekan broadcast ke pelanggan terpilih. Satu pelanggan hanya sekali per broadcast per kanal. */
    public function broadcast(\App\Models\Broadcast $broadcast, iterable $customers): int
    {
        $recipients = [];
        foreach ($customers as $c) {
            $recipients[] = [$c->name, ['whatsapp' => $c->phone, 'telegram' => $c->telegram_chat_id, 'email' => $c->email], 'vars' => $this->customerVars($c), 'dedupe' => "bc:{$broadcast->id}:{$c->id}"];
        }

        return $this->guard(fn () => $this->queue('broadcast', [], $recipients, null, [
            'channels' => array_values(array_intersect((array) $broadcast->channels, $this->readyChannels())),
            'template' => $broadcast->message,
            'subject' => filled($broadcast->subject) ? $broadcast->subject : 'Informasi dari {usaha}',
            'image' => $broadcast->image ? \Illuminate\Support\Facades\Storage::disk('public')->url($broadcast->image) : null,
            'broadcast_id' => $broadcast->id,
        ]));
    }

    /** Antrean WhatsApp dikosongkan (broadcast dibatalkan): pesan otomatis berikutnya tidak ikut menunggu. */
    public function resetWhatsappSlot(): void
    {
        Cache::forget("wa-slot:{$this->business->id}");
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
