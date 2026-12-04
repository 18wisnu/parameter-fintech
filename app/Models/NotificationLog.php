<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Antrean & riwayat kirim notifikasi (WhatsApp / Telegram / Email). */
class NotificationLog extends Model
{
    protected $fillable = ['business_id', 'event', 'channel', 'recipient', 'recipient_name', 'subject', 'message', 'image', 'broadcast_id', 'status', 'error', 'dedupe_key', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }
}
