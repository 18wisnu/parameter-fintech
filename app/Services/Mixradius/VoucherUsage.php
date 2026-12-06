<?php

namespace App\Services\Mixradius;

use Carbon\Carbon;

/** Ringkasan pemakaian satu voucher hotspot dari data server: terpakai, sisa waktu pakai, sisa masa berlaku. */
class VoucherUsage
{
    /** Waktu dari server tidak menyebut zona; panel memakai waktu Indonesia Barat. */
    public const TZ = 'Asia/Jakarta';

    private const UNITS = ['minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800, 'month' => 2592000];
    private const UNIT_LABELS = ['minute' => 'menit', 'hour' => 'jam', 'day' => 'hari', 'week' => 'minggu', 'month' => 'bulan'];

    /**
     * @param array $voucher data GET /v1/vouchers/{code}
     * @param array|null $session sesi yang sedang berjalan (GET /v1/radius/sessions/{username})
     */
    public static function summarize(array $voucher, ?array $session = null): array
    {
        $product = $voucher['product'] ?? [];
        // Total dari server sudah memuat sesi berjalan, jadi tidak dijumlah lagi (max hanya pengaman)
        $used = max((int) ($voucher['usage']['total_time'] ?? 0), (int) ($session['duration'] ?? 0));

        // Batas yang benar-benar terpasang di server; kalau tidak ada, hitung dari paket
        $limit = array_key_exists('time_seconds', $voucher['limits'] ?? [])
            ? ((int) $voucher['limits']['time_seconds'] ?: null)
            : self::seconds($product['time_limit'] ?? null, $product['time_unit'] ?? null);
        $quotaLeft = $limit === null ? null : max(0, $limit - $used);

        $expires = self::date($voucher['expires_at'] ?? null);
        $validLeft = $expires ? max(0, $expires->getTimestamp() - now()->getTimestamp()) : null;

        $download = (int) ($voucher['usage']['total_download'] ?? 0);
        $upload = (int) ($voucher['usage']['total_upload'] ?? 0);
        $quota = (int) ($voucher['limits']['quota_bytes'] ?? 0) ?: null;
        $left = array_filter([$quotaLeft, $validLeft], fn ($v) => $v !== null);
        $usable = !in_array($voucher['status'] ?? null, ['expired', 'disabled'], true) && ($voucher['is_active'] ?? true);

        return [
            // Sisa yang berlaku: mana yang habis duluan, jam pakai atau masa berlaku (null = tanpa batas)
            'left' => $usable ? ($left ? min($left) : null) : 0,
            'download' => $download,
            'upload' => $upload,
            'data_limit' => $quota,
            'data_left' => $quota ? max(0, $quota - $download - $upload) : null,
            'online' => $session !== null || !empty($voucher['usage']['is_online']),
            'sessions' => (int) ($voucher['usage']['total_sessions'] ?? 0),
            'used' => $used,
            'limit' => $limit,
            'quota_left' => $quotaLeft,
            'percent' => $limit ? min(100, (int) round($used / $limit * 100)) : null,
            'first_login' => self::date($voucher['first_login_at'] ?? null),
            'expires' => $expires,
            'valid_left' => $validLeft,
            'validity' => self::amount($voucher['validity'] ?? $product['validity'] ?? null, $voucher['validity_unit'] ?? $product['validity_unit'] ?? null),
        ];
    }

    /** 93784 → "1 hari 2 jam 3 menit" */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds > 0 ? 'kurang dari 1 menit' : '0 menit';
        }
        $parts = ['hari' => intdiv($seconds, 86400), 'jam' => intdiv($seconds % 86400, 3600), 'menit' => intdiv($seconds % 3600, 60)];

        return collect($parts)->filter()->map(fn ($n, $u) => "{$n} {$u}")->implode(' ');
    }

    public static function bytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        for ($i = 0; $bytes >= 1024 && $i < 4; $i++) {
            $bytes /= 1024;
        }

        return number_format($bytes, $i ? 1 : 0, ',', '.') . ' ' . $units[$i];
    }

    private static function unit(?string $unit): string
    {
        return rtrim(strtolower(trim((string) $unit)), 's'); // "DAY", "days", "minute"
    }

    private static function seconds($amount, ?string $unit): ?int
    {
        $factor = self::UNITS[self::unit($unit)] ?? null;

        return is_numeric($amount) && $amount > 0 && $factor ? (int) ($amount * $factor) : null;
    }

    private static function amount($amount, ?string $unit): ?string
    {
        return is_numeric($amount) && $amount > 0 ? $amount . ' ' . (self::UNIT_LABELS[self::unit($unit)] ?? $unit) : null;
    }

    public static function date(?string $value): ?Carbon
    {
        try {
            return filled($value) && !str_starts_with($value, '0000') ? Carbon::parse($value, self::TZ)->timezone(self::TZ) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
