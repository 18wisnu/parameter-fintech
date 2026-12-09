<?php

namespace App\Services\Finance;

use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\User;
use Carbon\Carbon;

/**
 * Menerima setoran kolektor: tagihan terkait dilunasi (layanan diperpanjang),
 * setoran lain langsung masuk buku kas. Dipakai saat setoran dikirim (tanpa konfirmasi)
 * maupun saat admin mengonfirmasi (bila fitur konfirmasi setoran aktif).
 *
 * Satu setoran bisa melunasi beberapa bulan (lihat DepositAllocator): tiap tagihan
 * mendapat baris buku kas sendiri sesuai bagian setorannya.
 *
 * @return array{0: string, 1: string} [jenis flash, pesan]
 */
class DepositProcessor
{
    public static function approve(Deposit $deposit, User $approver): array
    {
        if ($deposit->status === 'approved') {
            return ['info', 'Setoran ini sudah diterima.'];
        }

        $deposit->forceFill([
            'status' => 'approved',
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ])->save();
        $deposit->load('user');

        $links = $deposit->invoices()->get();
        if ($links->isEmpty() && $deposit->invoice_id) {
            // Setoran lama (sebelum ada tabel deposit_invoice)
            $legacy = Invoice::withoutGlobalScopes()->find($deposit->invoice_id);
            if ($legacy) {
                $legacy->setRelation('pivot', (object) ['amount' => $deposit->amount]);
                $links = collect([$legacy]);
            }
        }

        if ($links->isEmpty()) {
            Ledger::deposit($deposit, $approver);

            return ['success', 'Setoran diterima dan tercatat di buku kas.'];
        }

        $paid = [];
        $alreadyPaid = [];
        $lastUnpaid = $links->filter(fn (Invoice $i) => $i->status === 'unpaid')->keys()->last();

        foreach ($links as $key => $invoice) {
            $invoice->loadMissing('customer');
            $share = (float) $invoice->pivot->amount;

            if ($invoice->status === 'unpaid') {
                $paid[] = Ledger::payInvoice($invoice, 'collector', $approver, $deposit, null, $share, notify: $key === $lastUnpaid);
                continue;
            }

            // Tagihan sudah dilunasi lewat jalur lain sebelum setoran ini dikonfirmasi: uang tetap
            // dicatat (kolektor memegangnya) tetapi ditandai supaya admin bisa mengembalikan.
            $label = DepositAllocator::monthLabel(Carbon::parse($invoice->period_date));
            if ($share > 0) {
                Ledger::deposit($deposit, $approver, $share, "PERIKSA: tagihan {$invoice->invoice_number} ({$label}) sudah lunas sebelumnya — kemungkinan bayar dobel");
            }
            $alreadyPaid[] = "{$invoice->invoice_number} ({$label})";
        }

        if (!$paid) {
            return ['warning', 'Setoran diterima, tetapi tagihan ' . implode(', ', $alreadyPaid)
                . ' ternyata sudah lunas sebelumnya. Uangnya dicatat di buku kas dengan tanda PERIKSA: kemungkinan pembayaran dobel, cek dan kembalikan ke pelanggan bila perlu.'];
        }

        if (count($paid) === 1 && !$alreadyPaid) {
            $invoice = $paid[0];
            $base = "Setoran diterima, tagihan {$invoice->invoice_number} LUNAS dan tercatat di buku kas.";
        } else {
            $periods = array_map(fn (Invoice $i) => ['period' => Carbon::parse($i->period_date)], $paid);
            $base = sprintf('Setoran diterima, %d bulan (%s) LUNAS dan tercatat di buku kas.', count($paid), DepositAllocator::rangeLabel($periods));
        }

        if ($alreadyPaid) {
            $base .= ' Perhatian: tagihan ' . implode(', ', $alreadyPaid) . ' ternyata sudah lunas sebelumnya, bagiannya ditandai PERIKSA di buku kas.';
        }

        $failed = array_values(array_filter($paid, fn (Invoice $i) => $i->renewal_status === 'failed'));
        if ($failed) {
            return ['warning', $base . ' Tetapi layanan internet belum berhasil diperpanjang: ' . $failed[0]->renewal_error . ' Sistem akan mencoba ulang otomatis.'];
        }

        $last = end($paid);
        if ($last->renewal_status === 'success') {
            return ['success', $base . ' Internet aktif' . ($last->renewal_new_expiry ? ' s/d ' . $last->renewal_new_expiry->format('d M Y') : '') . '.'];
        }

        return [$alreadyPaid ? 'warning' : 'success', $base];
    }
}
