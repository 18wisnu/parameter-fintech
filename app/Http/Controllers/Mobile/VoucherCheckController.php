<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Network\NetworkController;
use App\Services\Mixradius\MixradiusException;
use App\Services\Mixradius\VoucherLookup;
use Illuminate\Http\Request;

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
        $data = ['code' => $code, 'voucher' => null, 'message' => null];

        if ($code !== '' && !VoucherLookup::validCode($code)) {
            $data['message'] = 'Kode voucher hanya berisi huruf dan angka, tanpa spasi.';
        } elseif ($code !== '') {
            try {
                $data = VoucherLookup::present(VoucherLookup::fetch($this->business(), $code)) + $data;
            } catch (MixradiusException $e) {
                $data['message'] = $e->getCode() === 404 ? "Voucher {$code} tidak ditemukan. Periksa lagi kodenya, termasuk huruf besar/kecil." : $e->getMessage();
            }
        }

        return view('mobile.vouchers.check', $data);
    }
}
