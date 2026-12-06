<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Network\NetworkController;
use App\Http\Controllers\Network\VoucherController;
use App\Services\Mixradius\MixradiusException;
use App\Services\Mixradius\VoucherUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Cek satu voucher hotspot dari aplikasi lapangan (baca saja).
 * Hanya kode persis: tidak ada daftar/pencarian sebagian supaya voucher yang belum terpakai tidak terlihat.
 */
class VoucherCheckController extends NetworkController
{
    public function __invoke(Request $request)
    {
        $code = $request->query('code');
        $code = is_string($code) ? trim($code) : '';
        $data = ['code' => $code, 'voucher' => null, 'session' => null, 'sessions' => [], 'usage' => null, 'message' => null, 'statuses' => VoucherController::STATUSES];

        if ($code === '') {
            return view('mobile.vouchers.check', $data);
        }
        if (!preg_match('/^[A-Za-z0-9_-]{3,64}$/', $code)) {
            return view('mobile.vouchers.check', ['message' => 'Kode voucher hanya berisi huruf dan angka, tanpa spasi.'] + $data);
        }

        try {
            $client = $this->client();
            $voucher = $client->get('/v1/vouchers/' . rawurlencode($code));
        } catch (MixradiusException $e) {
            $message = $e->getCode() === 404 ? "Voucher {$code} tidak ditemukan. Periksa lagi kodenya, termasuk huruf besar/kecil." : $e->getMessage();

            return view('mobile.vouchers.check', ['message' => $message] + $data);
        }

        // Riwayat sesi hanya pelengkap: kalau gagal (mis. kunci API tanpa izin radius.read), pemakaian tetap tampil
        $sessions = [];
        if (!empty($voucher['usage'])) {
            try {
                $sessions = $client->get('/v1/radius/sessions/' . rawurlencode($voucher['code'] ?? $code))['sessions'] ?? [];
            } catch (MixradiusException) {
                $sessions = null;
            }
        }
        $active = collect($sessions)->first(fn ($s) => !empty($s['is_active']));

        return view('mobile.vouchers.check', [
            'voucher' => Arr::except($voucher, ['password', 'sale']),
            'sessions' => $sessions,
            'session' => $active,
            'usage' => VoucherUsage::summarize($voucher, $active),
        ] + $data);
    }
}
