<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Services\Finance\OutletVoucherPackages;
use Illuminate\Http\Request;

/**
 * Outlet voucher: penjual voucher yang menyetor ke usaha (sama dengan "Outlet" di server jaringan).
 * Dipisah dari menu Pelanggan dan tidak dihitung dalam batas paket.
 */
class OutletController extends Controller
{
    public function index(Request $request)
    {
        $business = Business::findOrFail(auth()->user()->current_business_id);

        $query = Customer::outlets()->orderBy('name');

        if ($search = trim((string) $request->search)) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('code', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%"));
        }
        if ($request->status === 'active') {
            $query->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'));
        } elseif ($request->status === 'inactive') {
            $query->where('status', 'inactive');
        }

        $outlets = $query->paginate(20)->withQueryString();

        // Setoran voucher (akun 4002) per outlet: bulan ini & total
        $account = ChartOfAccount::byCode(ChartOfAccount::PENDAPATAN_VOUCHER);
        $monthStart = now()->startOfMonth()->toDateString();
        $deposits = collect();
        if ($account && $outlets->isNotEmpty()) {
            $deposits = Transaction::where('account_id', $account->id)->where('type', 'income')
                ->whereIn('customer_id', $outlets->pluck('id'))
                ->selectRaw('customer_id, SUM(amount) as total, SUM(CASE WHEN date >= ? THEN amount ELSE 0 END) as month, MAX(date) as last_date', [$monthStart])
                ->groupBy('customer_id')->get()->keyBy('customer_id');
        }

        $counts = [
            'all' => Customer::outlets()->count(),
            'active' => Customer::outlets()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))->count(),
            'inactive' => Customer::outlets()->where('status', 'inactive')->count(),
        ];

        $monthTotal = $account
            ? (float) Transaction::where('account_id', $account->id)->where('type', 'income')
                ->whereHas('customer', fn ($q) => $q->outlets())->where('date', '>=', $monthStart)->sum('amount')
            : 0;

        return view('admin.outlets.index', [
            'outlets' => $outlets,
            'deposits' => $deposits,
            'packages' => OutletVoucherPackages::summarize($outlets->pluck('id')),
            'serverStock' => self::serverStock($business),
            'counts' => $counts,
            'monthTotal' => $monthTotal,
            'network' => $business->hasMixradius(),
        ]);
    }

    /** Aturan keuntungan outlet per voucher (persen atau rupiah) dan harga jual satuan yang biasa dibeli. */
    public function updateMargin(Request $request, Customer $customer)
    {
        abort_unless($customer->isOutlet(), 404);

        $data = $request->validate([
            'voucher_margin_type' => 'nullable|in:' . implode(',', array_keys(OutletVoucherPackages::MARGIN_TYPES)),
            'voucher_margin_value' => 'nullable|numeric|min:0|max:10000000|required_with:voucher_margin_type',
            'voucher_unit_price' => 'nullable|numeric|min:0|max:10000000',
        ]);
        if (($data['voucher_margin_type'] ?? null) === 'percent' && (float) $data['voucher_margin_value'] > 100) {
            return back()->withErrors(['voucher_margin_value' => 'Persen keuntungan maksimal 100.']);
        }
        if (empty($data['voucher_margin_type'])) {
            $data['voucher_margin_value'] = null;
        }

        $customer->update($data);

        return back()->with('success', 'Aturan keuntungan outlet disimpan.');
    }

    /** Lengkapi / ubah isi paket pada setoran outlet (juga untuk setoran lama). */
    public function updatePackage(Request $request, Deposit $deposit)
    {
        $deposit->loadMissing('customer');
        abort_unless($deposit->customer?->isOutlet() && $deposit->customer->business_id === $deposit->business_id, 404);

        $data = $request->validate([
            'voucher_qty' => 'nullable|integer|min:1|max:100000',
            'voucher_unit_price' => 'nullable|numeric|min:100|max:10000000|required_with:voucher_qty',
        ]);
        if (empty($data['voucher_qty'])) {
            $data = ['voucher_qty' => null, 'voucher_unit_price' => null];
        }

        $deposit->update($data);

        return back()->with('success', 'Isi paket setoran diperbarui.');
    }

    /**
     * Stok voucher per outlet dari server (voucher_stock), hanya dari cache Analisa Voucher:
     * halaman ini tidak memanggil server sendiri.
     *
     * @return array<string, int> mixradius_entity_id => stok
     */
    public static function serverStock(Business $business): array
    {
        $cached = $business->hasMixradius() ? \Illuminate\Support\Facades\Cache::get("network:{$business->id}:outlet-stats") : null;

        return collect($cached[0] ?? [])->mapWithKeys(fn ($r) => [(string) $r['id'] => (int) ($r['stats']['voucher_stock'] ?? 0)])->all();
    }
}
