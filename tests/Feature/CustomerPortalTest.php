<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Billing\InvoiceGenerator;
use App\Services\Notify\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private ?string $sentOtp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Chrome/126 Mobile Safari/537.36');
        $this->owner = User::factory()->create(['phone' => '0812-1111-2222']);
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
        Http::preventStrayRequests();
        Http::fake(['api.fonnte.com/*' => function (HttpRequest $r) {
            if (preg_match('/\*(\d{6})\*/', $r['message'], $m)) {
                $this->sentOtp = $m[1];
            }

            return Http::response(['status' => true]);
        }]);
    }

    private function customer(array $attrs = [], ?Business $business = null): Customer
    {
        $c = new Customer($attrs + ['name' => 'Budi', 'type' => 'pppoe', 'package_fee' => 150000, 'status' => 'active', 'phone' => '0812 3333 4444', 'product_name' => 'Home 20M']);
        $c->business_id = ($business ?? $this->business)->id;
        $c->save();

        return $c;
    }

    private function enableWhatsapp(): void
    {
        $this->business->forceFill(['notification_channels' => ['whatsapp' => ['provider' => 'fonnte', 'token' => 't']]])->save();
    }

    public function test_personal_link_logs_in_and_shows_bills_and_payment_info(): void
    {
        $customer = $this->customer();
        Notifier::for($this->business)->settings(); // pastikan bawaan
        $this->business->forceFill(['notification_settings' => ['payment_info' => 'Transfer BCA 999']])->save();
        $invoice = (new InvoiceGenerator($this->business))->createFor($customer, now());
        $paid = Invoice::create(['business_id' => $this->business->id, 'customer_id' => $customer->id, 'invoice_number' => 'INV-OLD', 'period_date' => now()->subMonth()->startOfMonth(), 'amount' => 150000, 'status' => 'paid']);

        $this->get(route('portal.link', $customer->portalToken()))->assertRedirect(route('portal.index'));
        $this->get(route('portal.index'))->assertOk()
            ->assertSee('Budi')->assertSee($invoice->invoice_number)->assertSee('Rp 150.000')
            ->assertSee('Transfer BCA 999')->assertSee('INV-OLD')->assertSee('LUNAS');

        // Pelanggan lain tidak terlihat; token salah ditolak
        $other = $this->customer(['name' => 'Siti', 'phone' => '0899']);
        $this->get(route('portal.index'))->assertDontSee('Siti');
        $this->post(route('portal.switch', $other->id))->assertForbidden();
        $this->get(route('portal.link', str_repeat('x', 32)))->assertRedirect(route('portal.index'))->assertSessionHas('error');
    }

    public function test_admin_sets_password_and_customer_logs_in_with_phone_and_password(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->owner)->put(route('customers.portal.password', $customer), ['portal_password' => '123'])->assertSessionHasErrors('portal_password');
        $this->actingAs($this->owner)->put(route('customers.portal.password', $customer), ['portal_password' => 'rahasia9'])
            ->assertSessionHas('portal_password_plain', 'rahasia9');
        $this->assertNotSame('rahasia9', $customer->fresh()->portal_password); // tersimpan sebagai hash
        $this->assertArrayNotHasKey('portal_password', $customer->fresh()->toArray());
        $this->actingAs($this->owner)->get(route('customers.show', $customer))->assertOk()->assertSee('rahasia9'); // sekali, dari flash
        $this->actingAs($this->owner)->get(route('customers.show', $customer))->assertDontSee('rahasia9');
        auth()->logout();

        $this->post(route('portal.login'), ['phone' => '081233334444', 'password' => 'salah'])->assertSessionHasErrors('phone');
        $this->get(route('portal.index'))->assertSee('Masuk');
        $this->post(route('portal.login'), ['phone' => '+62 812 3333 4444', 'password' => 'rahasia9'])->assertRedirect(route('portal.index'));
        $this->get(route('portal.index'))->assertOk()->assertSee('Budi')->assertSee('Password portal');

        // Pelanggan mengganti password sendiri
        $this->put(route('portal.password'), ['password' => 'baru1234', 'password_confirmation' => 'beda'])->assertSessionHasErrors('password');
        $this->put(route('portal.password'), ['password' => 'baru1234', 'password_confirmation' => 'baru1234'])->assertSessionHas('success');
        $this->post(route('portal.logout'));
        $this->post(route('portal.login'), ['phone' => '081233334444', 'password' => 'rahasia9'])->assertSessionHasErrors('phone');
        $this->post(route('portal.login'), ['phone' => '081233334444', 'password' => 'baru1234'])->assertRedirect(route('portal.index'));
    }

    public function test_password_login_is_rate_limited_and_ignores_customers_without_password(): void
    {
        $this->customer(); // tanpa password
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('portal.login'), ['phone' => '081233334444', 'password' => '']);
            $this->post(route('portal.login'), ['phone' => '081233334444', 'password' => 'apa saja']);
        }
        $this->post(route('portal.login'), ['phone' => '081233334444', 'password' => 'x'])
            ->assertSessionHasErrors('phone');
        $this->assertStringContainsString('Terlalu banyak', session('errors')->first('phone'));
        $this->assertNull(session('portal'));
    }

    public function test_regenerated_link_revokes_old_one(): void
    {
        $customer = $this->customer();
        $old = $customer->portalToken();

        $this->actingAs($this->owner)->post(route('customers.portal.reset', $customer))->assertSessionHas('success');
        auth()->logout();

        $this->get(route('portal.link', $old))->assertSessionHas('error');
        $this->get(route('portal.link', $customer->fresh()->portal_token))->assertRedirect(route('portal.index'));
    }

    public function test_phone_login_with_otp_via_whatsapp(): void
    {
        $this->enableWhatsapp();
        $customer = $this->customer();
        // Nomor yang sama di usaha lain ikut bisa dipilih setelah masuk
        $owner2 = User::factory()->create();
        $second = $this->customer(['name' => 'Budi Kantor'], Business::registerFor($owner2, 'Net Lain'));

        $this->post(route('portal.otp'), ['phone' => '+62 812-3333-4444'])->assertRedirect(route('portal.verify'));
        $this->assertNotNull($this->sentOtp);

        $this->post(route('portal.verify.submit'), ['code' => $this->sentOtp === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->post(route('portal.verify.submit'), ['code' => $this->sentOtp])->assertRedirect(route('portal.index'));
        $this->get(route('portal.index'))->assertOk()->assertSee('Budi')->assertSee('Net Lain');

        $this->post(route('portal.switch', $second->id))->assertRedirect();
        $this->get(route('portal.index'))->assertSee('Budi Kantor');

        // Kode sekali pakai
        $this->post(route('portal.logout'));
        $this->get(route('portal.index'))->assertSee('Kirim kode masuk');
    }

    public function test_phone_login_errors(): void
    {
        $this->customer();
        // Belum terdaftar
        $this->post(route('portal.otp'), ['phone' => '0857 0000 1111'])->assertSessionHasErrors('phone');
        // Terdaftar tapi usaha belum mengaktifkan WhatsApp/Telegram
        $this->post(route('portal.otp'), ['phone' => '081233334444'])->assertSessionHasErrors('phone');
        $this->assertNull($this->sentOtp);
    }

    public function test_messages_include_personal_portal_link(): void
    {
        $this->enableWhatsapp();
        $customer = $this->customer();
        (new InvoiceGenerator($this->business))->createFor($customer, now());

        $this->assertStringContainsString($customer->fresh()->portalUrl(), \App\Models\NotificationLog::where('event', 'invoice_created')->value('message'));
    }

    public function test_link_preview_bots_get_blank_page_and_are_not_signed_in(): void
    {
        $customer = $this->customer();
        $url = route('portal.link', $customer->portalToken());

        foreach (['WhatsApp/2.24.1 A', 'facebookexternalhit/1.1', 'TelegramBot (like TwitterBot)', 'axios/1.6.0', 'Go-http-client/1.1', ''] as $ua) {
            $this->withHeader('User-Agent', $ua)->get($url)->assertOk()
                ->assertDontSee('RTRW Net')->assertDontSee('<img', false)->assertSessionMissing('portal');
        }
        $this->withHeader('User-Agent', 'WhatsApp/2.24.1 A')->get(route('portal.index'))->assertOk()->assertDontSee('RTRW Net');

        // Orang (browser) tetap masuk
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Safari/604.1')->get($url)->assertRedirect(route('portal.index'));
        $this->get(route('portal.index'))->assertSee('Budi');
    }

    public function test_customer_prints_own_invoices_and_sees_service_status(): void
    {
        $customer = $this->customer(['status' => 'isolated']);
        $other = $this->customer(['name' => 'Siti', 'phone' => '0899']);
        $unpaid = Invoice::create(['business_id' => $this->business->id, 'customer_id' => $customer->id, 'invoice_number' => 'INV-NOW', 'period_date' => now()->startOfMonth(), 'amount' => 150000, 'status' => 'unpaid']);
        $paid = Invoice::create(['business_id' => $this->business->id, 'customer_id' => $customer->id, 'invoice_number' => 'INV-OLD', 'period_date' => now()->subMonth()->startOfMonth(), 'amount' => 150000, 'status' => 'paid']);
        $foreign = Invoice::create(['business_id' => $this->business->id, 'customer_id' => $other->id, 'invoice_number' => 'INV-SITI', 'period_date' => now()->startOfMonth(), 'amount' => 99000, 'status' => 'unpaid']);

        // Belum masuk: kembali ke login
        $this->get(route('portal.invoice', $unpaid->id))->assertRedirect(route('portal.index'));

        $this->get(route('portal.link', $customer->portalToken()));
        $this->get(route('portal.index'))->assertSee('Status layanan')->assertSee('Terisolir')
            ->assertSee(route('portal.invoice', $unpaid->id))->assertSee(route('portal.invoice', $paid->id));

        $this->get(route('portal.invoice', $unpaid->id))->assertOk()->assertSee('INV-NOW')->assertSee('BELUM BAYAR')
            ->assertDontSee(route('invoices.print', $unpaid->id));
        $this->get(route('portal.invoice', $paid->id))->assertOk()->assertSee('INV-OLD')->assertSee('LUNAS');
        $this->get(route('portal.invoice', $foreign->id))->assertNotFound();

        $customer->forceFill(['status' => 'active', 'is_isolated' => false])->save();
        $this->get(route('portal.index'))->assertSee('Aktif')->assertDontSee('Terisolir');
    }
}
