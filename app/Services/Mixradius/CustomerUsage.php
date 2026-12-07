<?php

namespace App\Services\Mixradius;

use Carbon\Carbon;

/** Masa aktif dan pemakaian data satu pelanggan, dihitung dari data layanan & riwayat sesi di server. */
class CustomerUsage
{
    public const CHART_DAYS = 30;

    /**
     * Jumlah pemakaian bulan ini, bulan lalu, dan per hari (30 hari terakhir).
     * Server hanya mencatat total per sesi, jadi sesi yang melewati beberapa hari dibagi rata menurut lamanya.
     *
     * @param array $sessions data GET /v1/radius/sessions/{username}
     */
    public static function summarize(array $sessions, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(VoucherUsage::TZ);
        $thisMonth = $now->copy()->startOfMonth();
        $lastMonth = $thisMonth->copy()->subMonthNoOverflow();

        $daily = [];
        $since = null;
        foreach ($sessions as $s) {
            $start = VoucherUsage::date($s['started_at'] ?? null);
            if (!$start) {
                continue;
            }
            $since = $since === null || $start->lt($since) ? $start : $since;
            $down = (int) ($s['download'] ?? 0);
            $up = (int) ($s['upload'] ?? 0);
            $end = VoucherUsage::date($s['stopped_at'] ?? null) ?? $start->copy()->addSeconds((int) ($s['duration'] ?? 0));
            $end = $end->gt($now) ? $now : $end;
            $length = $end->getTimestamp() - $start->getTimestamp();

            for ($from = $start->copy(); ; $from = $next) {
                $next = $from->copy()->addDay()->startOfDay();
                $part = $length > 0 ? (min($next->getTimestamp(), $end->getTimestamp()) - $from->getTimestamp()) / $length : 1;
                $day = $from->toDateString();
                $daily[$day]['download'] = ($daily[$day]['download'] ?? 0) + $down * $part;
                $daily[$day]['upload'] = ($daily[$day]['upload'] ?? 0) + $up * $part;
                if ($length <= 0 || $next->gte($end)) {
                    break;
                }
            }
        }

        $days = [];
        for ($i = self::CHART_DAYS - 1; $i >= 0; $i--) {
            $date = $now->copy()->startOfDay()->subDays($i);
            $d = $daily[$date->toDateString()] ?? ['download' => 0, 'upload' => 0];
            $days[] = ['date' => $date, 'download' => $d['download'], 'upload' => $d['upload'], 'total' => $d['download'] + $d['upload']];
        }

        return [
            'this_month' => self::month($daily, $thisMonth, $since),
            'last_month' => self::month($daily, $lastMonth, $since),
            'days' => $days,
            'max' => max(array_column($days, 'total')),
        ];
    }

    /** null = server belum punya catatan di bulan itu; since = catatan baru mulai di tengah bulan. */
    private static function month(array $daily, Carbon $month, ?Carbon $since): ?array
    {
        if (!$since || $since->gte($month->copy()->addMonthNoOverflow())) {
            return null;
        }
        $rows = array_filter($daily, fn ($day) => str_starts_with($day, $month->format('Y-m-')), ARRAY_FILTER_USE_KEY);
        $down = array_sum(array_column($rows, 'download'));
        $up = array_sum(array_column($rows, 'upload'));

        return ['download' => $down, 'upload' => $up, 'total' => $down + $up, 'since' => $since->toDateString() > $month->toDateString() ? $since : null];
    }

    /**
     * Masa aktif, jatuh tempo, dan masa tenggang dalam bentuk [nilai, keterangan].
     * Server tidak punya jumlah hari tenggang, hanya aturan saat jatuh tempo (expiry_policy).
     */
    public static function term(?string $dueDate, ?array $service = null): array
    {
        $fmt = fn (Carbon $d) => $d->locale('id')->translatedFormat('d M Y');
        $due = VoucherUsage::date($dueDate)?->startOfDay();
        $days = $due ? (int) round(now(VoucherUsage::TZ)->startOfDay()->diffInDays($due, false)) : null;
        $renewed = VoucherUsage::date($service['last_renewed_at'] ?? null);

        return [
            'Masa aktif' => [match (true) {
                $days === null => $service ? 'Tanpa batas' : '—',
                $days > 0 => "Sisa {$days} hari",
                $days === 0 => 'Habis hari ini',
                default => 'Habis ' . abs($days) . ' hari lalu',
            }, $renewed ? 'Diperpanjang ' . $fmt($renewed) : null],
            'Jatuh tempo' => [$due ? $fmt($due) : '—', null],
            'Masa tenggang' => match ($service['expiry_policy'] ?? null) {
                'suspend' => ['Tidak ada', 'Isolir otomatis saat jatuh tempo'],
                'keep_connected' => ['Tanpa isolir', 'Tetap tersambung setelah jatuh tempo'],
                default => ['—', null],
            },
        ];
    }
}
