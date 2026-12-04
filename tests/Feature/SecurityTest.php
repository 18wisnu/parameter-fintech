<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Notify\Channels;
use App\Support\NetworkGuard;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
        Http::preventStrayRequests();
    }

    public function test_system_update_page_is_gone(): void
    {
        $this->actingAs($this->owner)->get('/system')->assertNotFound();
        $this->actingAs($this->owner)->post('/system/update')->assertNotFound();
    }

    public function test_reset_password_link_ignores_forged_host_headers(): void
    {
        Notification::fake();
        config(['app.url' => 'https://netbill.example']);

        $this->withHeaders(['X-Forwarded-Host' => 'attacker.example'])
            ->get('/forgot-password')->assertDontSee('attacker.example');
        $this->withHeaders(['X-Forwarded-Host' => 'attacker.example', 'Host' => 'evil.example'])
            ->post('/forgot-password', ['email' => $this->owner->email])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->owner, ResetPassword::class, function (ResetPassword $n) {
            $url = $n->toMail($this->owner)->actionUrl;

            return parse_url($url, PHP_URL_HOST) === 'netbill.example' && str_contains($url, '/reset-password/')
                && !str_contains($url, 'attacker') && !str_contains($url, 'evil');
        });
    }

    public function test_security_headers_are_sent(): void
    {
        $res = $this->get('/login');
        $res->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('X-Powered-By');
    }

    public function test_admin_cannot_change_owner_or_superadmin_account(): void
    {
        $admin = User::factory()->create();
        $admin->businesses()->attach($this->business->id, ['role' => 'admin']);
        $admin->forceFill(['current_business_id' => $this->business->id])->save();
        $oldHash = $this->owner->password;

        $this->actingAs($admin)->put(route('admin.users.update', $this->owner), [
            'name' => 'Diambil', 'email' => 'admin-baru@test.com', 'password' => 'rahasia123',
        ])->assertSessionHas('success');
        $owner = $this->owner->fresh();
        $this->assertNotSame('Diambil', $owner->name);
        $this->assertNotSame('admin-baru@test.com', $owner->email);
        $this->assertSame($oldHash, $owner->password);

        // Superadmin yang tergabung sebagai pegawai juga terlindungi
        $super = User::factory()->create(['name' => 'Super']);
        $super->forceFill(['is_superadmin' => true])->save();
        $super->businesses()->attach($this->business->id, ['role' => 'teknisi']);
        $this->actingAs($admin)->put(route('admin.users.update', $super), [
            'name' => 'X', 'email' => 'x@test.com', 'role' => 'teknisi', 'password' => 'rahasia123',
        ]);
        $this->assertSame('Super', $super->fresh()->name);

        // Pegawai biasa tetap bisa diubah admin; pemilik bisa mengubah akunnya sendiri
        $tech = User::factory()->create();
        $tech->businesses()->attach($this->business->id, ['role' => 'teknisi']);
        $this->actingAs($admin)->put(route('admin.users.update', $tech), ['name' => 'Teknisi Baru', 'email' => $tech->email, 'role' => 'teknisi']);
        $this->assertSame('Teknisi Baru', $tech->fresh()->name);
        $this->actingAs($this->owner)->put(route('admin.users.update', $this->owner), ['name' => 'Pemilik', 'email' => $this->owner->email]);
        $this->assertSame('Pemilik', $this->owner->fresh()->name);
    }

    public function test_network_guard_classifies_addresses(): void
    {
        foreach (['127.0.0.1', '169.254.169.254', '0.0.0.0', '::1', 'fe80::1', '::ffff:127.0.0.1'] as $ip) {
            $this->assertSame('blocked', NetworkGuard::classify($ip), $ip);
        }
        foreach (['10.0.0.9', '172.17.0.1', '192.168.1.5', '100.64.1.1', 'fd00::1', '::ffff:192.168.1.1'] as $ip) {
            $this->assertSame('private', NetworkGuard::classify($ip), $ip);
        }
        $this->assertSame('public', NetworkGuard::classify('8.8.8.8'));

        // Nama host yang mengarah ke IP lokal juga ditolak; IP dikunci untuk host publik
        NetworkGuard::$resolver = fn ($h) => $h === 'internal.test' ? ['192.168.1.10'] : ['93.184.216.34'];
        $this->assertTrue(NetworkGuard::isPrivate('http://internal.test:3000'));
        $this->assertSame(['curl' => [CURLOPT_RESOLVE => ['wa.test:443:93.184.216.34']]], NetworkGuard::httpOptions('https://wa.test', false));
    }

    public function test_gateway_on_local_network_needs_permission(): void
    {
        $put = fn (array $d) => $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'whatsapp'), $d);

        $put(['provider' => 'gowa', 'url' => 'http://192.168.1.20:3000'])->assertSessionHasErrors('url');
        $put(['provider' => 'mpwa', 'url' => 'http://localhost:8000', 'token' => 'k', 'sender' => '08123456789'])->assertSessionHasErrors('url');
        $this->actingAs($this->owner)->put(route('admin.notifications.channel', 'email'), [
            'host' => '127.0.0.1', 'port' => 25, 'from_address' => 'a@b.test',
        ])->assertSessionHasErrors('host');
        $this->actingAs($this->owner)->put(route('admin.mixradius.update'), [
            'mixradius_enabled' => 1, 'mixradius_base_url' => 'http://169.254.169.254',
        ])->assertSessionHasErrors('mixradius_base_url');
        $this->assertNull($this->business->fresh()->mixradius_base_url);

        // Diizinkan superadmin → IP lokal boleh, tapi loopback tetap tidak
        $this->business->forceFill(['allow_private_network' => true])->save();
        $put(['provider' => 'gowa', 'url' => 'http://192.168.1.20:3000'])->assertSessionHas('success');
        $put(['provider' => 'gowa', 'url' => 'http://127.0.0.1:3000'])->assertSessionHasErrors('url');
    }

    public function test_sending_to_local_gateway_is_blocked_when_permission_revoked(): void
    {
        Http::fake(['10.0.0.9:3000/*' => Http::response(['code' => 'SUCCESS'])]);
        $this->business->forceFill(['notification_channels' => ['whatsapp' => ['provider' => 'gowa', 'url' => 'http://10.0.0.9:3000']]])->save();

        try {
            (new Channels($this->business->fresh()))->send('whatsapp', '081234567890', 'Halo');
            $this->fail('Harus ditolak');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('jaringan lokal', $e->getMessage());
        }
        Http::assertNothingSent();

        $this->business->forceFill(['allow_private_network' => true])->save();
        (new Channels($this->business->fresh()))->send('whatsapp', '081234567890', 'Halo');
        Http::assertSentCount(1);
    }

    public function test_only_superadmin_can_allow_local_network(): void
    {
        $this->actingAs($this->owner)->put(route('platform.tenants.update', $this->business), ['allow_private_network' => 1])->assertNotFound();
        $this->assertFalse($this->business->fresh()->allowsPrivateNetwork());

        $super = User::factory()->create();
        $super->forceFill(['is_superadmin' => true])->save();
        $this->actingAs($super)->put(route('platform.tenants.update', $this->business), ['allow_private_network' => 1])->assertSessionHas('success');
        $this->assertTrue($this->business->fresh()->allowsPrivateNetwork());
    }
}
