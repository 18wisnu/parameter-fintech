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
}
