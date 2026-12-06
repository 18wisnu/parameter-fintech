<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\Mixradius\MixradiusException;
use App\Services\Mixradius\VoucherLookup;
use App\Services\Notify\Channels;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Cek voucher untuk pembeli, tanpa login: kode voucher adalah kuncinya.
 * Alamat: {domain portal usaha}/voucher, atau {alamat utama}/voucher/{kunci usaha}.
 *
 * Kode yang belum terpakai bisa langsung dipakai internetan, jadi percobaan menebak dibatasi per IP dan
 * per usaha (IP bisa dipalsukan). Permintaan ke server jaringan juga dijatah: batasnya dipakai bersama admin.
 */
class PublicVoucherController extends Controller
{
    private const FAILS_PER_IP = 8;         // per 10 menit
    private const FAILS_PER_BUSINESS = 60;  // per jam
    private const LOOKUPS_PER_MINUTE = 12;  // per usaha, di luar cache
    private const CACHE_SECONDS = 60;

    public function __invoke(Request $request, ?string $key = null)
    {
        $business = app()->bound('portal.business') ? app('portal.business') : Business::findByVoucherKey($key);
        abort_unless($business && $business->hasMixradius() && !$business->isPendingDeletion(), 404);

        $code = $request->query('code');
        $code = is_string($code) ? trim($code) : '';
        $data = [
            'business' => $business, 'theme' => $business->theme_color, 'code' => $code, 'voucher' => null, 'message' => null,
            'action' => $request->url(), 'contact' => Channels::normalizePhone($business->owner?->phone),
        ];

        // Pratinjau tautan (WhatsApp dll.) tidak perlu memeriksa voucher
        if ($code !== '' && !PortalController::isLinkPreviewBot($request)) {
            $result = $this->lookup($business, $code, (string) $request->ip());
            $data = (is_string($result) ? ['message' => $result] : VoucherLookup::present($result)) + $data;
        }

        return response()->view('portal.voucher', $data)->header('Cache-Control', 'no-store, private');
    }

    /** Data voucher, atau pesan untuk pengunjung. */
    private function lookup(Business $business, string $code, string $ip): array|string
    {
        if (!VoucherLookup::validCode($code)) {
            return 'Kode voucher hanya berisi huruf dan angka, tanpa spasi.';
        }

        $ipKey = "voucher-fail:{$business->id}:" . sha1($ip);
        $bizKey = "voucher-fail:{$business->id}";
        if (RateLimiter::tooManyAttempts($ipKey, self::FAILS_PER_IP)) {
            return 'Terlalu banyak kode salah. Coba lagi dalam ' . max(1, (int) ceil(RateLimiter::availableIn($ipKey) / 60)) . ' menit.';
        }
        if (RateLimiter::tooManyAttempts($bizKey, self::FAILS_PER_BUSINESS)) {
            return 'Cek voucher sedang dibatasi sementara. Coba lagi nanti atau hubungi penjual voucher Anda.';
        }

        $cacheKey = "voucher-public:{$business->id}:" . sha1($code);
        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }
        if (!RateLimiter::attempt("voucher-lookup:{$business->id}", self::LOOKUPS_PER_MINUTE, fn () => true)) {
            return 'Sedang ramai. Coba lagi sekitar satu menit lagi.';
        }

        try {
            $data = VoucherLookup::fetch($business, $code);
        } catch (MixradiusException $e) {
            if ($e->getCode() === 404) {
                RateLimiter::hit($ipKey, 600);
                RateLimiter::hit($bizKey, 3600);

                return 'Voucher tidak ditemukan. Periksa lagi kodenya, termasuk huruf besar dan kecil.';
            }
            Log::warning('Cek voucher publik gagal: ' . $e->getMessage(), ['business_id' => $business->id]);

            return 'Data voucher belum bisa dimuat. Coba lagi beberapa saat lagi.';
        }

        // Pengunjung umum tidak melihat alamat perangkat maupun catatan internal
        $data['voucher'] = \Illuminate\Support\Arr::only($data['voucher'], ['code', 'status', 'is_active', 'product', 'limits', 'validity', 'validity_unit', 'first_login_at', 'expires_at', 'usage']);
        $data['sessions'] = $data['sessions'] === null ? null : array_map(
            fn ($s) => \Illuminate\Support\Arr::only($s, ['started_at', 'stopped_at', 'duration', 'download', 'upload', 'is_active']),
            array_slice($data['sessions'], 0, 11)
        );
        Cache::put($cacheKey, $data, self::CACHE_SECONDS);

        return $data;
    }
}
