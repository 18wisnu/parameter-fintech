<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Customer;
use App\Services\Notify\Channels;
use App\Services\Notify\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Webhook bot Telegram milik usaha. Hanya menangani "/start <kode>" dari tautan Hubungkan Telegram:
 * menyimpan chat id pelanggan / pegawai supaya bisa menerima notifikasi.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, Business $business)
    {
        $cfg = $business->notification_channels['telegram'] ?? [];
        if (blank($cfg['secret'] ?? null) || !hash_equals($cfg['secret'], (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }

        $chatId = (string) data_get($request->all(), 'message.chat.id', '');
        $text = trim((string) data_get($request->all(), 'message.text', ''));
        if ($chatId === '' || !str_starts_with($text, '/start')) {
            return response()->json(['ok' => true]);
        }

        $param = trim(substr($text, 6));
        $parsed = $param !== '' ? Notifier::for($business)->parseStartParam($param) : null;
        $reply = "Halo! Ini bot notifikasi {$business->name}. Untuk menerima notifikasi, buka tautan \"Hubungkan Telegram\" dari aplikasi.";

        if ($parsed) {
            [$type, $id] = $parsed;
            if ($type === 'c') {
                $customer = Customer::withoutGlobalScope('tenant')->where('business_id', $business->id)->find($id);
                if ($customer) {
                    $customer->forceFill(['telegram_chat_id' => $chatId])->saveQuietly();
                    $reply = "Terhubung! Halo {$customer->name}, notifikasi tagihan & pembayaran {$business->name} akan dikirim ke sini.";
                }
            } else {
                $updated = DB::table('business_user')->where('business_id', $business->id)->where('user_id', $id)
                    ->update(['telegram_chat_id' => $chatId]);
                if ($updated) {
                    $reply = "Terhubung! Notifikasi pekerjaan di {$business->name} akan dikirim ke sini.";
                }
            }
        }

        try {
            (new Channels($business))->send('telegram', $chatId, $reply);
        } catch (\Throwable) {
            // balasan gagal tidak masalah; chat id sudah tersimpan
        }

        return response()->json(['ok' => true]);
    }
}
