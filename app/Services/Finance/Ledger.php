<?php

namespace App\Services\Finance;

use App\Models\ChartOfAccount;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Mixradius\ServiceRenewal;
use Illuminate\Support\Facades\DB;

/**
 * Satu pintu pencatatan buku kas: pembayaran tagihan, setoran kolektor & pengeluaran.
 * Setiap baris menyimpan petugas, sumber (tagihan/setoran/pengeluaran), referensi,
 * metode, bukti dan catatan supaya buku kas bisa ditelusuri lengkap.
 */
class Ledger
{
    /**
     * Lunasi tagihan + catat pemasukan + buka isolir, lalu perpanjang layanan di server.
     * Mengembalikan invoice terbaru (dengan status perpanjangan).
     *
     * $amount: bagian setoran untuk tagihan ini (setoran beberapa bulan dibagi per tagihan).
     * $notify: false untuk tagihan selain yang terakhir dari setoran beberapa bulan, supaya
     * pelanggan tidak menerima banyak pesan sekaligus.
     */
    public static function payInvoice(Invoice $invoice, string $method, ?User $by, ?Deposit $deposit = null, ?string $notes = null, ?float $amount = null, bool $notify = true): Invoice
    {
        $invoice->loadMissing('customer');
        $amount ??= $deposit ? (float) $deposit->amount : (float) $invoice->amount;

        DB::transaction(function () use ($invoice, $method, $by, $deposit, $notes, $amount) {
            $invoice->update(['status' => 'paid', 'void_reason' => null]);

            if ($invoice->customer && $invoice->customer->is_isolated) {
                $invoice->customer->update(['is_isolated' => false, 'status' => $invoice->customer->status === 'isolated' ? 'active' : $invoice->customer->status]);
            }

            $period = \Carbon\Carbon::parse($invoice->period_date)->locale('id')->translatedFormat('F Y');
            $customer = $invoice->customer;

            self::write([
                'business_id' => $invoice->business_id,
                'type' => 'income',
                'account_id' => ChartOfAccount::byCode(ChartOfAccount::PENDAPATAN_INTERNET)->id,
                'source_account_id' => ChartOfAccount::byCode(ChartOfAccount::KAS)->id,
                'amount' => $amount,
                'customer_id' => $invoice->customer_id,
                'user_id' => $deposit?->user_id ?? $by?->id,
                'invoice_id' => $invoice->id,
                'deposit_id' => $deposit?->id,
                'reference' => $invoice->invoice_number,
                'payment_method' => $deposit ? 'collector' : $method,
                'proof_image' => $deposit?->proof_image,
                'description' => sprintf('Pembayaran internet %s — %s%s', $period, $customer->name ?? '-',
                    $customer?->displayCode() ? ' (' . $customer->displayCode() . ')' : ''),
                'notes' => self::joinNotes([
                    $deposit ? 'Setoran oleh ' . ($deposit->user->name ?? '-') : null,
                    $deposit && (int) $deposit->months > 1
                        ? sprintf('Bagian dari setoran %d bulan (STR-%05d, total Rp %s)', $deposit->months, $deposit->id, number_format($deposit->amount, 0, ',', '.')) : null,
                    $deposit && $amount !== (float) $invoice->amount
                        ? 'Nominal tagihan Rp ' . number_format($invoice->amount, 0, ',', '.') : null,
                    $by && $deposit && $by->id !== $deposit->user_id ? 'Dikonfirmasi ' . $by->name : null,
                    !$deposit && $by ? 'Dicatat oleh ' . $by->name : null,
                    $notes,
                ]),
                'is_locked' => true,
            ]);
        });

        // Notifikasi lunas ke pelanggan & pembayaran masuk ke pemilik/admin
        if ($notify && $invoice->customer && ($business = \App\Models\Business::find($invoice->business_id))) {
            $notifier = \App\Services\Notify\Notifier::for($business);
            $vars = $notifier->invoiceVars($invoice) + ['tanggal' => now()->locale('id')->translatedFormat('d F Y')];
            $notifier->toCustomer('payment_received', $invoice->customer, $vars, "paid:{$invoice->id}");
            $notifier->toStaff('staff_payment', $vars + ['petugas' => $deposit?->user?->name ?? $by?->name ?? '-'], null, "paid-staff:{$invoice->id}");
        }

        $label = $deposit ? 'Setoran kolektor: ' . ($deposit->user->name ?? '-') : 'Dibayar via admin: ' . ($by->name ?? '-');

        return ServiceRenewal::afterPaid($invoice->fresh(), $method === 'transfer' ? 'bank_transfer' : 'cash', $label);
    }

    /**
     * Setoran yang tidak terkait tagihan (mis. penjualan voucher reseller), atau bagian setoran
     * yang tagihannya ternyata sudah lunas lebih dulu ($amount + $notes menjelaskan).
     */
    public static function deposit(Deposit $deposit, ?User $by, ?float $amount = null, ?string $notes = null): Transaction
    {
        $deposit->loadMissing('customer', 'user');
        $customer = $deposit->customer;
        // Voucher = setoran dari Outlet (tipe reseller di aplikasi = Outlet di server). Hotspot langganan dibayar bulanan seperti PPPoE.
        $isVoucher = $customer?->type === 'reseller';
        $account = match (true) {
            $isVoucher => ChartOfAccount::PENDAPATAN_VOUCHER,
            in_array($customer?->type, ['pppoe', 'hotspot', 'general'], true) => ChartOfAccount::PENDAPATAN_INTERNET,
            default => ChartOfAccount::PENDAPATAN_LAIN,
        };

        return self::write([
            'business_id' => $deposit->business_id,
            'type' => 'income',
            'account_id' => ChartOfAccount::byCode($account)->id,
            'source_account_id' => ChartOfAccount::byCode(ChartOfAccount::KAS)->id,
            'amount' => $amount ?? $deposit->amount,
            'customer_id' => $deposit->customer_id,
            'user_id' => $deposit->user_id,
            'deposit_id' => $deposit->id,
            'reference' => 'STR-' . str_pad((string) $deposit->id, 5, '0', STR_PAD_LEFT),
            'payment_method' => 'collector',
            'proof_image' => $deposit->proof_image,
            'description' => ($isVoucher ? 'Setoran voucher — ' : 'Setoran — ') . ($deposit->description ?: ($customer->name ?? '-')),
            'notes' => self::joinNotes([
                'Setoran oleh ' . ($deposit->user->name ?? '-'),
                $by && $by->id !== $deposit->user_id ? 'Dikonfirmasi ' . $by->name : null,
                $notes,
            ]),
            'is_locked' => true,
        ]);
    }

    public static function expense(Expense $expense, ChartOfAccount $account, ChartOfAccount $source, ?User $by, ?string $notes = null): Transaction
    {
        return self::write([
            'business_id' => $expense->business_id,
            'date' => $expense->transaction_date,
            'type' => 'expense',
            'account_id' => $account->id,
            'source_account_id' => $source->id,
            'amount' => $expense->amount,
            'user_id' => $by?->id,
            'expense_id' => $expense->id,
            'reference' => 'PGL-' . str_pad((string) $expense->id, 5, '0', STR_PAD_LEFT),
            'payment_method' => $source->code === ChartOfAccount::KAS ? 'cash' : 'transfer',
            'proof_image' => $expense->proof_image,
            'description' => $expense->description,
            'notes' => self::joinNotes([$notes, $by ? 'Dicatat oleh ' . $by->name : null]),
            'is_locked' => false,
        ]);
    }

    private static function write(array $attributes): Transaction
    {
        $trx = new Transaction($attributes + ['date' => now()->toDateString()]);
        if (!empty($attributes['business_id'])) {
            $trx->business_id = $attributes['business_id'];
        }
        $trx->save();

        return $trx;
    }

    private static function joinNotes(array $parts): ?string
    {
        $parts = array_values(array_filter($parts, fn ($p) => $p !== null && $p !== ''));

        return $parts ? implode(' · ', $parts) : null;
    }
}
