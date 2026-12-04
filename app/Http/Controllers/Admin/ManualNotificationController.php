<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Invoice;
use App\Services\Notify\Notifier;
use Illuminate\Http\Request;

/** Kirim notifikasi manual dari admin: per tagihan, per pelanggan (teks bebas), atau pengingat massal sesuai filter tagihan. */
class ManualNotificationController extends Controller
{
    private function notifier(): Notifier
    {
        return Notifier::for(Business::findOrFail(auth()->user()->current_business_id));
    }

    private function result(int $queued, string $name): \Illuminate\Http\RedirectResponse
    {
        return $queued > 0
            ? back()->with('success', "Pesan untuk {$name} masuk antrean ({$queued} pesan). Status bisa dilihat di riwayat Notifikasi.")
            : back()->with('error', "Pesan untuk {$name} tidak terkirim: kanal belum diatur atau pelanggan belum punya No. HP / Telegram / email.");
    }

    /** Tombol "Kirim" di baris tagihan: tagihan / pengingat (belum bayar) atau bukti bayar (lunas). */
    public function invoice(Request $request, $id)
    {
        $invoice = Invoice::with('customer')->findOrFail($id); // tenant scope
        abort_unless($invoice->customer, 404);
        $kind = $request->validate(['kind' => 'required|in:invoice,reminder,receipt'])['kind'];

        if ($kind === 'receipt' && $invoice->status !== 'paid') {
            return back()->with('error', 'Bukti bayar hanya untuk tagihan yang sudah lunas.');
        }
        if ($kind !== 'receipt' && $invoice->status !== 'unpaid') {
            return back()->with('error', 'Tagihan ini sudah tidak menunggu pembayaran.');
        }

        return $this->result($this->notifier()->sendManual($kind, $invoice->customer, $invoice), $invoice->customer->name);
    }

    /** Modal "Kirim Pesan" di halaman pelanggan. */
    public function customer(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'kind' => 'required|in:invoice,reminder,custom',
            'channels' => 'required|array|min:1',
            'channels.*' => 'in:whatsapp,telegram,email',
            'message' => 'required_if:kind,custom|nullable|string|max:3000',
            'subject' => 'nullable|string|max:200',
        ], ['channels.required' => 'Pilih minimal satu kanal.', 'message.required_if' => 'Isi pesan wajib diisi.']);

        $invoice = null;
        if ($data['kind'] !== 'custom') {
            $invoice = Invoice::where('customer_id', $customer->id)->where('status', 'unpaid')->orderBy('period_date')->first();
            if (!$invoice) {
                return back()->with('error', "{$customer->name} tidak punya tagihan yang belum dibayar.");
            }
        }

        return $this->result(
            $this->notifier()->sendManual($data['kind'], $customer, $invoice, $data['channels'], $data['message'] ?? null, $data['subject'] ?? null),
            $customer->name
        );
    }

    /** Kirim pengingat ke semua tagihan belum bayar sesuai filter halaman Tagihan (bulan, tahun, pencarian). */
    public function bulkReminders(Request $request)
    {
        $request->validate(['month' => 'nullable|integer|min:1|max:12', 'year' => 'nullable|integer|min:2000|max:2100', 'search' => 'nullable|string|max:100']);
        $notifier = $this->notifier();

        $invoices = Invoice::with('customer')->where('status', 'unpaid')
            ->when($request->month, fn ($q) => $q->whereMonth('period_date', $request->month))
            ->when($request->year, fn ($q) => $q->whereYear('period_date', $request->year))
            ->when(trim((string) $request->search), fn ($q, $s) => $q->where(fn ($w) => $w->where('invoice_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('customer_id', 'like', "%{$s}%"))))
            ->whereHas('customer', fn ($c) => $c->where('status', '!=', 'inactive'))
            ->orderBy('period_date')->limit(BroadcastController::MAX_RECIPIENTS)->get();

        $queued = 0;
        foreach ($invoices as $inv) {
            $queued += $notifier->sendManual('reminder', $inv->customer, $inv);
        }

        if ($queued === 0) {
            return back()->with('error', 'Tidak ada pengingat yang diantrekan (tidak ada tagihan belum bayar sesuai filter, atau kanal/No. HP belum diatur).');
        }
        [$min, $max] = $notifier->waDelay();
        $minutes = (int) ceil($queued * (($min + $max) / 2) / 60);

        return back()->with('success', "Pengingat untuk {$invoices->count()} tagihan masuk antrean ({$queued} pesan)." . ($minutes > 1 ? " WhatsApp dikirim bertahap, ±{$minutes} menit." : ''));
    }
}
