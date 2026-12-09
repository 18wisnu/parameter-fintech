<?php

namespace App\Services\Finance;

use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\Billing\InvoiceGenerator;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menentukan periode (bulan) yang dilunasi setoran kolektor & mencegah pembayaran dobel.
 *
 *  - Tagihan yang sudah lunas, sudah dibayar di server (void), atau sedang dipegang setoran
 *    lain (menunggu konfirmasi / diterima) tidak bisa dibayar lagi.
 *  - Bayar 1, 3, 6 atau 12 bulan: tagihan belum bayar paling lama dulu, lalu bulan-bulan
 *    berikutnya (tagihannya dibuat saat itu juga tanpa notifikasi).
 *  - Bila bulan ini sudah terbayar, setoran ditolak dengan pesan "sudah terbayar" kecuali
 *    kolektor menyatakan pelanggan memang membayar di muka.
 *  - Penjaga terakhir ada di database: UNIQUE(invoice_id) pada deposit_invoice + kunci baris
 *    pelanggan selama menyimpan, sehingga dua kolektor yang menekan "Kirim" bersamaan tetap
 *    hanya satu yang tersimpan.
 */
class DepositAllocator
{
    public const MONTH_OPTIONS = [1, 3, 6, 12];

    /** Batas pencarian bulan ke depan (mis. pelanggan belum mulai berlangganan). */
    private const MAX_LOOKAHEAD = 36;

    /** Pelanggan langganan bulanan (bukan outlet voucher) yang punya tarif → setorannya melunasi tagihan. */
    public static function billable(Customer $customer): bool
    {
        return $customer->type !== Customer::OUTLET_TYPE && (float) $customer->package_fee > 0;
    }

    /** ID tagihan pelanggan yang sudah dipegang setoran yang masih berlaku. */
    public static function claimedInvoiceIds(Customer $customer): array
    {
        return DB::table('deposit_invoice')
            ->join('invoices', 'invoices.id', '=', 'deposit_invoice.invoice_id')
            ->where('invoices.customer_id', $customer->id)
            ->pluck('deposit_invoice.invoice_id')->all();
    }

    /**
     * Periode yang akan dilunasi bila pelanggan membayar $months bulan.
     *
     * @return list<array{period: Carbon, invoice: ?Invoice, amount: float}>
     */
    public static function periods(Customer $customer, int $months): array
    {
        $invoices = Invoice::withoutGlobalScopes()->where('customer_id', $customer->id)
            ->orderBy('period_date')->orderBy('id')->get();
        $claimed = self::claimedInvoiceIds($customer);

        $result = [];
        foreach ($invoices as $invoice) {
            if (count($result) >= $months) {
                break;
            }
            if ($invoice->status === 'unpaid' && !in_array($invoice->id, $claimed)) {
                $result[] = ['period' => Carbon::parse($invoice->period_date)->startOfMonth(), 'invoice' => $invoice, 'amount' => (float) $invoice->amount];
            }
        }

        // Bulan-bulan berikutnya yang belum ada tagihannya
        $last = $invoices->max('period_date');
        $cursor = now()->startOfMonth();
        if ($last && Carbon::parse($last)->startOfMonth()->addMonthNoOverflow()->gt($cursor)) {
            $cursor = Carbon::parse($last)->startOfMonth()->addMonthNoOverflow();
        }

        $probe = clone $customer; // perkiraan biaya pasang hanya sekali
        for ($i = 0; count($result) < $months && $i < self::MAX_LOOKAHEAD; $i++, $cursor = $cursor->copy()->addMonthNoOverflow()) {
            if (InvoiceGenerator::coversPeriod($customer, $cursor)) {
                continue; // sudah dibayar di server jaringan
            }
            $calc = InvoiceGenerator::lines($probe, $cursor);
            if ($calc === null || $calc['total'] <= 0) {
                continue;
            }
            if ($calc['installation']) {
                $probe->installation_billed = true;
            }
            $result[] = ['period' => $cursor->copy(), 'invoice' => null, 'amount' => (float) $calc['total']];
        }

        return $result;
    }

    /**
     * Ringkasan untuk form setoran: siapa yang sudah membayar bulan ini & pilihan 1/3/6/12 bulan.
     */
    public static function summary(Customer $customer): array
    {
        if (!self::billable($customer)) {
            return ['billable' => false];
        }

        $options = [];
        foreach (self::MONTH_OPTIONS as $m) {
            $periods = self::periods($customer, $m);
            $options[] = [
                'months' => $m,
                'count' => count($periods),
                'label' => self::rangeLabel($periods),
                'total' => array_sum(array_column($periods, 'amount')),
            ];
        }

        $first = self::periods($customer, 1)[0]['period'] ?? null;
        $alreadyPaid = $first === null || $first->gt(now()->startOfMonth());

        return [
            'billable' => true,
            'already_paid' => $alreadyPaid,
            'paid_info' => $alreadyPaid ? self::paidInfo($customer, ($first ?? now())->copy()->subMonthNoOverflow()) : null,
            'unpaid' => Invoice::withoutGlobalScopes()->where('customer_id', $customer->id)->where('status', 'unpaid')
                ->whereNotIn('id', self::claimedInvoiceIds($customer))->orderBy('period_date')->get()
                ->map(fn (Invoice $i) => self::monthLabel(Carbon::parse($i->period_date)))->values()->all(),
            'options' => $options,
        ];
    }

    /**
     * Simpan setoran langganan: tentukan periode, buat tagihan bulan depan bila perlu,
     * lalu kunci tagihan-tagihan itu untuk setoran ini. Melempar ValidationException
     * (pesan untuk kolektor) bila sudah terbayar.
     */
    public static function createDeposit(Customer $customer, array $attributes, int $months, bool $prepay): Deposit
    {
        try {
            return DB::transaction(function () use ($customer, $attributes, $months, $prepay) {
                // Kunci baris pelanggan: setoran untuk pelanggan yang sama diproses satu per satu
                $customer = Customer::withoutGlobalScopes()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

                $periods = self::periods($customer, $months);
                if (!$periods) {
                    throw ValidationException::withMessages(['customer_id' => "Tidak ada tagihan {$customer->name} yang bisa dibayar."]);
                }

                $current = now()->startOfMonth();
                if (!$prepay && $periods[0]['period']->gt($current)) {
                    throw ValidationException::withMessages(['customer_id' => self::alreadyPaidMessage($customer, $periods[0]['period'])]);
                }

                $generator = new InvoiceGenerator(\App\Models\Business::findOrFail($customer->business_id));
                foreach ($periods as &$p) {
                    if (!$p['invoice']) {
                        $p['invoice'] = $generator->createFor($customer, $p['period'], notify: false);
                        if (!$p['invoice']) {
                            throw ValidationException::withMessages(['customer_id' => 'Tagihan ' . self::monthLabel($p['period']) . ' tidak bisa dibuat. Hubungi admin.']);
                        }
                    }
                }
                unset($p);

                $deposit = Deposit::create([
                    'description' => mb_strimwidth(($attributes['description'] ?? $customer->name) . ' · ' . self::rangeLabel($periods), 0, 255),
                ] + $attributes + [
                    'customer_id' => $customer->id,
                    'invoice_id' => $periods[0]['invoice']->id,
                    'months' => count($periods),
                ]);

                $remaining = (float) $deposit->amount;
                $now = now();
                foreach ($periods as $i => $p) {
                    $share = $i === count($periods) - 1 ? $remaining : min($remaining, (float) $p['invoice']->amount);
                    $remaining -= $share;
                    // UNIQUE(invoice_id): gagal bila kolektor lain baru saja memegang tagihan ini
                    DB::table('deposit_invoice')->insert([
                        'deposit_id' => $deposit->id, 'invoice_id' => $p['invoice']->id,
                        'amount' => $share, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                return $deposit;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['customer_id' => "Tagihan {$customer->name} baru saja dibayar oleh petugas lain. Setoran tidak disimpan supaya tidak dobel."]);
        }
    }

    /** Lepas kunci tagihan (setoran dibatalkan / pembayaran dihapus) supaya bisa dibayar lagi. */
    public static function release(?int $depositId = null, ?int $invoiceId = null): void
    {
        DB::table('deposit_invoice')
            ->when($depositId, fn ($q) => $q->where('deposit_id', $depositId))
            ->when($invoiceId, fn ($q) => $q->where('invoice_id', $invoiceId))
            ->when(!$depositId && !$invoiceId, fn ($q) => $q->whereRaw('1 = 0'))
            ->delete();
    }

    public static function alreadyPaidMessage(Customer $customer, Carbon $nextPeriod): string
    {
        $info = self::paidInfo($customer, $nextPeriod->copy()->subMonthNoOverflow());

        return "{$customer->name} SUDAH TERBAYAR untuk {$info}. Setoran tidak disimpan supaya tidak dobel. "
            . 'Jika pelanggan memang membayar di muka untuk ' . self::monthLabel($nextPeriod) . ' dan seterusnya, centang "Bayar di muka".';
    }

    /** "Desember 2026 (disetor Budi, 09 Des 2026)" — siapa yang melunasi periode itu. */
    public static function paidInfo(Customer $customer, Carbon $period): string
    {
        $label = self::monthLabel($period);
        $invoice = Invoice::withoutGlobalScopes()->where('customer_id', $customer->id)
            ->whereDate('period_date', $period->copy()->startOfMonth()->toDateString())
            ->where('status', '!=', 'unpaid')->latest('id')->first()
            ?? Invoice::withoutGlobalScopes()->where('customer_id', $customer->id)
                ->whereDate('period_date', $period->copy()->startOfMonth()->toDateString())->latest('id')->first();

        if (!$invoice) {
            return $customer->due_date
                ? $label . ' (masa aktif di server s/d ' . Carbon::parse($customer->due_date)->locale('id')->translatedFormat('d M Y') . ')'
                : $label;
        }

        $deposit = Deposit::withoutGlobalScopes()->with('user')
            ->whereIn('id', DB::table('deposit_invoice')->where('invoice_id', $invoice->id)->pluck('deposit_id'))->first();
        if ($deposit) {
            return $label . ' (disetor ' . ($deposit->user->name ?? '-') . ', ' . $deposit->created_at->format('d/m/Y H:i')
                . ($deposit->status === 'pending' ? ', menunggu konfirmasi admin' : '') . ')';
        }

        if ($invoice->status === 'void') {
            return $label . ' (dibayar di server jaringan)';
        }

        $trx = Transaction::withoutGlobalScopes()->with('user')->where('invoice_id', $invoice->id)->where('type', 'income')->latest('id')->first();

        return $label . ($trx ? ' (dicatat ' . ($trx->user->name ?? '-') . ', ' . $trx->created_at->format('d/m/Y H:i') . ')' : '');
    }

    public static function monthLabel(Carbon $period): string
    {
        return $period->copy()->locale('id')->translatedFormat('F Y');
    }

    /** "Desember 2026" atau "Desember 2026 – Februari 2027". */
    public static function rangeLabel(array $periods): string
    {
        if (!$periods) {
            return '-';
        }
        $first = self::monthLabel($periods[0]['period']);
        $last = self::monthLabel($periods[count($periods) - 1]['period']);

        return $first === $last ? $first : "{$first} – {$last}";
    }
}
