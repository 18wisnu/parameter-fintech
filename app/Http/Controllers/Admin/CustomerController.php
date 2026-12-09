<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Notifications\NewCustomerNotification;
use App\Models\Business;
use App\Models\User;
use App\Models\Customer;
use App\Services\Mixradius\CustomerUsage;
use App\Services\Mixradius\MixradiusClient;
use App\Services\Mixradius\MixradiusException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use App\Exports\CustomersExport;
use App\Imports\CustomersImport;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Data pelanggan. Jika tenant terhubung ke server jaringan, profil pelanggan
 * mengikuti struktur di server: pelanggan baru & perubahan profil dikirim ke server,
 * sedangkan paket, masa aktif dan status diatur oleh server (ditarik saat sinkron).
 */
class CustomerController extends Controller
{
    public function index(Request $request)
    {
        if ($request->type === Customer::OUTLET_TYPE) {
            return redirect()->route('outlets.index');
        }

        // Outlet voucher punya menu sendiri (Outlet)
        $query = Customer::query()->subscribers()->orderBy('name');

        if ($search = trim((string) $request->search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('customer_id', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('mixradius_username', 'like', "%{$search}%");
            });
        }

        match ($request->status) {
            'active' => $query->where('status', '!=', 'inactive')->where('is_isolated', false)->where('status', '!=', 'isolated'),
            'isolated' => $query->where('status', '!=', 'inactive')->where(fn ($q) => $q->where('is_isolated', true)->orWhere('status', 'isolated')),
            'inactive' => $query->where('status', 'inactive'),
            default => null,
        };

        if ($request->filled('type') && array_key_exists($request->type, Customer::subscriberTypes())) {
            $query->where('type', $request->type);
        }

        $customers = $query->paginate(20)->withQueryString();

        $counts = [
            'all' => Customer::subscribers()->count(),
            'active' => Customer::subscribers()->where('status', '!=', 'inactive')->where('is_isolated', false)->where('status', '!=', 'isolated')->count(),
            'isolated' => Customer::subscribers()->where('status', '!=', 'inactive')->where(fn ($q) => $q->where('is_isolated', true)->orWhere('status', 'isolated'))->count(),
            'inactive' => Customer::subscribers()->where('status', 'inactive')->count(),
        ];

        return view('admin.customers.index', compact('customers', 'counts') + ['network' => $this->business()->hasMixradius()]);
    }

    public function show(Customer $customer)
    {
        $customer->load('activatedBy');
        $invoices = $customer->invoices()->latest('period_date')->limit(12)->get();

        // Detail layanan langsung dari server (area, ODP, IP, online). Gagal → tampil data lokal saja.
        $remote = null;
        $remoteError = null;
        $business = $this->business();
        if ($customer->isLinked() && $business->hasMixradius()) {
            try {
                $remote = MixradiusClient::forBusiness($business)->get('/v1/customers/' . rawurlencode($customer->mixradius_id));
            } catch (MixradiusException $e) {
                $remoteError = $e->getMessage();
            }
        }

        $services = collect($remote['services'] ?? []);
        $service = $services->firstWhere('service_id', $customer->mixradius_service_id) ?? $services->first();
        $term = CustomerUsage::term($service ? ($service['expiry_date'] ?? null) : $customer->due_date, $service);
        $hasUsage = $customer->mixradius_username && $business->hasMixradius();

        $outlet = $customer->isOutlet() ? $this->outletPackages($customer, $business) : null;

        return view('admin.customers.show', compact('customer', 'invoices', 'remote', 'remoteError', 'term', 'hasUsage', 'outlet'));
    }

    /** Paket voucher outlet: setoran terakhir beserta isi paketnya, ringkasan selisih, perkiraan sisa. */
    private function outletPackages(Customer $customer, \App\Models\Business $business): array
    {
        $deposits = \App\Models\Deposit::with('voucherLines')->where('customer_id', $customer->id)->where('status', 'approved')
            ->latest('approved_at')->latest('id')->limit(20)->get();
        $stock = \App\Http\Controllers\Admin\OutletController::serverStock($business);

        return [
            'deposits' => $deposits,
            'summary' => \App\Services\Finance\OutletVoucherPackages::summarize([$customer->id])->get($customer->id),
            'serverStock' => $customer->mixradius_entity_id !== null ? ($stock[(string) $customer->mixradius_entity_id] ?? null) : null,
        ];
    }

    /** Potongan halaman: pemakaian data & grafik trafik dari riwayat sesi di server (cache 5 menit). */
    public function usage(Customer $customer)
    {
        $business = $this->business();
        abort_unless($customer->mixradius_username && $business->hasMixradius(), 404);

        $usage = $error = null;
        try {
            $username = $customer->mixradius_username;
            $sessions = Cache::remember("customer-usage:{$business->id}:{$customer->id}:" . md5($username), 300, fn () => MixradiusClient::forBusiness($business)
                ->get('/v1/radius/sessions/' . rawurlencode($username), ['limit' => 500])['sessions'] ?? []);
            $usage = CustomerUsage::summarize($sessions);
        } catch (MixradiusException $e) {
            $error = $e->getMessage();
        }

        return view('admin.customers._usage', compact('usage', 'error'));
    }

    public function create(Request $request)
    {
        $type = array_key_exists((string) $request->type, Customer::TYPES) ? $request->type : 'pppoe';

        return view('admin.customers.create', $this->formData(new Customer(['type' => $type, 'billing_type' => 'prepaid', 'billing_cycle' => 'monthly'])));
    }

    public function store(Request $request)
    {
        $business = $this->business();
        $network = $business->hasMixradius();

        // Outlet voucher tidak dihitung dalam batas paket
        $isOutlet = !$network && $request->type === Customer::OUTLET_TYPE;
        if (!$isOutlet && !$business->canAddCustomers()) {
            return back()->withInput()->with('error', $this->limitMessage($business));
        }

        $data = $request->validate($this->rules(null, $network));
        $data = $this->moneyDefaults($data);
        if ($network) {
            // Kode & username pelanggan dibuat oleh server jaringan, tidak bisa diisi sendiri
            unset($data['customer_id']);
            $data['phone'] = self::networkPhone($data['phone'] ?? null);
        }
        $data['is_isolated'] = $request->boolean('is_isolated');
        $data['status'] = ($data['status'] ?? null) ?: ($data['is_isolated'] ? 'isolated' : 'active');

        if ($network) {
            $product = collect($this->catalog($business))->firstWhere('id', (int) $data['product_id']);
            if (!$product) {
                return back()->withInput()->withErrors(['product_id' => 'Paket tidak ditemukan di server jaringan.']);
            }

            $entityId = null;
            if (!empty($data['outlet_id'])) {
                $outlet = Customer::where('type', Customer::OUTLET_TYPE)->whereNotNull('mixradius_entity_id')->find($data['outlet_id']);
                if (!$outlet) {
                    return back()->withInput()->withErrors(['outlet_id' => 'Outlet tidak ditemukan. Jalankan sinkron dulu.']);
                }
                $entityId = (int) $outlet->mixradius_entity_id;
            }

            // Non-reguler selalu prabayar (aturan server jaringan)
            $subscription = $data['subscription_type'] ?? 'regular';
            if ($subscription === 'non_regular') {
                $data['billing_type'] = 'prepaid';
            }

            try {
                $created = MixradiusClient::forBusiness($business)->post('/v1/customers', array_filter([
                    'fullname' => $data['name'],
                    'product_id' => (int) $data['product_id'],
                    'billing_type' => $data['billing_type'] ?? null,
                    'billing_cycle' => $data['billing_cycle'] ?? null,
                    'subscription_type' => $subscription,
                    'entity_id' => $entityId,
                    // Untuk hotspot, password portal = password login hotspot
                    'portal_password' => $data['portal_password'] ?? null,
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'address' => $data['address'] ?? null,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''));
            } catch (MixradiusException $e) {
                return back()->withInput()->with('error', 'Pelanggan gagal dibuat di server jaringan: ' . $e->getMessage());
            }

            $data += [
                'mixradius_id' => isset($created['customer_id']) ? (string) $created['customer_id'] : null,
                'code' => $created['customer_code'] ?? null,
                'mixradius_service_id' => isset($created['service_id']) ? (string) $created['service_id'] : null,
                'mixradius_username' => $created['service_username'] ?? null,
                'mixradius_synced_at' => now(),
            ];
            $data['customer_id'] = $created['customer_code'] ?? null;
            $data['type'] = $this->localType($product['type'] ?? null);
            $data['package_fee'] = (float) ($product['price'] ?? 0);
            $data['product_name'] = $product['name'] ?? null;
            $data['bandwidth'] = $product['bandwidth'] ?? null;
            $data['status'] = 'active';
        }

        unset($data['product_id'], $data['portal_password'], $data['subscription_type'], $data['outlet_id']);
        $customer = Customer::create($data);

        foreach (User::inCurrentBusiness(['admin', 'owner'])->get() as $admin) {
            $admin->notify(new NewCustomerNotification($customer));
        }
        \App\Services\Notify\Notifier::for($business)->toStaff('staff_new_customer', [
            'nama' => $customer->name,
            'layanan' => Customer::TYPES[$customer->type] ?? $customer->type,
            'paket' => trim(($customer->product_name ?: '-') . ' · ' . \App\Services\Notify\Notifier::rupiah($customer->package_fee)),
            'telepon' => $customer->phone ?: '-',
        ], null, "customer:{$customer->id}");

        $msg = 'Pelanggan berhasil ditambahkan.';
        if ($request->boolean('bill_now')) {
            $invoice = (new \App\Services\Billing\InvoiceGenerator($business))->createFor($customer, now());
            $msg .= $invoice
                ? ' Tagihan pertama ' . $invoice->invoice_number . ' dibuat: Rp ' . number_format($invoice->amount, 0, ',', '.') . '.'
                : ' Tagihan pertama belum dibuat (belum mulai berlangganan bulan ini atau totalnya nol).';
        }
        if ($network) {
            $msg .= ' Layanan internet masih menunggu, aktif setelah tagihan pertama dibayar.';
            if ($customer->mixradius_username) {
                $msg .= " Username: {$customer->mixradius_username}.";
            }
        }

        return redirect()->route('customers.show', $customer)->with('success', $msg);
    }

    public function edit(Customer $customer)
    {
        return view('admin.customers.edit', $this->formData($customer));
    }

    public function update(Request $request, Customer $customer)
    {
        $business = $this->business();
        $linked = $customer->isLinked() && $business->hasMixradius();

        $data = $request->validate($this->rules($customer, false, $linked));
        $data = $this->moneyDefaults($data);
        if ($customer->installation_billed) {
            unset($data['installation_fee']); // sudah ditagihkan, tidak bisa diubah
        }

        if ($linked) {
            // Profil dikirim ke server dulu; kalau ditolak, data lokal tidak diubah
            // (sinkron berikutnya akan menimpa data lokal dengan data server).
            try {
                MixradiusClient::forBusiness($business)->put('/v1/customers/' . rawurlencode($customer->mixradius_id), array_filter([
                    'fullname' => $data['name'],
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'address' => $data['address'] ?? null,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''));
            } catch (MixradiusException $e) {
                return back()->withInput()->with('error', 'Perubahan gagal dikirim ke server jaringan: ' . $e->getMessage());
            }
        } else {
            $data['is_isolated'] = $request->boolean('is_isolated');
            if ($data['is_isolated'] && ($data['status'] ?? $customer->status) === 'active') {
                $data['status'] = 'isolated';
            } elseif (!$data['is_isolated'] && ($data['status'] ?? $customer->status) === 'isolated') {
                $data['status'] = 'active';
            }
        }

        $customer->update($data);

        return redirect()->route('customers.show', $customer)->with('success', 'Data pelanggan berhasil diperbarui.');
    }

    /** Cabut tautan Portal Pelanggan lama (mis. tersebar ke orang lain) dengan membuat yang baru. */
    public function resetPortalToken(Customer $customer)
    {
        $customer->regeneratePortalToken();

        return back()->with('success', 'Tautan portal baru dibuat. Tautan lama sudah tidak berlaku.');
    }

    /** Atur / hapus password Portal Pelanggan (login: nomor HP + password). */
    public function setPortalPassword(Request $request, Customer $customer)
    {
        if ($request->boolean('remove')) {
            $customer->forceFill(['portal_password' => null])->saveQuietly();

            return back()->with('success', 'Password portal dihapus.');
        }

        $data = $request->validate(['portal_password' => 'required|string|min:6|max:100'], [], ['portal_password' => 'password portal']);
        abort_if(blank($customer->phone), 422, 'Isi nomor HP pelanggan dulu.');
        $customer->forceFill(['portal_password' => $data['portal_password']])->saveQuietly();

        // Ditampilkan sekali supaya bisa dikirim ke pelanggan; yang tersimpan hanya hash
        return back()->with('success', 'Password portal disimpan. Kirim info login ke pelanggan.')
            ->with('portal_password_plain', $data['portal_password']);
    }

    public function destroy(Customer $customer)
    {
        $wasOutlet = $customer->isOutlet();
        $customer->delete();

        return $wasOutlet
            ? redirect()->route('outlets.index')->with('success', 'Outlet dihapus dari aplikasi.')
            : redirect()->route('customers.index')->with('success', 'Pelanggan dihapus dari aplikasi.');
    }

    // Export & Import
    public function export() { return Excel::download(new CustomersExport, 'data-pelanggan.xlsx'); }

    public function import(Request $request)
    {
        $request->validate(['file' => 'required|mimes:xlsx,xls,csv']);
        $business = $this->business();
        if (!$business->canAddCustomers()) {
            return back()->with('error', $this->limitMessage($business));
        }
        Excel::import(new CustomersImport, $request->file('file'));

        return redirect()->back()->with('success', 'Import berhasil.');
    }

    // ------------------------------------------------------------------

    private function limitMessage(Business $business): string
    {
        return 'Jumlah pelanggan sudah mencapai batas paket ' . ($business->plan?->name ?? '')
            . ' (' . $business->customerLimit() . ' pelanggan). Naikkan paket di menu Langganan NetBill.';
    }

    private function business(): Business
    {
        return Business::findOrFail(auth()->user()->current_business_id);
    }

    private function rules(?Customer $customer, bool $creatingOnNetwork = false, bool $linked = false): array
    {
        $businessId = auth()->user()->current_business_id;

        $rules = [
            'name' => 'required|string|max:150',
            'customer_id' => ['nullable', 'string', 'max:50',
                Rule::unique('customers', 'customer_id')->where('business_id', $businessId)->ignore($customer?->id)],
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:500',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'notes' => 'nullable|string|max:500',
            'activated_by_id' => ['nullable', 'integer', Rule::exists('business_user', 'user_id')->where('business_id', $businessId)],
            // Penagihan lokal (tidak dikirim ke server jaringan)
            'collector_id' => ['nullable', 'integer', Rule::exists('business_user', 'user_id')->where('business_id', $businessId)],
            'discount' => 'nullable|numeric|min:0',
            'installation_fee' => 'nullable|numeric|min:0',
        ];

        if ($creatingOnNetwork) {
            // Mengikuti batas di server jaringan (nama 3–100 huruf, email/HP pendek)
            return array_merge($rules, [
                'name' => 'required|string|min:3|max:100',
                'email' => 'nullable|email|max:100',
                'phone' => 'nullable|string|max:20',
                'product_id' => 'required|integer',
                'billing_type' => 'required|in:' . implode(',', array_keys(Customer::BILLING_TYPES)),
                'billing_cycle' => 'required|in:' . implode(',', array_keys(Customer::BILLING_CYCLES)),
                'subscription_type' => 'nullable|in:' . implode(',', array_keys(Customer::SUBSCRIPTION_TYPES)),
                'portal_password' => 'nullable|string|min:6|max:50',
                'outlet_id' => 'nullable|integer',
            ]);
        }

        if ($linked) {
            // Paket, masa aktif & status mengikuti server.
            return $rules;
        }

        return $rules + [
            'type' => 'required|in:' . implode(',', array_keys(Customer::TYPES)),
            'package_fee' => 'required|numeric|min:0',
            'product_name' => 'nullable|string|max:100',
            'due_date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'status' => 'nullable|in:' . implode(',', array_keys(Customer::STATUSES)),
        ];
    }

    /** Kolom nominal yang dikosongkan di form disimpan sebagai 0. */
    private function moneyDefaults(array $data): array
    {
        foreach (['discount', 'installation_fee'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (float) ($data[$key] ?? 0);
            }
        }

        return $data;
    }

    private function formData(Customer $customer): array
    {
        $business = $this->business();
        $network = $business->hasMixradius();
        $products = [];
        $catalogError = null;

        if ($network && !$customer->exists) {
            try {
                $products = $this->catalog($business);
            } catch (MixradiusException $e) {
                $catalogError = $e->getMessage();
            }
        }

        return [
            'customer' => $customer,
            'staff' => User::inCurrentBusiness(['teknisi', 'kolektor'])->get(),
            'collectors' => User::membersOfCurrentBusiness()->orderByRaw("CASE WHEN bu.role = 'kolektor' THEN 0 ELSE 1 END")->orderBy('name')->get(),
            'network' => $network,
            'linked' => $customer->isLinked() && $network,
            'products' => $products,
            'catalogError' => $catalogError,
            'outlets' => $network && !$customer->exists ? self::networkOutlets() : collect(),
        ];
    }

    /** Semua paket di server (PPPoE, hotspot, DHCP, static). */
    private function catalog(Business $business): array
    {
        return MixradiusClient::cachedCatalog($business);
    }

    /** Outlet hasil sinkron yang bisa dipilih sebagai pemilik pelanggan di server jaringan. */
    public static function networkOutlets()
    {
        return Customer::where('type', Customer::OUTLET_TYPE)->whereNotNull('mixradius_entity_id')
            ->where('status', '!=', 'inactive')->orderBy('name')->get(['id', 'name', 'mixradius_entity_id']);
    }

    /** 08xx / +62 8xx → 628xx seperti format di server jaringan. Nomor yang tidak dikenali dibiarkan. */
    public static function networkPhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        return \App\Services\Notify\Channels::normalizePhone($phone) ?? trim($phone);
    }

    private function localType(?string $remoteType): string
    {
        return match ($remoteType) {
            'ppp' => 'pppoe',
            'hotspot' => 'hotspot',
            default => 'general',
        };
    }
}
