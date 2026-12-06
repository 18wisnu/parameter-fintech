<?php

namespace App\Services\Mixradius;

use App\Models\Business;
use Illuminate\Support\Arr;

/** Ambil satu voucher (kode persis) + riwayat sesinya. Password & data pembeli tidak pernah ikut. */
class VoucherLookup
{
    public static function validCode(string $code): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{3,64}$/', $code);
    }

    /**
     * @return array{voucher: array, sessions: ?array} sessions null = riwayat gagal dimuat
     * @throws MixradiusException kode 404 bila voucher tidak ada
     */
    public static function fetch(Business $business, string $code): array
    {
        $client = MixradiusClient::forBusiness($business);
        $voucher = $client->get('/v1/vouchers/' . rawurlencode($code));

        // Riwayat sesi hanya pelengkap: kalau gagal (mis. kunci API tanpa izin radius.read), pemakaian tetap tampil
        $sessions = [];
        if (!empty($voucher['usage'])) {
            try {
                $sessions = $client->get('/v1/radius/sessions/' . rawurlencode($voucher['code'] ?? $code))['sessions'] ?? [];
            } catch (MixradiusException) {
                $sessions = null;
            }
        }

        return ['voucher' => Arr::except($voucher, ['password', 'sale']), 'sessions' => $sessions];
    }

    /** Tambahkan ringkasan (dihitung saat tampil, supaya sisa masa berlaku tetap tepat walau data dari cache). */
    public static function present(array $data): array
    {
        $active = collect($data['sessions'])->first(fn ($s) => !empty($s['is_active']));

        return $data + ['usage' => VoucherUsage::summarize($data['voucher'], $active)];
    }
}
