<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Services\Mixradius\VoucherUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VoucherCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $collector;
    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-07 12:00:00', 'Asia/Jakarta'));
        $this->business = Business::registerFor(User::factory()->create(), 'RTRW Net');
        $this->business->update(['mixradius_enabled' => true, 'mixradius_base_url' => 'https://panel.test', 'mixradius_api_key' => 'mk', 'mixradius_api_secret' => 'sk']);
        $this->collector = User::factory()->create();
        $this->collector->businesses()->attach($this->business->id, ['role' => 'kolektor']);
        $this->collector->forceFill(['current_business_id' => $this->business->id])->save();
        Http::preventStrayRequests();
    }

    private function voucher(array $attrs = []): array
    {
        return $attrs + [
            'code' => 'VCAAA111', 'password' => 'rahasia-voucher', 'status' => 'active',
            'product' => ['name' => 'Hotspot 3 Jam', 'price' => 5000, 'limit_type' => 'time', 'time_limit' => 180, 'time_unit' => 'minute', 'bandwidth_name' => '5M/5M'],
            'validity' => 1, 'validity_unit' => 'DAY', 'first_login_at' => '2026-12-07 10:00:00', 'expires_at' => '2026-12-08 10:00:00',
            'usage' => ['total_sessions' => 2, 'total_time' => 5400, 'is_online' => true], 'entity' => ['name' => 'Outlet A'],
        ];
    }

    private function ok(array $data)
    {
        return Http::response(['success' => true, 'data' => $data]);
    }

    private function check(string $code)
    {
        return $this->actingAs($this->collector)->get(route('mobile.vouchers.check', ['code' => $code]))->assertOk();
    }

    public function test_collector_sees_usage_remaining_time_and_sessions(): void
    {
        Http::fake([
            'panel.test/api/v1/vouchers/VCAAA111' => $this->ok($this->voucher([
                'limits' => ['time_seconds' => 10800, 'quota_bytes' => 1073741824], 'sale' => ['buyer_name' => 'Pembeli Rahasia'],
                'usage' => ['total_sessions' => 2, 'total_time' => 5400, 'total_download' => 419430400, 'total_upload' => 104857600, 'is_online' => true],
            ])),
            'panel.test/api/v1/radius/sessions/VCAAA111' => $this->ok(['sessions' => [
                ['started_at' => '2026-12-07 11:30:00', 'stopped_at' => null, 'duration' => 1800, 'download' => 52428800, 'upload' => 1048576, 'framed_ip' => '10.5.0.7', 'mac' => 'AA:BB:CC', 'is_active' => true],
                ['started_at' => '2026-12-07 10:00:00', 'stopped_at' => '2026-12-07 11:00:00', 'duration' => 3600, 'download' => 0, 'upload' => 0, 'mac' => 'AA:BB:CC', 'is_active' => false],
            ], 'count' => 2]),
        ]);

        $this->actingAs($this->collector)->get(route('mobile.vouchers.check'))->assertOk()->assertSee('Ketik kode voucher');
        Http::assertNothingSent();

        $this->check(' VCAAA111 ')
            ->assertSee('1 jam 30 menit')->assertSee('dari 3 jam')->assertSee('width: 50%', false)
            ->assertSee('08 Des 2026 10:00')->assertSee('2 kali login')->assertSee('Sedang online')
            ->assertSee('500,0 MB')->assertSee('524,0 MB')      // data terpakai & sisa kuota 1 GB
            ->assertSee('– sekarang', false)->assertSee('– 11:00', false)->assertSee('10.5.0.7')
            ->assertDontSee('rahasia-voucher')->assertDontSee('Pembeli Rahasia')->assertDontSee('ixradius');
    }

    public function test_remaining_time_is_whichever_runs_out_first(): void
    {
        $v = $this->voucher(['limits' => ['time_seconds' => 259200], 'expires_at' => '2026-12-07 14:00:00']);
        $this->assertSame(7200, VoucherUsage::summarize($v)['left']);                                  // masa berlaku 2 jam lagi
        $this->assertSame(5400, VoucherUsage::summarize($this->voucher())['left']);                    // jam pakai habis duluan (dari paket)
        $this->assertSame(0, VoucherUsage::summarize(['status' => 'disabled'] + $v)['left']);
        $this->assertNull(VoucherUsage::summarize(['expires_at' => null, 'limits' => ['time_seconds' => null]] + $v)['left']);
    }

    public function test_unused_and_expired_vouchers(): void
    {
        Http::fake([
            'panel.test/api/v1/vouchers/BARU' => $this->ok($this->voucher(['code' => 'BARU', 'status' => 'unused', 'first_login_at' => null, 'expires_at' => null, 'usage' => null])),
            'panel.test/api/v1/vouchers/LAMA' => $this->ok($this->voucher(['code' => 'LAMA', 'status' => 'expired', 'expires_at' => '2026-12-06 10:00:00', 'usage' => ['total_sessions' => 5, 'total_time' => 93780]])),
            'panel.test/api/v1/radius/sessions/LAMA' => $this->ok(['sessions' => []]),
        ]);

        $this->check('BARU')->assertSee('3 jam')->assertSee('Berlaku 1 hari sejak login pertama')->assertSee('Belum pernah login')->assertSee('Belum ada sesi');
        $this->check('LAMA')->assertSee('Habis')->assertSee('1 hari 2 jam 3 menit');
    }

    public function test_errors_are_shown_on_the_page(): void
    {
        Http::fake([
            'panel.test/api/v1/vouchers/SALAH1' => Http::response(['message' => 'Not found'], 404),
            'panel.test/api/v1/vouchers/VCAAA111' => $this->ok($this->voucher()),
            'panel.test/api/v1/radius/sessions/*' => Http::response(['message' => 'Forbidden'], 403),
        ]);

        $this->check('SALAH1')->assertSee('tidak ditemukan');
        $this->check('../customers')->assertSee('hanya berisi huruf dan angka');
        // Tanpa izin data sesi, pemakaian voucher tetap tampil
        $this->check('VCAAA111')->assertSee('1 jam 30 menit')->assertSee('Riwayat sesi belum bisa dimuat');
    }

    private function buyer(string $url, ?string $code = null)
    {
        return $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Chrome/126')->get($url . ($code ? '?code=' . urlencode($code) : ''));
    }

    public function test_buyer_checks_voucher_without_login(): void
    {
        Http::fake([
            'panel.test/api/v1/vouchers/VCAAA111' => $this->ok($this->voucher(['mac_binding' => true, 'mac_address' => 'DE:AD:BE', 'sale' => ['buyer_name' => 'Pembeli Rahasia']])),
            'panel.test/api/v1/radius/sessions/VCAAA111' => $this->ok(['sessions' => [
                ['started_at' => '2026-12-07 11:30:00', 'duration' => 1800, 'download' => 52428800, 'upload' => 0, 'framed_ip' => '10.5.0.7', 'mac' => 'DE:AD:BE', 'is_active' => true],
            ]]),
        ]);
        $url = $this->business->voucherCheckUrl();

        $this->buyer($url)->assertOk()->assertSee('RTRW Net')->assertSee('Cek Voucher WiFi');
        Http::assertNothingSent();

        $this->buyer($url, 'VCAAA111')->assertOk()->assertSee('1 jam 30 menit')->assertSee('Riwayat sesi')->assertSee('50,0 MB')
            ->assertDontSee('DE:AD:BE')->assertDontSee('10.5.0.7')->assertDontSee('Outlet A')
            ->assertDontSee('rahasia-voucher')->assertDontSee('Pembeli Rahasia')->assertDontSee('ixradius');
        $this->buyer($url, 'VCAAA111')->assertSee('1 jam 30 menit');
        Http::assertSentCount(2); // kedua kali dari cache

        // Kunci usaha salah / server belum terhubung
        $this->buyer('/voucher')->assertNotFound();
        $this->buyer('/voucher/' . $this->business->id . '-00000000')->assertNotFound();
        $this->business->update(['mixradius_enabled' => false]);
        $this->buyer($url)->assertNotFound();
    }

    public function test_buyer_page_works_on_own_domain_without_key(): void
    {
        $this->business->forceFill(['custom_domain' => 'tagihan.rtrw.test', 'domain_status' => 'active', 'trial_ends_at' => null, 'subscription_ends_at' => null])->save();
        $this->assertSame('https://tagihan.rtrw.test/voucher', $this->business->fresh()->voucherCheckUrl());
        $this->buyer('https://tagihan.rtrw.test/voucher')->assertOk()->assertSee('RTRW Net');
        $this->buyer('https://tagihan.rtrw.test/portal')->assertOk()->assertSee('Cek sisa voucher');
    }

    public function test_guessing_codes_is_blocked_per_ip_and_per_business(): void
    {
        Http::fake(['panel.test/*' => Http::response(['message' => 'Not found'], 404)]);
        $url = $this->business->voucherCheckUrl();

        for ($i = 0; $i < 8; $i++) {
            $this->buyer($url, "SALAH{$i}")->assertSee('tidak ditemukan');
        }
        $this->buyer($url, 'SALAH9')->assertSee('Terlalu banyak kode salah');
        Http::assertSentCount(8);

        // Ganti-ganti IP tetap kena batas permintaan & batas gagal per usaha
        for ($i = 0; $i < 4; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])->buyer($url, "LAIN{$i}")->assertSee('tidak ditemukan');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->buyer($url, 'LAIN50')->assertSee('Sedang ramai');
        \Illuminate\Support\Facades\RateLimiter::increment("voucher-fail:{$this->business->id}", 3600, 60);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.51'])->buyer($url, 'LAIN51')->assertSee('dibatasi sementara');
        Http::assertSentCount(12);
    }

    public function test_print_vouchers_from_server_with_qr(): void
    {
        $item = fn ($code, $batch, $source = 'manual') => ['code' => $code, 'batch_code' => $batch, 'status' => 'unused', 'source' => $source, 'product_name' => '1 Hari', 'selling_price' => 3000];
        Http::fake([
            'panel.test/api/v1/vouchers/*' => fn ($r) => $this->ok(['code' => $c = basename($r->url()), 'status' => 'unused', 'password' => str_starts_with($c, 'UP') ? "pw-{$c}" : $c, 'selling_price' => 3000, 'product' => ['name' => '1 Hari']]),
            'panel.test/api/v1/vouchers?*' => $this->ok(['items' => [$item('KODE1', 'B1'), $item('KODE2', 'B1'), $item('UP1', 'B2'), $item('UP2', 'B2'), $item('TERJUAL', 'ON', 'online')], 'total_pages' => 2]),
        ]);
        $owner = $this->business->owner;
        $url = $this->business->voucherCheckUrl();

        $this->actingAs($owner)->get(route('network.vouchers.print', ['batch_code' => 'B1']))->assertOk()
            ->assertSee('data-qr="' . $url . '?code=KODE1"', false)->assertSee('KODE2')
            ->assertSee('Password: pw-UP1')->assertSee('Password: pw-UP2')->assertDontSee('Password: KODE')
            ->assertDontSee('TERJUAL')->assertSee('1 voucher hasil penjualan online dilewati')->assertSee('Berikutnya');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'status=unused') && str_contains($r->url(), 'batch_code=B1'));
        Http::assertSentCount(4); // daftar + 1 contoh batch B1 + 2 password batch B2

        $this->actingAs($owner)->get(route('network.vouchers.print', ['code' => 'UP9']))->assertOk()->assertSee('Password: pw-UP9')->assertSee('?code=UP9');
        $this->actingAs($this->collector)->get(route('network.vouchers.print'))->assertRedirect(route('mobile.home'));
    }

    public function test_integration_page_explains_walled_garden(): void
    {
        $owner = $this->business->owner;
        config(['app.url' => 'https://netbill.example']);
        $this->actingAs($owner)->get(route('admin.mixradius.edit'))->assertOk()->assertSee('Cek Voucher Publik')
            ->assertSee('/ip hotspot walled-garden ip add action=accept protocol=tcp dst-port=443 dst-host=netbill.example')
            ->assertSee($this->business->voucherCheckUrl());
    }
}
