<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Notify\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Notifikasi terjadwal tiap pagi (WIB):
 *  - pengingat jatuh tempo ke pelanggan (H-3, H-1, hari H) untuk tagihan belum lunas
 *  - daftar tagihan belum lunas ke tiap kolektor (pelanggan yang dipegang kolektor tsb.)
 *  - pengingat langganan NetBill ke pemilik (H-7, H-3, H-1)
 * Aman dijalankan berulang: setiap pesan punya kunci unik per hari.
 */
class SendDailyNotifications extends Command
{
    protected $signature = 'notifications:daily';

    protected $description = 'Kirim pengingat jatuh tempo, daftar tagihan kolektor & pengingat langganan';

    private const DUE_OFFSETS = [3 => 'dalam 3 hari', 1 => 'besok', 0 => 'hari ini'];
    private const SUBSCRIPTION_OFFSETS = [7 => 'dalam 7 hari', 3 => 'dalam 3 hari', 1 => 'besok'];

    public function handle(): int
    {
        $today = Carbon::today('Asia/Jakarta')->startOfDay();
        $total = 0;

        foreach (Business::whereNull('deletion_scheduled_at')->get() as $business) {
            $notifier = Notifier::for($business);
            $unpaid = Invoice::withoutGlobalScope('tenant')->where('business_id', $business->id)
                ->where('status', 'unpaid')->with('customer')->orderBy('period_date')->get()
                ->filter(fn ($i) => $i->customer && $i->customer->status !== 'inactive');

            // 1. Pengingat jatuh tempo
            foreach ($unpaid as $invoice) {
                $days = (int) $today->diffInDays($notifier->dueDate($invoice->customer, $invoice->period_date), false);
                if (isset(self::DUE_OFFSETS[$days])) {
                    $total += $notifier->toCustomer('due_reminder', $invoice->customer,
                        $notifier->invoiceVars($invoice) + ['sisa_hari' => self::DUE_OFFSETS[$days]],
                        "due:{$invoice->id}:{$days}");
                }
            }

            // 2. Daftar tagihan per kolektor
            $byCollector = $unpaid->toBase()->groupBy(fn ($i) => (string) $i->customer->collector_id)->reject(fn ($v, $k) => $k === '');
            foreach ($byCollector as $collectorId => $invoices) {
                $collector = User::find($collectorId);
                if (!$collector || $collector->roleIn($business->id) !== 'kolektor') {
                    continue;
                }
                $list = $invoices->take(30)->map(fn ($i) => '• ' . $i->customer->name . ' — ' . Notifier::rupiah($i->amount)
                    . ' (' . Carbon::parse($i->period_date)->locale('id')->translatedFormat('M Y') . ')')->implode("\n");
                if ($invoices->count() > 30) {
                    $list .= "\n…dan " . ($invoices->count() - 30) . ' lainnya di aplikasi.';
                }
                $total += $notifier->toStaff('staff_collector_daily', [
                    'nama' => $collector->name,
                    'jumlah_tagihan' => $invoices->count(),
                    'total' => Notifier::rupiah($invoices->sum('amount')),
                    'daftar' => $list,
                ], [$collector->id], "collector:{$collector->id}:{$today->toDateString()}");
            }

            // 3. Langganan NetBill segera berakhir
            $end = $business->accessEndsAt();
            if ($end && in_array($business->subscriptionStatus(), ['trial', 'active'], true)) {
                $days = (int) $today->diffInDays($end->copy()->startOfDay(), false);
                if (isset(self::SUBSCRIPTION_OFFSETS[$days])) {
                    $total += $notifier->toStaff('staff_subscription', [
                        'tanggal' => $end->locale('id')->translatedFormat('d F Y'),
                        'sisa_hari' => self::SUBSCRIPTION_OFFSETS[$days],
                    ], null, "subscription:{$end->toDateString()}:{$days}");
                }
            }
        }

        $this->info("{$total} notifikasi diantrekan.");

        return self::SUCCESS;
    }
}
