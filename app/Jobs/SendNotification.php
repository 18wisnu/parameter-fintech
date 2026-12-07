<?php

namespace App\Jobs;

use App\Models\NotificationLog;
use App\Services\Notify\Channels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1; // gagal dicatat di riwayat; tidak dicoba ulang supaya tidak terkirim ganda

    public int $timeout = 85; // gambar (50 dtk) + teks pengganti (30 dtk); harus di bawah retry_after antrean (90)

    public function __construct(public int $logId)
    {
    }

    public function handle(): void
    {
        $log = NotificationLog::with('business')->find($this->logId);
        if (!$log || $log->status !== 'queued' || !$log->business) {
            return;
        }

        try {
            $channels = new Channels($log->business);
            $channels->send($log->channel, $log->recipient, $log->message, $log->subject, $log->image);
            // Banner gagal tapi teks terkirim: tetap "sent", alasan banner dicatat
            $log->update(['status' => 'sent', 'sent_at' => now(), 'error' => $channels->warning]);
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
        // Jeda antar pesan WhatsApp diatur saat masuk antrean (Notifier::nextWhatsappSlot), per usaha
    }
}
