<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Notify\Channels;
use App\Services\Notify\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Portal Pelanggan: lihat tagihan & cara bayar.
 * Masuk lewat tautan pribadi (/p/{token}) atau nomor HP + kode OTP yang dikirim lewat WhatsApp/Telegram usaha.
 * Sesi portal terpisah dari login pegawai: session('portal') = ['ids' => [...], 'current' => id].
 */
class PortalController extends Controller
{
    private const OTP_TTL = 600; // detik

    /** Query pelanggan tanpa filter tenant (pegawai yang login di browser yang sama tidak boleh memengaruhi portal). */
    private function customers()
    {
        return Customer::withoutGlobalScope('tenant')
            // Dibuka lewat domain sendiri usaha: hanya pelanggan usaha itu
            ->when(app()->bound('portal.business'), fn ($q) => $q->where('customers.business_id', app('portal.business')->id));
    }

    private function current(Request $request): ?Customer
    {
        $portal = $request->session()->get('portal');
        if (!$portal || !in_array($portal['current'] ?? null, $portal['ids'] ?? [], true)) {
            return null;
        }

        return $this->customers()->with('business')->find($portal['current']);
    }

    private function signIn(Request $request, array $ids): void
    {
        $request->session()->regenerate();
        $request->session()->put('portal', ['ids' => array_values(array_map('intval', $ids)), 'current' => (int) $ids[0]]);
    }

    // ---------------- Masuk ----------------

    public function index(Request $request)
    {
        if (self::isLinkPreviewBot($request) && !$request->session()->has('portal')) {
            return $this->blankForBots();
        }

        $customer = $this->current($request);
        if (!$customer || !$customer->business) {
            $request->session()->forget('portal');

            return view('portal.login');
        }

        $business = $customer->business;
        $invoices = Invoice::withoutGlobalScope('tenant')->where('customer_id', $customer->id)
            ->where('status', '!=', 'void')->orderByDesc('period_date')->orderByDesc('id')->limit(24)->get();
        $notifier = Notifier::for($business);
        $owner = User::find($business->owner_id);

        $accounts = collect();
        if (count($request->session()->get('portal.ids', [])) > 1) {
            $accounts = $this->customers()->with('business:id,name')->whereIn('id', $request->session()->get('portal.ids'))->get(['id', 'name', 'business_id', 'customer_id']);
        }

        return view('portal.dashboard', [
            'customer' => $customer,
            'business' => $business,
            'unpaid' => $invoices->where('status', 'unpaid')->values(),
            'paid' => $invoices->where('status', 'paid')->values(),
            'paymentInfo' => $notifier->paymentInfo(),
            'dueDate' => fn (Invoice $i) => $notifier->dueDate($customer, $i->period_date),
            'contact' => Channels::normalizePhone($owner?->phone),
            'accounts' => $accounts,
        ]);
    }

    /** Tautan pribadi dari pesan tagihan. */
    /**
     * Pengambil pratinjau tautan (gateway WhatsApp, Telegram, Facebook, dsb.), bukan orang.
     * Mereka diberi halaman kosong: pesan tidak menampilkan logo/judul, dan bot tidak ikut "masuk" ke portal.
     */
    public static function isLinkPreviewBot(Request $request): bool
    {
        $ua = (string) $request->userAgent();

        return $ua === '' || !str_contains($ua, 'Mozilla')
            || (bool) preg_match('/bot|crawl|spider|preview|facebookexternalhit|facebot|whatsapp|telegram|slack|discord|skype|embedly|headless|curl|wget|python|axios|node-fetch|undici|go-http-client|okhttp|java\//i', $ua);
    }

    private function blankForBots(): \Illuminate\Http\Response
    {
        return response('<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title></title></head><body></body></html>')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function link(Request $request, string $token)
    {
        if (self::isLinkPreviewBot($request)) {
            return $this->blankForBots();
        }

        $customer = strlen($token) === 32 ? $this->customers()->where('portal_token', $token)->first() : null;
        if (!$customer) {
            return redirect()->route('portal.index')->with('error', 'Tautan tidak berlaku. Minta tautan baru ke penyedia internet Anda, atau masuk dengan nomor HP.');
        }

        $this->signIn($request, [$customer->id]);

        return redirect()->route('portal.index');
    }

    /** Masuk dengan nomor HP (username) + password portal yang diatur admin. */
    public function login(Request $request)
    {
        $request->validate(['phone' => 'required|string|max:30', 'password' => 'required|string|max:100']);
        $phone = Channels::normalizePhone($request->phone);
        $key = 'portal-login:' . ($phone ?? 'x') . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withInput($request->only('phone'))
                ->withErrors(['phone' => 'Terlalu banyak percobaan. Coba lagi dalam ' . RateLimiter::availableIn($key) . ' detik.']);
        }

        $matches = $phone ? $this->findByPhone($phone) : collect();
        $ids = $matches
            ->filter(fn (Customer $c) => $c->portal_password && \Illuminate\Support\Facades\Hash::check($request->password, $c->portal_password))
            ->pluck('id')->all();

        if (!$ids) {
            RateLimiter::hit($key, 300);
            $message = match (true) {
                $matches->isEmpty() => 'Nomor HP ini belum terdaftar sebagai pelanggan. Hubungi penyedia internet Anda.',
                $matches->every(fn (Customer $c) => !$c->portal_password) => 'Nomor ini belum punya password portal. Minta password ke penyedia internet Anda, buka tautan dari pesan tagihan, atau pakai "Lupa password" untuk masuk dengan kode WhatsApp.',
                default => 'Password salah. Lupa? Pakai "Lupa password" untuk masuk dengan kode WhatsApp.',
            };

            return back()->withInput($request->only('phone'))->withErrors(['phone' => $message]);
        }

        RateLimiter::clear($key);
        $this->signIn($request, $ids);

        return redirect()->route('portal.index');
    }

    /** Pelanggan mengganti password portalnya sendiri. */
    public function changePassword(Request $request)
    {
        $customer = $this->current($request) ?? abort(403);
        $request->validate(['password' => 'required|string|min:6|max:100|confirmed'], [], ['password' => 'password baru']);

        $customer->forceFill(['portal_password' => $request->password])->saveQuietly();

        return redirect()->route('portal.index')->with('success', 'Password portal diganti. Gunakan nomor HP & password baru untuk masuk berikutnya.');
    }

    /** Langkah 1: nomor HP → kirim kode OTP. */
    public function sendOtp(Request $request)
    {
        $request->validate(['phone' => 'required|string|max:30']);
        $phone = Channels::normalizePhone($request->phone);
        if (!$phone) {
            return back()->withInput()->withErrors(['phone' => 'Nomor HP tidak valid.']);
        }

        $key = 'portal-otp:' . $phone;
        if (RateLimiter::tooManyAttempts($key, 3) || RateLimiter::tooManyAttempts('portal-otp-ip:' . $request->ip(), 10)) {
            return back()->withInput()->withErrors(['phone' => 'Terlalu banyak permintaan kode. Coba lagi dalam beberapa menit.']);
        }
        RateLimiter::hit($key, 600);
        RateLimiter::hit('portal-otp-ip:' . $request->ip(), 600);

        $matches = $this->findByPhone($phone);
        if ($matches->isEmpty()) {
            return back()->withInput()->withErrors(['phone' => 'Nomor ini belum terdaftar sebagai pelanggan. Hubungi penyedia internet Anda.']);
        }

        $code = (string) random_int(100000, 999999);
        $via = $this->deliverOtp($matches, $phone, $code);
        if (!$via) {
            return back()->withInput()->withErrors(['phone' => 'Kode belum bisa dikirim karena penyedia internet Anda belum mengaktifkan notifikasi WhatsApp/Telegram. Gunakan tautan pribadi dari pesan tagihan, atau hubungi penyedia internet Anda.']);
        }

        Cache::put('portal-otp:' . $phone, ['hash' => hash('sha256', $code), 'ids' => $matches->pluck('id')->all(), 'tries' => 0], self::OTP_TTL);
        $request->session()->put('portal_phone', $phone);

        return redirect()->route('portal.verify')->with('success', "Kode 6 angka sudah dikirim lewat {$via}. Berlaku 10 menit.");
    }

    public function verifyForm(Request $request)
    {
        $phone = $request->session()->get('portal_phone');

        return $phone ? view('portal.verify', ['phone' => $phone]) : redirect()->route('portal.index');
    }

    /** Langkah 2: cocokkan kode. */
    public function verify(Request $request)
    {
        $request->validate(['code' => 'required|digits:6']);
        $phone = $request->session()->get('portal_phone');
        $otp = $phone ? Cache::get('portal-otp:' . $phone) : null;
        if (!$otp) {
            return redirect()->route('portal.index')->withInput(['mode' => 'otp'])->withErrors(['phone' => 'Kode sudah kedaluwarsa. Minta kode baru.']);
        }

        if (!hash_equals($otp['hash'], hash('sha256', $request->code))) {
            $otp['tries']++;
            if ($otp['tries'] >= 5) {
                Cache::forget('portal-otp:' . $phone);

                return redirect()->route('portal.index')->withInput(['mode' => 'otp'])->withErrors(['phone' => 'Kode salah 5 kali. Minta kode baru.']);
            }
            Cache::put('portal-otp:' . $phone, $otp, self::OTP_TTL);

            return back()->withErrors(['code' => 'Kode salah. Sisa ' . (5 - $otp['tries']) . ' percobaan.']);
        }

        Cache::forget('portal-otp:' . $phone);
        $request->session()->forget('portal_phone');
        $this->signIn($request, $otp['ids']);

        return redirect()->route('portal.index');
    }

    /** Cetak / simpan PDF invoice milik pelanggan yang sedang masuk (lunas atau belum). */
    public function invoice(Request $request, int $invoice)
    {
        $customer = $this->current($request);
        if (!$customer || !$customer->business) {
            return redirect()->route('portal.index');
        }

        $inv = Invoice::withoutGlobalScope('tenant')->where('customer_id', $customer->id)
            ->where('status', '!=', 'void')->findOrFail($invoice);
        $inv->setRelation('customer', $customer);

        $payments = \App\Models\Transaction::withoutGlobalScope('tenant')->with('user:id,name')
            ->where('invoice_id', $inv->id)->where('type', 'income')->get()->keyBy('invoice_id');

        return view('admin.invoices.print', [
            'invoices' => collect([$inv]),
            'business' => $customer->business,
            'format' => 'a4',
            'paper' => '58',
            'payments' => $payments,
            'portal' => true,
        ]);
    }

    /** Satu nomor bisa terdaftar di beberapa usaha / beberapa sambungan. */
    public function switch(Request $request, int $customer)
    {
        abort_unless(in_array($customer, $request->session()->get('portal.ids', []), true), 403);
        $request->session()->put('portal.current', $customer);

        return redirect()->route('portal.index');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['portal', 'portal_phone']);

        return redirect()->route('portal.index')->with('success', 'Anda sudah keluar.');
    }

    // ---------------- Bantuan ----------------

    /** Pelanggan (bukan outlet) yang nomornya sama setelah dinormalkan. */
    private function findByPhone(string $phone): Collection
    {
        $tail = substr($phone, -9);

        return $this->customers()->with('business')
            ->where('phone', 'like', '%' . substr($tail, -4) . '%')
            ->where(fn ($q) => $q->whereNull('type')->orWhere('type', '!=', Customer::OUTLET_TYPE))
            ->get()
            ->filter(fn (Customer $c) => $c->business && !$c->business->isPendingDeletion() && Channels::normalizePhone($c->phone) === $phone)
            ->values();
    }

    /** Kirim OTP lewat kanal usaha pertama yang siap. Mengembalikan nama kanal, atau null. */
    private function deliverOtp(Collection $matches, string $phone, string $code): ?string
    {
        foreach ($matches->groupBy('business_id') as $customers) {
            $business = $customers->first()->business;
            $channels = new Channels($business);
            $text = "*{$code}* adalah kode masuk Portal Pelanggan {$business->name}. Berlaku 10 menit. Jangan berikan kode ini kepada siapa pun, termasuk petugas.";

            $tries = [['whatsapp', $phone]];
            foreach ($customers as $c) {
                if ($c->telegram_chat_id) {
                    $tries[] = ['telegram', $c->telegram_chat_id];
                }
            }

            foreach ($tries as [$channel, $to]) {
                if (!$channels->ready($channel)) {
                    continue;
                }
                try {
                    $channels->send($channel, $to, $text);

                    return Channels::LABELS[$channel];
                } catch (\Throwable $e) {
                    Log::warning('OTP portal gagal dikirim: ' . $e->getMessage(), ['business_id' => $business->id, 'channel' => $channel]);
                }
            }
        }

        return null;
    }
}
