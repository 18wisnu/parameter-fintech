<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProvisionCustomDomain;
use App\Models\Business;
use App\Services\CustomDomain\DomainManager;
use App\Services\CustomDomain\NpmClient;
use Illuminate\Http\Request;

/** Domain sendiri untuk Portal Pelanggan (khusus pemilik; fitur paket). */
class CustomDomainController extends Controller
{
    private function business(): Business
    {
        return Business::with('plan')->findOrFail(auth()->user()->current_business_id);
    }

    public function index(DomainManager $manager, NpmClient $npm)
    {
        $business = $this->business();

        return view('admin.domain.index', [
            'business' => $business,
            'allowed' => $business->canUseCustomDomain(),
            'automatic' => $npm->configured(),
            'targets' => DomainManager::targets(),
            'dnsOk' => $business->custom_domain && $business->domain_status !== 'active' ? $manager->dnsPointsHere($business->custom_domain) : null,
        ]);
    }

    public function store(Request $request)
    {
        $business = $this->business();
        abort_unless($business->canUseCustomDomain(), 403, 'Paket Anda belum termasuk domain sendiri.');
        abort_if($business->domain_status === 'active' || $business->domain_status === 'provisioning', 422, 'Lepas domain lama dulu.');

        $request->validate(['domain' => 'required|string|max:253']);
        $domain = DomainManager::normalize($request->domain);
        if (!$domain) {
            return back()->withInput()->withErrors(['domain' => 'Nama domain tidak valid. Contoh: tagihan.namausaha.com']);
        }
        if (Business::where('custom_domain', $domain)->where('id', '!=', $business->id)->exists()) {
            return back()->withInput()->withErrors(['domain' => 'Domain ini sudah dipakai usaha lain.']);
        }

        $business->forceFill(['custom_domain' => $domain, 'domain_status' => 'pending', 'domain_error' => null])->save();

        return back()->with('success', "Domain {$domain} disimpan. Atur DNS-nya sesuai petunjuk, lalu tekan Cek & aktifkan.");
    }

    /** Cek DNS lalu antrekan pemasangan di NPM. */
    public function check(DomainManager $manager, NpmClient $npm)
    {
        $business = $this->business();
        abort_unless($business->canUseCustomDomain() && $business->custom_domain, 403);

        if (!$manager->dnsPointsHere($business->custom_domain)) {
            $business->forceFill(['domain_status' => 'pending', 'domain_error' => 'DNS belum mengarah ke server NetBill. Perubahan DNS bisa butuh beberapa menit sampai beberapa jam.'])->save();

            return back()->with('error', 'DNS ' . $business->custom_domain . ' belum mengarah ke server NetBill. Coba lagi beberapa saat lagi.');
        }
        if (!$npm->configured()) {
            $business->forceFill(['domain_status' => 'pending', 'domain_error' => 'Pemasangan otomatis belum dikonfigurasi oleh pengelola NetBill.'])->save();

            return back()->with('error', 'DNS sudah benar, tetapi pemasangan otomatis belum dikonfigurasi oleh pengelola NetBill.');
        }

        $business->forceFill(['domain_status' => 'provisioning', 'domain_error' => null])->save();
        ProvisionCustomDomain::dispatch($business->id);

        return back()->with('success', 'DNS sudah benar. Domain & sertifikat HTTPS sedang dipasang (±1–2 menit).');
    }

    public function destroy(DomainManager $manager)
    {
        $business = $this->business();
        $domain = $business->custom_domain;

        try {
            $manager->remove($business);
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal melepas domain: ' . $e->getMessage());
        }

        return back()->with('success', "Domain {$domain} dilepas. Tautan portal kembali memakai alamat " . DomainManager::mainHost() . '.');
    }
}
