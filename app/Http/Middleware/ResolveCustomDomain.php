<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Services\CustomDomain\DomainManager;
use Closure;
use Illuminate\Http\Request;

/**
 * Domain sendiri usaha hanya melayani Portal Pelanggan usaha itu.
 * Halaman lain (login pegawai, admin) diarahkan ke domain utama.
 */
class ResolveCustomDomain
{
    public function handle(Request $request, Closure $next)
    {
        $host = strtolower($request->getHost());
        if ($host === DomainManager::mainHost()) {
            return $next($request);
        }

        $business = Business::where('custom_domain', $host)->first();
        if (!$business) {
            return $next($request); // host lain (pengembangan lokal, IP) berjalan seperti biasa
        }

        abort_unless($business->hasActiveDomain(), 404, 'Portal untuk domain ini belum aktif.');
        app()->instance('portal.business', $business);

        $name = (string) $request->route()?->getName();
        if (str_starts_with($name, 'portal.')) {
            return $next($request);
        }
        if ($request->path() === '/') {
            return redirect()->route('portal.index');
        }

        return redirect()->away(rtrim(config('app.url'), '/') . '/' . ltrim($request->getRequestUri(), '/'));
    }
}
