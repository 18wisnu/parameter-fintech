<?php

namespace Tests\Feature;

use App\Jobs\SendNotification;
use App\Models\Broadcast;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/126');
        $this->owner = User::factory()->create();
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
        $this->business->forceFill([
            'notification_channels' => ['whatsapp' => ['provider' => 'fonnte', 'token' => 't']],
            'notification_settings' => ['wa_delay_min' => 0, 'wa_delay_max' => 0],
        ])->save();
        Http::preventStrayRequests();
        Http::fake(['api.fonnte.com/*' => function ($r) {
            $this->sent[] = $r->data();

            return Http::response(['status' => true]);
        }]);
    }

    private function customer(array $attrs = [], ?Business $business = null): Customer
    {
        $c = new Customer($attrs + ['name' => 'Budi', 'type' => 'pppoe', 'package_fee' => 150000, 'status' => 'active', 'phone' => '081233334444', 'product_name' => 'Home 20M']);
        $c->business_id = ($business ?? $this->business)->id;
        $c->save();

        return $c;
    }

    private function invoice(Customer $c, string $status = 'unpaid'): Invoice
    {
        return Invoice::create(['business_id' => $c->business_id, 'customer_id' => $c->id, 'invoice_number' => 'INV-' . $c->id . '-' . $status,
            'period_date' => now()->startOfMonth(), 'amount' => 150000, 'status' => $status]);
    }

    public function test_broadcast_goes_to_filtered_customers_with_personal_variables(): void
    {
        Storage::fake('public');
        $budi = $this->customer();
        $siti = $this->customer(['name' => 'Siti', 'phone' => '0857 1111 2222', 'product_name' => 'Home 50M']);
        $this->customer(['name' => 'Nonaktif', 'phone' => '0857 3333 4444', 'status' => 'inactive']);
        $this->customer(['name' => 'Tanpa HP', 'phone' => null]);
        $this->invoice($siti);

        $this->actingAs($this->owner)->get(route('admin.broadcast.index'))->assertOk()->assertSee('Broadcast')->assertSee('Home 50M');
        $this->actingAs($this->owner)->getJson(route('admin.broadcast.count', ['status' => 'active']))
            ->assertJson(['total' => 3, 'whatsapp' => 2]);
        $this->actingAs($this->owner)->getJson(route('admin.broadcast.count', ['billing' => 'unpaid']))->assertJson(['total' => 1]);

        $this->actingAs($this->owner)->post(route('admin.broadcast.store'), [
            'status' => 'active', 'channels' => ['whatsapp'],
            'message' => "Yth. *{nama}* paket {paket}: maintenance Minggu 01.00.\n{usaha}",
            'banner' => UploadedFile::fake()->image('promo.jpg'),
        ])->assertRedirect(route('admin.broadcast.index'))->assertSessionHas('success');

        $bc = Broadcast::first();
        $this->assertSame(3, $bc->recipients);
        $this->assertSame(2, $bc->queued);
        $this->assertNotNull($bc->image);
        Storage::disk('public')->assertExists($bc->image);
        $logs = NotificationLog::where('broadcast_id', $bc->id)->orderBy('id')->get();
        $this->assertSame(['broadcast'], $logs->pluck('event')->unique()->values()->all());
        $this->assertSame(['sent'], $logs->pluck('status')->unique()->values()->all());
        $this->assertStringContainsString('Yth. *Budi* paket Home 20M', $logs[0]->message);
        $this->assertStringContainsString('Yth. *Siti* paket Home 50M', $logs[1]->message);
        $this->assertStringContainsString('RTRW Net', $logs[0]->message);
        $this->assertNotNull($logs[0]->image);
        $this->assertCount(2, $this->sent);

        // Filter paket hanya Siti
        $this->actingAs($this->owner)->post(route('admin.broadcast.store'), ['package' => 'Home 50M', 'channels' => ['whatsapp'], 'message' => 'Halo {nama}']);
        $this->assertSame(1, Broadcast::latest('id')->first()->queued);
        $this->assertStringContainsString('Riwayat broadcast', $this->actingAs($this->owner)->get(route('admin.broadcast.index'))->getContent());
    }

    public function test_broadcast_to_outlets_is_separate_from_customers(): void
    {
        $this->customer();
        $outlet = $this->customer(['name' => 'Toko Berkah', 'type' => 'reseller', 'phone' => '0857 1111 2222', 'product_name' => null]);
        $empty = $this->customer(['name' => 'Warung Tanpa HP', 'type' => 'reseller', 'phone' => null, 'product_name' => null, 'mixradius_entity_id' => '9']);
        $this->customer(['name' => 'Outlet Tutup', 'type' => 'reseller', 'phone' => '0857 5555 6666', 'status' => 'inactive']);

        $this->actingAs($this->owner)->get(route('outlets.index'))->assertSee(route('admin.broadcast.index', ['audience' => 'outlet']), false);
        $this->get(route('admin.broadcast.count'))->assertJson(['total' => 1, 'no_phone' => []]);
        $this->get(route('admin.broadcast.count', ['audience' => 'all']))->assertJson(['total' => 3, 'whatsapp' => 2]);
        // Filter khusus pelanggan diabaikan untuk outlet
        $this->get(route('admin.broadcast.count', ['audience' => 'outlet', 'billing' => 'unpaid', 'package' => 'Home 20M', 'status' => 'isolated']))
            ->assertJson(['total' => 2, 'whatsapp' => 1, 'no_phone' => [['name' => 'Warung Tanpa HP', 'url' => route('customers.edit', $empty->id)]]]);

        // Nomor outlet hasil sinkron bisa diisi dari tautan tersebut
        $this->get(route('customers.edit', $empty))->assertOk();
        $this->put(route('customers.update', $empty), ['name' => $empty->name, 'type' => 'reseller', 'package_fee' => 0, 'phone' => '0857 7777 8888'])->assertSessionHasNoErrors();
        $this->assertSame('0857 7777 8888', $empty->fresh()->phone);

        // Variabel khusus pelanggan ditolak, dan pilihan Outlet tidak kembali ke Pelanggan
        $this->from(route('admin.broadcast.index'))->followingRedirects()
            ->post(route('admin.broadcast.store'), ['audience' => 'outlet', 'channels' => ['whatsapp'], 'message' => 'Paket {paket}'])
            ->assertSee('hanya berlaku untuk pelanggan')->assertViewHas('filters', fn ($f) => $f['audience'] === 'outlet');
        $this->assertSame(0, Broadcast::count());

        $this->post(route('admin.broadcast.store'), ['audience' => 'outlet', 'channels' => ['whatsapp'], 'message' => 'Halo {nama}, stok baru.']);
        $this->assertSame(['Halo Toko Berkah, stok baru.', 'Halo Warung Tanpa HP, stok baru.'], NotificationLog::orderBy('id')->pluck('message')->all());
        $this->assertSame('outlet', Broadcast::first()->filters['audience']);
        $this->get(route('admin.broadcast.index'))->assertSee('2 outlet');
    }

    public function test_unconfigured_channel_and_empty_filter_are_rejected(): void
    {
        $this->customer();
        $this->actingAs($this->owner)->post(route('admin.broadcast.store'), ['channels' => ['telegram'], 'message' => 'x'])->assertSessionHasErrors('channels.0');
        $this->actingAs($this->owner)->post(route('admin.broadcast.store'), ['status' => 'isolated', 'channels' => ['whatsapp'], 'message' => 'x'])->assertSessionHas('error');
        $this->assertSame(0, Broadcast::count());
    }

    public function test_remaining_messages_can_be_cancelled(): void
    {
        Queue::fake();
        $this->customer();
        $this->customer(['name' => 'Siti', 'phone' => '0857 1111 2222']);
        $this->actingAs($this->owner)->post(route('admin.broadcast.store'), ['channels' => ['whatsapp'], 'message' => 'Halo {nama}']);
        $bc = Broadcast::first();
        $this->assertSame(2, NotificationLog::where('broadcast_id', $bc->id)->where('status', 'queued')->count());

        $this->actingAs($this->owner)->post(route('admin.broadcast.cancel', $bc))->assertSessionHas('success');
        $this->assertSame(2, NotificationLog::where('broadcast_id', $bc->id)->where('status', 'cancelled')->count());
        $this->assertNotNull($bc->fresh()->cancelled_at);

        // Job yang telanjur diantrekan tidak mengirim pesan yang dibatalkan
        NotificationLog::where('broadcast_id', $bc->id)->pluck('id')->each(fn ($id) => (new SendNotification($id))->handle());
        $this->assertCount(0, $this->sent);
        $this->actingAs($this->owner)->get(route('admin.notifications.index'))->assertSee('Dibatalkan')->assertSee('Broadcast');
    }

    public function test_broadcast_is_limited_to_own_business_and_managers(): void
    {
        $owner2 = User::factory()->create();
        $other = Business::registerFor($owner2, 'Net Lain');
        $this->customer(['name' => 'Pelanggan Lain'], $other);
        $this->customer();
        $foreign = Broadcast::create(['business_id' => $other->id, 'message' => 'x', 'channels' => ['whatsapp']]);

        $this->actingAs($this->owner)->post(route('admin.broadcast.cancel', $foreign))->assertNotFound();
        $this->actingAs($this->owner)->post(route('admin.broadcast.store'), ['status' => 'all', 'channels' => ['whatsapp'], 'message' => 'Halo {nama}']);
        $this->assertSame(1, Broadcast::where('business_id', $this->business->id)->first()->recipients);

        $collector = User::factory()->create();
        $collector->businesses()->attach($this->business->id, ['role' => 'kolektor']);
        $collector->forceFill(['current_business_id' => $this->business->id])->save();
        $this->actingAs($collector)->post(route('admin.broadcast.store'), ['channels' => ['whatsapp'], 'message' => 'spam'])->assertRedirect(route('mobile.home'));
    }

    public function test_manual_send_from_invoice_uses_template_even_when_auto_event_is_off(): void
    {
        $settings = $this->business->notification_settings;
        $settings['events'] = ['due_reminder' => ['whatsapp' => false], 'payment_received' => ['whatsapp' => false]];
        $this->business->forceFill(['notification_settings' => $settings])->save();
        $c = $this->customer(['due_date' => now()->addDays(2)->toDateString()]);
        $unpaid = $this->invoice($c);
        $paid = $this->invoice($c, 'paid');

        $this->actingAs($this->owner)->get(route('invoices.index'))->assertSee('Kirim pengingat')->assertSee('Kirim bukti bayar');
        $this->actingAs($this->owner)->post(route('invoices.notify', $unpaid->id), ['kind' => 'reminder'])->assertSessionHas('success');
        $log = NotificationLog::latest('id')->first();
        $this->assertSame('due_reminder', $log->event);
        $this->assertStringContainsString('dalam 2 hari', $log->message);
        $this->assertStringContainsString($unpaid->invoice_number, $log->message);

        $this->actingAs($this->owner)->post(route('invoices.notify', $paid->id), ['kind' => 'receipt'])->assertSessionHas('success');
        $this->assertSame('payment_received', NotificationLog::latest('id')->first()->event);
        $this->actingAs($this->owner)->post(route('invoices.notify', $paid->id), ['kind' => 'reminder'])->assertSessionHas('error');
        $this->assertCount(2, $this->sent);

        // Tagihan usaha lain tidak bisa dipakai
        $other = Business::registerFor(User::factory()->create(), 'Net Lain');
        $foreign = $this->invoice($this->customer([], $other));
        $this->actingAs($this->owner)->post(route('invoices.notify', $foreign->id), ['kind' => 'reminder'])->assertNotFound();
    }

    public function test_slow_banner_upload_falls_back_to_text_with_clear_note(): void
    {
        $this->business->forceFill(['notification_channels' => ['whatsapp' => ['provider' => 'gowa', 'url' => 'https://wa.gowa.test']]])->save();
        $texts = 0;
        Http::fake([
            'wa.gowa.test/send/image' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
            'wa.gowa.test/send/message' => function () use (&$texts) {
                $texts++;

                return Http::response(['code' => 'SUCCESS']);
            },
        ]);
        $log = NotificationLog::create(['business_id' => $this->business->id, 'event' => 'manual', 'channel' => 'whatsapp', 'recipient' => '081233334444',
            'message' => 'Halo', 'image' => 'https://app.test/b.jpg', 'status' => 'queued']);
        (new SendNotification($log->id))->handle();

        $this->assertSame(['sent', 'Banner tidak terkirim (unggah gambar ke WhatsApp terlalu lama); pesan dikirim sebagai teks.', 1], [$log->fresh()->status, $log->fresh()->error, $texts]);
    }

    public function test_custom_message_and_bulk_reminders(): void
    {
        $budi = $this->customer();
        $siti = $this->customer(['name' => 'Siti', 'phone' => '0857 1111 2222']);
        $this->invoice($budi);
        $this->invoice($siti);
        $this->invoice($this->customer(['name' => 'Berhenti', 'phone' => '0857 9999 0000', 'status' => 'inactive']));

        $this->actingAs($this->owner)->get(route('customers.show', $budi))->assertSee('Kirim Pesan');
        $this->actingAs($this->owner)->post(route('customers.notify', $budi), ['kind' => 'custom', 'channels' => ['whatsapp'], 'message' => 'Halo {nama}, teknisi datang jam 10.'])
            ->assertSessionHas('success');
        $log = NotificationLog::latest('id')->first();
        $this->assertSame(['manual', 'Halo Budi, teknisi datang jam 10.'], [$log->event, $log->message]);
        $this->actingAs($this->owner)->post(route('customers.notify', $budi), ['kind' => 'custom', 'channels' => ['whatsapp']])->assertSessionHasErrors('message');

        $this->actingAs($this->owner)->post(route('invoices.remindAll'), ['month' => now()->month, 'year' => now()->year])->assertSessionHas('success');
        $this->assertSame(2, NotificationLog::where('event', 'due_reminder')->count()); // pelanggan nonaktif dilewati
        $this->assertCount(3, $this->sent);
    }
}
