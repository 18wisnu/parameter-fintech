<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Deposit;
use App\Models\Customer;
use App\Services\Finance\DepositAllocator;
use App\Services\Finance\DepositProcessor;
use App\Services\Finance\OutletVoucherPackages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DepositController extends Controller
{
    // 0. Riwayat Lengkap (Semua Hari)
    public function index()
    {
        $riwayat = Deposit::where('user_id', Auth::id())
            ->latest()
            ->paginate(20);

        return view('mobile.deposits.index', compact('riwayat'));
    }

    // 1. Form setoran
    public function create(Request $request)
    {
        // Pelanggan yang ditugaskan ke kolektor ini tampil paling atas
        $customers = Customer::orderByRaw('CASE WHEN collector_id = ? THEN 0 ELSE 1 END', [Auth::id()])
            ->orderBy('name', 'asc')->get();

        $selected = $customers->firstWhere('id', (int) $request->query('customer_id'));
        $preset = [
            'customer_id' => $selected?->id,
            'amount' => $selected ? ((int) $request->query('amount') ?: null) : null,
            'group' => $selected ? ($selected->type === 'reseller' ? 'VOUCHER' : 'MONTHLY') : null,
        ];

        return view('mobile.deposits.create', compact('customers', 'preset') + ['voucherTypes' => $this->voucherTypes()]);
    }

    /**
     * Jenis voucher hotspot dari server (nama & harga jual) untuk isian paket outlet.
     * Tanpa server / gagal: kosong, petugas mengetik harga sendiri.
     */
    private function voucherTypes(): array
    {
        $business = Business::find(Auth::user()->current_business_id);
        if (!$business || !$business->hasMixradius()) {
            return [];
        }
        try {
            return collect(\App\Services\Mixradius\MixradiusClient::cachedCatalog($business, 'hotspot'))
                ->filter(fn ($p) => (float) ($p['price'] ?? 0) > 0)
                ->map(fn ($p) => ['id' => (int) $p['id'], 'name' => (string) ($p['name'] ?? ''), 'price' => (float) $p['price']])
                ->sortBy('price')->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    // 1b. Status bayar pelanggan untuk form (sudah terbayar? pilihan 1/3/6/12 bulan)
    public function status(Customer $customer)
    {
        return response()->json(DepositAllocator::summary($customer));
    }

    // 2. Simpan setoran. Tanpa fitur konfirmasi, setoran langsung diterima & masuk buku kas.
    public function store(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:1000',
            'customer_id' => 'required|integer',
            'months' => 'nullable|integer|in:' . implode(',', DepositAllocator::MONTH_OPTIONS),
            'prepay' => 'nullable|boolean',
            'notes' => 'nullable|string|max:255',
            'proof_image' => 'nullable|image|max:2048',
        ] + OutletVoucherPackages::rules()); // outlet: isi paket per jenis voucher (opsional)

        $customer = Customer::findOrFail($request->customer_id); // tenant scope: hanya pelanggan unit ini

        $path = $request->hasFile('proof_image')
            ? $request->file('proof_image')->store('deposits', 'public')
            : null;

        $attributes = [
            'user_id' => Auth::id(),
            'amount' => $request->amount,
            'description' => $customer->name . ($request->notes ? ' (' . $request->notes . ')' : ''),
            'proof_image' => $path,
            'status' => 'pending',
        ];

        if (DepositAllocator::billable($customer)) {
            // Pelanggan bulanan: setoran melunasi periode tertentu; ditolak bila sudah terbayar
            try {
                $deposit = DepositAllocator::createDeposit($customer, $attributes, (int) ($request->months ?: 1), $request->boolean('prepay'));
            } catch (ValidationException $e) {
                if ($path) {
                    Storage::disk('public')->delete($path);
                }
                throw $e;
            }
        } else {
            // Outlet voucher dll.: tidak terkait tagihan
            $deposit = Deposit::create($attributes + ['customer_id' => $customer->id, 'invoice_id' => null]);
            if ($customer->isOutlet() && ($lines = OutletVoucherPackages::cleanLines($request->input('lines')))) {
                OutletVoucherPackages::saveLines($deposit, $lines);
            }
        }

        $business = Business::find(Auth::user()->current_business_id);
        if ($business && !$business->feature('deposit_approval')) {
            [$type, $message] = DepositProcessor::approve($deposit, Auth::user());

            return redirect()->route('mobile.home')->with($type === 'warning' ? 'success' : $type, $message);
        }

        if ($business) {
            \App\Services\Notify\Notifier::for($business)->toStaff('staff_deposit_pending', [
                'petugas' => Auth::user()->name,
                'nama' => $customer->name,
                'jumlah' => \App\Services\Notify\Notifier::rupiah($deposit->amount),
                'keterangan' => $request->notes ? 'Catatan: ' . $request->notes : '',
            ], null, "deposit:{$deposit->id}");
        }

        return redirect()->route('mobile.home')->with('success', 'Setoran terkirim, menunggu konfirmasi admin.');
    }
}
