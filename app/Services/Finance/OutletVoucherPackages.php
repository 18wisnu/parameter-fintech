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

    /** Harga paket yang seharusnya dibayar outlet menurut aturannya (satu jenis voucher). */
    public static function expectedPrice(Customer $outlet, int $qty, float $unitPrice): ?float
    {
        $margin = self::marginPerVoucher($outlet, $unitPrice);

        return $margin === null ? null : round($qty * ($unitPrice - $margin), 2);
    }

    /** Harga paket seharusnya untuk beberapa jenis voucher: [['qty' => .., 'unit_price' => ..], ...]. */
    public static function expectedForLines(Customer $outlet, iterable $lines): ?float
    {
        $total = 0.0;
        foreach ($lines as $l) {
            $e = self::expectedPrice($outlet, (int) $l['qty'], (float) $l['unit_price']);
            if ($e === null) {
                return null;
            }
            $total += $e;
        }

        return $total;
    }

    /**
     * Ringkasan satu setoran paket. Null bila isi paketnya belum diisi.
     * Setoran dibayar sekaligus untuk semua jenis voucher, jadi selisih per jenis dibagi
     * sebanding nilai vouchernya.
     */
    public static function package(Deposit $deposit): ?array
    {
        $lines = $deposit->relationLoaded('voucherLines') ? $deposit->voucherLines : $deposit->voucherLines()->get();
        $lines = $lines->filter(fn ($l) => $l->qty > 0 && $l->unit_price > 0)->values();
        if ($lines->isEmpty()) {
            return null;
        }

        $qty = (int) $lines->sum('qty');
        $face = (float) $lines->sum(fn ($l) => $l->qty * $l->unit_price);
        $paid = (float) $deposit->amount;
        $gap = $face - $paid;

        return [
            'qty' => $qty,
            'face' => $face,
            'paid' => $paid,
            'gap' => $gap,
            'paid_per_voucher' => $paid / $qty,
            'gap_per_voucher' => $gap / $qty,
            'gap_percent' => $face > 0 ? $gap / $face * 100 : 0,
            'lines' => $lines->map(function ($l) use ($face, $gap) {
                $lineFace = $l->qty * $l->unit_price;
                $share = $face > 0 ? $gap * $lineFace / $face : 0;

                return [
                    'label' => $l->label(),
                    'qty' => $l->qty,
                    'unit_price' => $l->unit_price,
                    'face' => $lineFace,
                    'gap' => $share,
                    'gap_per_voucher' => $share / $l->qty,
                ];
            })->all(),
        ];
    }

    /**
     * Ringkasan paket per outlet dari setoran yang sudah diterima, total dan per jenis voucher.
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

        $deposits = Deposit::with('voucherLines')->whereIn('customer_id', $ids)->where('status', 'approved')
            ->get(['id', 'customer_id', 'amount', 'approved_at', 'created_at']);

        return $deposits->groupBy('customer_id')->map(function (Collection $rows) use ($now) {
            $packages = $rows->map(fn (Deposit $d) => ($p = self::package($d)) ? $p + ['date' => $d->approved_at ?? $d->created_at] : null)
                ->filter()->sortBy('date')->values();

            $face = (float) $packages->sum('face');
            $paid = (float) $packages->sum('paid');
            $qty = (int) $packages->sum('qty');

            // Per jenis voucher: tiap setoran yang memuat jenis itu dihitung satu paket jenis tsb.
            $types = $packages->flatMap(fn ($p) => array_map(fn ($l) => $l + ['date' => $p['date']], $p['lines']))
                ->groupBy('label')->map(function (Collection $lines, $label) use ($now) {
                    $lines = $lines->sortBy('date')->values();
                    $q = (int) $lines->sum('qty');

                    return [
                        'label' => $label,
                        'unit_price' => (float) $lines->last()['unit_price'],
                        'qty' => $q,
                        'face' => (float) $lines->sum('face'),
                        'gap' => (float) $lines->sum('gap'),
                        'gap_per_voucher' => $q ? $lines->sum('gap') / $q : null,
                        'estimate' => self::estimateRemaining($lines, $now),
                    ];
                })->sortBy('unit_price')->values();

            $estimates = $types->pluck('estimate')->filter();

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
                'types' => $types->all(),
                // Total perkiraan sisa = jumlah perkiraan tiap jenis yang sudah bisa diperkirakan
                'estimate' => $estimates->isEmpty() ? null : ['remaining' => (int) $estimates->sum('remaining'), 'partial' => $estimates->count() < $types->count()],
            ];
        });
    }

    /** Aturan validasi isi paket: lines[i][product_id|product_name|qty|unit_price]. */
    public static function rules(): array
    {
        return [
            'lines' => 'nullable|array|max:20',
            'lines.*.product_id' => 'nullable|integer|min:1',
            'lines.*.product_name' => 'nullable|string|max:100',
            'lines.*.qty' => 'nullable|integer|min:1|max:100000',
            'lines.*.unit_price' => 'nullable|numeric|min:100|max:10000000|required_with:lines.*.qty',
        ];
    }

    /** Baris isi paket yang terisi (jumlah & harga), dari input yang sudah divalidasi. */
    public static function cleanLines(?array $lines): array
    {
        return collect($lines ?? [])
            ->filter(fn ($l) => is_array($l) && (int) ($l['qty'] ?? 0) > 0 && (float) ($l['unit_price'] ?? 0) > 0)
            ->map(fn ($l) => [
                'product_id' => !empty($l['product_id']) ? (int) $l['product_id'] : null,
                'product_name' => filled($l['product_name'] ?? null) ? trim($l['product_name']) : null,
                'qty' => (int) $l['qty'],
                'unit_price' => (float) $l['unit_price'],
            ])->values()->all();
    }

    /** Ganti isi paket setoran dengan baris baru (kosong = hapus isi paket). */
    public static function saveLines(Deposit $deposit, array $lines): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($deposit, $lines) {
            $deposit->voucherLines()->delete();
            foreach ($lines as $l) {
                $deposit->voucherLines()->create($l);
            }
        });
        $deposit->unsetRelation('voucherLines');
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
