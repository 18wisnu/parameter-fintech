<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Billing\InvoiceGenerator;
use App\Services\Finance\Ledger;
use App\Services\Notify\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private array $fonnteReply = ['status' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['phone' => '0812-1111-2222']);
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
        Http::preventStrayRequests();
        Http::fake([
            'api.fonnte.com/*' => fn () => Http::response($this->fonnteReply),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'rtrw_bot']]),
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'x']]]),
        ]);
    }

    private function fonnte(): void
    {
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), ['provider' => 'fonnte', 'token' => 'tok-123'])
            ->assertSessionHas('success');
        $this->business->refresh();
    }

    private function customer(array $attrs = []): Customer
    {
        $c = new Customer($attrs + ['name' => 'Budi', 'type' => 'pppoe', 'package_fee' => 150000, 'status' => 'active', 'phone' => '081233334444']);
        $c->business_id = $this->business->id;
        $c->save();

        return $c;
    }

    private function member(string $role, array $attrs = []): User
    {
        $u = User::factory()->create($attrs);
        $this->business->users()->attach($u->id, ['role' => $role]);

        return $u;
    }

    public function test_invoice_and_payment_send_whatsapp_to_customer_and_staff(): void
    {
        $this->fonnte();
        $customer = $this->customer();

        $invoice = (new InvoiceGenerator($this->business))->createFor($customer, now());

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.fonnte.com')
            && $r['target'] === '6281233334444'
            && str_contains($r['message'], 'Bapak/Ibu *Budi*')
            && str_contains($r['message'], 'Rp 150.000')
            && $r->header('Authorization')[0] === 'tok-123');
        $this->assertSame('sent', NotificationLog::where('event', 'invoice_created')->value('status'));

        Ledger::payInvoice($invoice, 'cash', $this->owner);

        $this->assertSame(1, NotificationLog::where('event', 'payment_received')->where('status', 'sent')->count());
        $staff = NotificationLog::where('event', 'staff_payment')->first();
        $this->assertSame('081211112222', preg_replace('/\D/', '', $staff->recipient));
        $this->assertStringContainsString('PEMBAYARAN MASUK', $staff->message);
        $this->assertStringContainsString('Budi', $staff->message); // {nama} = pelanggan, bukan nama penerima
    }

    public function test_nothing_is_sent_when_channel_not_configured_or_event_disabled(): void
    {
        $customer = $this->customer();
        (new InvoiceGenerator($this->business))->createFor($customer, now());
        $this->assertSame(0, NotificationLog::count());

        $this->fonnte();
        $this->actingAs($this->owner)->put(route('admin.notifications.events'), ['events' => ['payment_received' => ['whatsapp' => 1]]])
            ->assertSessionHas('success');

        $invoice = (new InvoiceGenerator($this->business->fresh()))->createFor($customer, now()->addMonth());
        $this->assertSame(0, NotificationLog::where('event', 'invoice_created')->count()); // dimatikan
        Ledger::payInvoice($invoice, 'cash', $this->owner);
        $this->assertSame(1, NotificationLog::where('event', 'payment_received')->count());
    }

    public function test_custom_template_is_used(): void
    {
        $this->fonnte();
        $this->actingAs($this->owner)->put(route('admin.notifications.payment_info'), ['payment_info' => 'BCA 123'])->assertSessionHas('success');
        $this->actingAs($this->owner)->put(route('admin.notifications.template', 'invoice_created'), [
            'template' => 'Yth *{nama}* ({id_pelanggan}), tagihan {jumlah}. Bayar: {info_bayar}',
            'subject' => 'Tagihan {periode}',
        ])->assertRedirect();
        // Simpan jadwal kirim tidak boleh menghapus template
        $events = collect(Notifier::EVENTS)->map(fn () => ['whatsapp' => 1])->all();
        $this->actingAs($this->owner)->put(route('admin.notifications.events'), ['events' => $events]);

        (new InvoiceGenerator($this->business->fresh()))->createFor($this->customer(['customer_id' => 'PLG-7']), now());
        $this->assertSame('Yth *Budi* (PLG-7), tagihan Rp 150.000. Bayar: BCA 123', NotificationLog::value('message'));
        $this->assertStringStartsWith('Tagihan ', NotificationLog::value('subject'));

        // Reset kembali ke teks bawaan
        $this->actingAs($this->owner)->put(route('admin.notifications.template', 'invoice_created'), ['reset' => 1]);
        $notifier = Notifier::for($this->business->fresh());
        $this->assertSame(Notifier::EVENTS['invoice_created']['template'], $notifier->template('invoice_created'));
        $this->assertFalse($notifier->isCustom('invoice_created'));
    }

    public function test_template_page_renders_and_formatting_per_channel(): void
    {
        $this->actingAs($this->owner)->get(route('admin.notifications.templates'))
            ->assertOk()->assertSee('Template Pesan')->assertSee('INFORMASI TAGIHAN INTERNET');

        $this->assertSame('<b>LUNAS</b> &lt;x&gt; <i>otomatis</i> id_pel', \App\Services\Notify\Channels::toTelegramHtml('*LUNAS* <x> _otomatis_ id_pel'));
        $this->assertSame('LUNAS otomatis', \App\Services\Notify\Channels::stripFormatting('*LUNAS* _otomatis_'));
    }

    public function test_failed_send_is_logged_and_does_not_break_billing(): void
    {
        $this->fonnteReply = ['status' => false, 'reason' => 'device disconnected'];
        $this->fonnte();

        $invoice = (new InvoiceGenerator($this->business))->createFor($this->customer(), now());

        $this->assertNotNull($invoice);
        $log = NotificationLog::first();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('device disconnected', $log->error);
    }

    public function test_whatsapp_cloud_api_uses_approved_template(): void
    {
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), [
            'provider' => 'cloud', 'token' => 'EAAG', 'phone_number_id' => '1098', 'template' => 'notifikasi', 'language' => 'id',
        ])->assertSessionHas('success');

        $this->actingAs($this->owner)->post(route('admin.notifications.test', 'whatsapp'), ['to' => '0812 3333 4444'])->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com/v21.0/1098/messages')
            && $r['to'] === '6281233334444'
            && $r['template']['name'] === 'notifikasi'
            && !str_contains($r['template']['components'][0]['parameters'][0]['text'], "\n"));
    }

    public function test_whatsapp_via_mpwa_gateway(): void
    {
        Http::fake(['wa.contoh.test/*' => Http::sequence()
            ->push(['status' => true, 'msg' => 'Message sent successfully!'])
            ->push(['status' => false, 'msg' => 'Device not connected'])]);

        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), [
            'provider' => 'mpwa', 'url' => 'https://wa.contoh.test/', 'token' => 'key-9', 'sender' => '0812 9999 0000',
        ])->assertSessionHas('success');
        $cfg = $this->business->fresh()->notification_channels['whatsapp'];
        $this->assertSame(['https://wa.contoh.test', '6281299990000'], [$cfg['url'], $cfg['sender']]);

        $this->actingAs($this->owner)->post(route('admin.notifications.test', 'whatsapp'), ['to' => '0812 3333 4444'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://wa.contoh.test/send-message'
            && $r['api_key'] === 'key-9' && $r['sender'] === '6281299990000' && $r['number'] === '6281233334444');

        $this->actingAs($this->owner)->post(route('admin.notifications.test', 'whatsapp'), ['to' => '0812 3333 4444']);
        $this->assertSame('MPWA: Device not connected', NotificationLog::latest('id')->value('error'));

        // URL wajib untuk MPWA; API key tidak pernah tampil di halaman
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), ['provider' => 'mpwa', 'token' => 'x', 'sender' => '0812'])
            ->assertSessionHasErrors('url');
        $this->actingAs($this->owner)->get(route('admin.notifications.index'))->assertOk()->assertDontSee('key-9');
    }

    public function test_banner_image_is_uploaded_and_sent_with_caption_falling_back_to_text(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        Http::fake(['wa.contoh.test/send-media' => Http::sequence()
            ->push(['status' => true, 'msg' => 'ok'])
            ->push(['status' => false, 'msg' => 'Failed to download media']),
            'wa.contoh.test/send-message' => Http::response(['status' => true, 'msg' => 'ok'])]);
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), [
            'provider' => 'mpwa', 'url' => 'https://wa.contoh.test', 'token' => 'key-9', 'sender' => '081299990000',
        ])->assertSessionHas('success');

        // Bukan gambar ditolak
        $this->actingAs($this->owner)->put(route('admin.notifications.template', 'invoice_created'), [
            'banner' => \Illuminate\Http\UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('banner');

        $this->actingAs($this->owner)->put(route('admin.notifications.template', 'invoice_created'), [
            'banner' => \Illuminate\Http\UploadedFile::fake()->image('promo.jpg', 800, 400),
        ])->assertSessionHas('success');
        $path = $this->business->fresh()->notification_settings['banners']['invoice_created'];
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($path);
        $url = \Illuminate\Support\Facades\Storage::disk('public')->url($path);
        $this->actingAs($this->owner)->get(route('admin.notifications.templates'))->assertSee(basename($path), false);

        // Tagihan baru → foto + keterangan
        $this->business->refresh();
        (new InvoiceGenerator($this->business))->createFor($this->customer(), now());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://wa.contoh.test/send-media'
            && $r['media_type'] === 'image' && $r['url'] === $url && $r['number'] === '6281233334444'
            && str_contains($r['caption'], 'Bapak/Ibu *Budi*'));
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === 'https://wa.contoh.test/send-message');
        $this->assertSame([$url, 'sent', null], array_values(NotificationLog::latest('id')->first()->only(['image', 'status', 'error'])));

        // Gambar gagal → teks tetap terkirim, alasan dicatat
        (new InvoiceGenerator($this->business))->createFor($this->customer(['name' => 'Siti', 'phone' => '081255556666']), now());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://wa.contoh.test/send-message' && $r['number'] === '6281255556666');
        $log = NotificationLog::latest('id')->first();
        $this->assertSame('sent', $log->status);
        $this->assertStringContainsString('Failed to download media', $log->error);

        // Hapus banner → file ikut dibuang
        $this->actingAs($this->owner)->put(route('admin.notifications.template', 'invoice_created'), ['remove_banner' => 1])->assertSessionHas('success');
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($path);
        $this->assertNull(Notifier::for($this->business->fresh())->banner('invoice_created'));
    }

    public function test_telegram_banner_uses_send_photo(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->business->forceFill([
            'notification_channels' => ['telegram' => ['token' => '123:ABC']],
            'notification_settings' => ['banners' => ['invoice_created' => 'banners/1/promo.jpg']],
        ])->save();

        (new \App\Services\Notify\Channels($this->business))->send('telegram', '555', '*Halo* Budi', null, 'https://x.test/storage/banners/1/promo.jpg');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sendPhoto') && $r['photo'] === 'https://x.test/storage/banners/1/promo.jpg'
            && $r['caption'] === '<b>Halo</b> Budi' && $r['chat_id'] === '555');
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sendMessage'));
    }

    public function test_whatsapp_via_wablas_and_test_box_prefills_own_number(): void
    {
        Http::fake(['jogja.wablas.test/*' => Http::response(['status' => true, 'message' => 'Message is pending'])]);

        // Sebelum kanal disimpan: petunjuk, bukan form uji
        $this->actingAs($this->owner)->get(route('admin.notifications.index'))->assertSee('simpan</b> pengaturan WhatsApp', false);

        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), [
            'provider' => 'wablas', 'url' => 'https://jogja.wablas.test', 'token' => 'tok-w', 'secret' => 'sec-w',
        ])->assertSessionHas('success');

        $this->actingAs($this->owner)->get(route('admin.notifications.index'))
            ->assertSee('value="0812-1111-2222"', false)->assertDontSee('sec-w')->assertDontSee('tok-w');

        $this->actingAs($this->owner)->post(route('admin.notifications.test', 'whatsapp'), ['to' => '0812-1111-2222'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://jogja.wablas.test/api/send-message'
            && $r->header('Authorization')[0] === 'tok-w.sec-w' && $r['phone'] === '6281211112222');
        $this->assertSame('sent', NotificationLog::latest('id')->value('status'));
    }

    public function test_whatsapp_via_go_whatsapp_with_basic_auth_and_device(): void
    {
        Http::fake(['wa.gowa.test/*' => Http::sequence()
            ->push(['code' => 'SUCCESS', 'message' => 'Success', 'results' => ['message_id' => 'X1']])
            ->push(['code' => 'INTERNAL_SERVER_ERROR', 'message' => 'you are not loggin'], 500)]);

        // Tanpa Basic Auth pun boleh disimpan
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), [
            'provider' => 'gowa', 'url' => 'https://wa.gowa.test/', 'username' => 'admin', 'token' => 'rahasia-gowa', 'device' => 'hp-kantor',
        ])->assertSessionHas('success');
        $this->actingAs($this->owner)->get(route('admin.notifications.index'))
            ->assertSee('value="admin"', false)->assertSee('hp-kantor')->assertDontSee('rahasia-gowa');

        $this->actingAs($this->owner)->post(route('admin.notifications.test', 'whatsapp'), ['to' => '0812-1111-2222'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://wa.gowa.test/send/message'
            && $r->header('Authorization')[0] === 'Basic ' . base64_encode('admin:rahasia-gowa')
            && $r->header('X-Device-Id')[0] === 'hp-kantor'
            && $r['phone'] === '6281211112222@s.whatsapp.net' && str_contains($r['message'], ''));
        $this->assertSame('sent', NotificationLog::latest('id')->value('status'));

        // Gagal: pesan error server ditampilkan
        $this->actingAs($this->owner)->post(route('admin.notifications.test', 'whatsapp'), ['to' => '0812-1111-2222'])->assertSessionHas('error');
        $this->assertStringContainsString('you are not loggin', (string) NotificationLog::latest('id')->value('error'));
    }

    public function test_whatsapp_messages_are_spaced_by_configured_delay(): void
    {
        $this->fonnte();
        $this->actingAs($this->owner)->put(route('admin.notifications.events'), ['wa_delay_min' => 20, 'wa_delay_max' => 5])
            ->assertSessionHasErrors('wa_delay_max');
        $this->actingAs($this->owner)->put(route('admin.notifications.events'), [
            'events' => ['invoice_created' => ['whatsapp' => 1]], 'wa_delay_min' => 20, 'wa_delay_max' => 20,
        ])->assertSessionHas('success');
        $this->business->refresh();
        $this->assertSame([20, 20], Notifier::for($this->business)->waDelay());
        $this->actingAs($this->owner)->get(route('admin.notifications.index'))->assertSee('Jeda antar pesan WhatsApp');

        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Carbon::setTestNow('2026-12-04 08:00:00');
        foreach (['0811000001', '0811000002', '0811000003'] as $i => $phone) {
            (new InvoiceGenerator($this->business))->createFor($this->customer(['name' => "P{$i}", 'phone' => $phone]), now());
        }

        $delays = collect(\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendNotification::class))
            ->map(fn ($job) => $job->delay ? now()->diffInSeconds($job->delay) : 0)->values()->all();
        $this->assertSame([0, 20, 40], array_map('intval', $delays));

        // Usaha lain punya antrean sendiri: tidak ikut menunggu
        $otherOwner = User::factory()->create();
        $other = Business::registerFor($otherOwner, 'Net Lain');
        $other->forceFill(['notification_channels' => ['whatsapp' => ['provider' => 'fonnte', 'token' => 't']]])->save();
        $c = new Customer(['name' => 'X', 'type' => 'pppoe', 'package_fee' => 1, 'status' => 'active', 'phone' => '0811000009']);
        $c->business_id = $other->id;
        $c->save();
        (new InvoiceGenerator($other))->createFor($c, now());
        $this->assertNull(collect(\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendNotification::class))->last()->delay);
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_go_whatsapp_without_auth_is_allowed(): void
    {
        $this->business->forceFill(['allow_private_network' => true])->save(); // gateway di LAN
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), [
            'provider' => 'gowa', 'url' => 'http://10.0.0.9:3000',
        ])->assertSessionHas('success');
        $this->assertTrue((new \App\Services\Notify\Channels($this->business->fresh()))->ready('whatsapp'));
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), ['provider' => 'gowa'])->assertSessionHasErrors('url');
    }

    public function test_telegram_bot_setup_and_customer_links_via_start(): void
    {
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'telegram'), ['token' => '123:ABC'])
            ->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/bot123:ABC/setWebhook')
            && $r['url'] === route('telegram.webhook', $this->business));

        $this->business->refresh();
        $secret = $this->business->notification_channels['telegram']['secret'];
        $customer = $this->customer();
        $param = Notifier::for($this->business)->telegramStartParam('c', $customer->id);

        // Secret salah ditolak
        $this->postJson(route('telegram.webhook', $this->business), ['message' => ['chat' => ['id' => 555], 'text' => "/start {$param}"]])
            ->assertForbidden();

        // Kode dipalsukan tidak menghubungkan
        $this->postJson(route('telegram.webhook', $this->business), ['message' => ['chat' => ['id' => 555], 'text' => '/start c' . $customer->id . '_0000000000000000']],
            ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();
        $this->assertNull($customer->fresh()->telegram_chat_id);

        $this->postJson(route('telegram.webhook', $this->business), ['message' => ['chat' => ['id' => 555], 'text' => "/start {$param}"]],
            ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();
        $this->assertSame('555', $customer->fresh()->telegram_chat_id);

        // Halaman pelanggan menampilkan status, tagihan dikirim ke Telegram
        $this->actingAs($this->owner)->get(route('customers.show', $customer))->assertSee('Terhubung');
        (new InvoiceGenerator($this->business))->createFor($customer->fresh(), now());
        $this->assertSame(1, NotificationLog::where('channel', 'telegram')->where('recipient', '555')->where('status', 'sent')->count());

        // Pegawai menghubungkan dari Profil
        $staffParam = Notifier::for($this->business)->telegramStartParam('u', $this->owner->id);
        $this->actingAs($this->owner)->get(route('profile.edit'))->assertSee('Hubungkan Telegram');
        $this->postJson(route('telegram.webhook', $this->business), ['message' => ['chat' => ['id' => 777], 'text' => "/start {$staffParam}"]],
            ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();
        $this->assertSame('777', DB::table('business_user')->where('business_id', $this->business->id)->where('user_id', $this->owner->id)->value('telegram_chat_id'));
    }

    public function test_daily_reminders_are_sent_once_per_offset(): void
    {
        $this->fonnte();
        $collector = $this->member('kolektor', ['phone' => '085799998888']);
        $customer = $this->customer(['due_date' => now('Asia/Jakarta')->addDays(3)->toDateString(), 'collector_id' => $collector->id]);
        (new InvoiceGenerator($this->business))->createFor($customer, now());

        $this->artisan('notifications:daily')->assertSuccessful();
        $this->artisan('notifications:daily')->assertSuccessful(); // dijalankan ulang: tidak dobel

        $reminders = NotificationLog::where('event', 'due_reminder')->get();
        $this->assertCount(1, $reminders);
        $this->assertStringContainsString('dalam 3 hari', $reminders->first()->message);

        $daily = NotificationLog::where('event', 'staff_collector_daily')->get();
        $this->assertCount(1, $daily);
        $this->assertSame('085799998888', $daily->first()->recipient);
        $this->assertStringContainsString('Budi — Rp 150.000', $daily->first()->message);
    }

    public function test_subscription_expiry_reminder_goes_to_owner_only(): void
    {
        $this->fonnte();
        $this->member('admin', ['phone' => '081300001111']);
        $this->business->forceFill(['trial_ends_at' => now('Asia/Jakarta')->addDays(7)->toDateString()])->save();

        $this->artisan('notifications:daily')->assertSuccessful();

        $logs = NotificationLog::where('event', 'staff_subscription')->get();
        $this->assertCount(1, $logs);
        $this->assertSame('0812-1111-2222', $logs->first()->recipient);
    }

    public function test_admin_manages_events_but_not_credentials_and_secrets_never_reach_page(): void
    {
        $this->fonnte();
        $admin = $this->member('admin');
        $admin->switchBusiness($this->business);

        $this->actingAs($admin)->get(route('admin.notifications.index'))->assertOk()
            ->assertSee('Kapan dikirim')->assertDontSee('tok-123')->assertDontSee('Simpan WhatsApp');
        $this->actingAs($admin)->put(route('admin.notifications.channel', 'whatsapp'), ['provider' => 'fonnte', 'token' => 'curian'])->assertForbidden();
        $this->actingAs($admin)->put(route('admin.notifications.events'), ['events' => []])->assertSessionHas('success');

        $this->actingAs($this->owner)->get(route('admin.notifications.index'))->assertOk()
            ->assertSee('Simpan WhatsApp')->assertDontSee('tok-123');

        // Token tersimpan terenkripsi, dan mengosongkan kolom token tidak menghapusnya
        $this->assertStringNotContainsString('tok-123', (string) DB::table('businesses')->where('id', $this->business->id)->value('notification_channels'));
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), ['provider' => 'fonnte', 'token' => ''])->assertSessionHas('success');
        $this->assertSame('tok-123', $this->business->fresh()->notification_channels['whatsapp']['token']);
    }

    public function test_staff_can_save_whatsapp_number_in_profile(): void
    {
        $this->actingAs($this->owner)->patch(route('profile.update'), ['name' => $this->owner->name, 'email' => $this->owner->email, 'phone' => '0857 1234 5678'])
            ->assertSessionHasNoErrors();
        $this->assertSame('0857 1234 5678', $this->owner->fresh()->phone);
        $this->assertSame('6285712345678', \App\Services\Notify\Channels::normalizePhone('0857 1234 5678'));
        $this->assertSame('6285712345678', \App\Services\Notify\Channels::normalizePhone('+62 857-1234-5678'));
        $this->assertNull(\App\Services\Notify\Channels::normalizePhone('123'));
    }
}
