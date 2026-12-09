<?php

namespace App\Services\Finance;

use App\Models\Customer;
use App\Models\Deposit;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Paket voucher gelondongan outlet.
 *
 * Server jaringan mencatat harga voucher baru saat voucher dipakai (nilai voucher),
 * sedangkan outlet membayar paket di muka dengan harga lebih murah (setoran, akun 4002).
 * Di sini dihitung:
 * - selisih = nilai voucher (jumlah × harga jual satuan) − harga paket yang dibayar
 *   = keuntungan outlet (bukan pengeluaran: pendapatan sudah dicatat bersih dari setoran);
 * - keuntungan outlet per voucher menurut aturan (persen / rupiah) dan menurut kenyataan;
 * - perkiraan sisa voucher di tangan outlet.
 */
class OutletVoucherPackages
{
    public const MARGIN_TYPES = ['percent' => 'Persen dari harga voucher', 'rupiah' => 'Rupiah per voucher'];

    /** Keuntungan outlet per voucher (Rp) menurut aturan outlet, atau null bila belum diatur. */
    public static function marginPerVoucher(Customer $outlet, float $unitPrice): ?float
    {
        $value = (float) $outlet->voucher_margin_value;
        if (!$outlet->voucher_margin_type || $value <= 0 || $unitPrice <= 0) {
            return null;
        }

        $margin = $outlet->voucher_margin_type === 'percent' ? $unitPrice * $value / 100 : $value;

        return round(min($margin, $unitPrice), 2);
    }

    /** Harga paket yang seharusnya dibayar outlet menurut aturannya. */
    public static function expectedPrice(Customer $outlet, int $qty, float $unitPrice): ?float
    {
        $margin = self::marginPerVoucher($outlet, $unitPrice);

        return $margin === null ? null : round($qty * ($unitPrice - $margin), 2);
    }

    /** Ringkasan satu setoran paket. Null bila isi paketnya belum diisi. */
    public static function package(Deposit $deposit): ?array
    {
        $qty = (int) $deposit->voucher_qty;
        $unit = (float) $deposit->voucher_unit_price;
        if ($qty <= 0 || $unit <= 0) {
            return null;
        }

        $face = $qty * $unit;
        $paid = (float) $deposit->amount;
        $gap = $face - $paid;

        return [
            'qty' => $qty,
            'unit_price' => $unit,
            'face' => $face,
            'paid' => $paid,
            'gap' => $gap,
            'paid_per_voucher' => $paid / $qty,
            'gap_per_voucher' => $gap / $qty,
            'gap_percent' => $face > 0 ? $gap / $face * 100 : 0,
        ];
    }

    /**
     * Ringkasan paket per outlet dari setoran yang sudah diterima.
     *
     * @param  iterable<int>  $outletIds
     * @return Collection<int, array> keyBy customer_id
     */
    public static function summarize(iterable $outletIds, ?Carbon $now = null): Collection
    {
        $now ??= now();
        $ids = collect($outletIds)->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $deposits = Deposit::whereIn('customer_id', $ids)->where('status', 'approved')
            ->get(['id', 'customer_id', 'amount', 'voucher_qty', 'voucher_unit_price', 'approved_at', 'created_at']);

        return $deposits->groupBy('customer_id')->map(function (Collection $rows) use ($now) {
            $packages = $rows->map(fn (Deposit $d) => ($p = self::package($d)) ? $p + ['date' => $d->approved_at ?? $d->created_at] : null)
                ->filter()->sortBy('date')->values();

            $face = (float) $packages->sum('face');
            $paid = (float) $packages->sum('paid');
            $qty = (int) $packages->sum('qty');

            return [
                'packages' => $packages->count(),
                'unrecorded' => $rows->count() - $packages->count(), // setoran tanpa isi paket
                'qty' => $qty,
                'face' => $face,
                'paid' => $paid,
                'gap' => $face - $paid,
                'gap_per_voucher' => $qty ? ($face - $paid) / $qty : null,
                'gap_percent' => $face > 0 ? ($face - $paid) / $face * 100 : null,
                'last' => $packages->last(),
                'estimate' => self::estimateRemaining($packages, $now),
            ];
        });
    }

    /**
     * Perkiraan sisa voucher dari pola beli: kecepatan jual rata-rata = voucher paket-paket sebelumnya
     * dibagi jarak hari dari paket pertama ke paket terakhir. Sisa = isi paket terakhir − terjual sejak itu.
     * Butuh minimal 2 paket; anggapan: outlet membeli paket baru ketika paket lama hampir habis.
     *
     * @return array{remaining: int, per_day: float, days_left: ?int}|null
     */
    public static function estimateRemaining(Collection $packages, Carbon $now): ?array
    {
        if ($packages->count() < 2) {
            return null;
        }

        // Dihitung per hari kalender supaya hasilnya tidak berubah tiap jam
        $first = Carbon::parse($packages->first()['date'])->startOfDay();
        $last = $packages->last();
        $lastDate = Carbon::parse($last['date'])->startOfDay();
        $days = max(1, (int) $first->diffInDays($lastDate));
        $perDay = $packages->slice(0, -1)->sum('qty') / $days;

        $sold = $perDay * max(0, (int) $lastDate->diffInDays($now->copy()->startOfDay()));
        $remaining = (int) max(0, round($last['qty'] - $sold));

        return [
            'remaining' => $remaining,
            'per_day' => round($perDay, 1),
            'days_left' => $perDay > 0 ? (int) floor($remaining / $perDay) : null,
        ];
    }
}
