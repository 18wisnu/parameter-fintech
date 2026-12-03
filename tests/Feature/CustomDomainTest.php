<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\User;
use App\Services\CustomDomain\DomainManager;
use App\Services\CustomDomain\NpmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomDomainTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Chrome/126 Mobile Safari/537.36');
        config(['app.url' => 'http://localhost', 'netbill.custom_domain' => [
            'target_ip' => '203.0.113.10', 'cname' => 'app.netbill.test', 'npm_url' => 'http://npm.test:81',
            'npm_email' => 'admin@npm.test', 'npm_password' => 'pw', 'forward_host' => '10.0.0.5', 'forward_port' => 8091,
            'letsencrypt_email' => 'ssl@netbill.test',
        ]]);

        // DNS palsu
        $this->app->bind(DomainManager::class, fn ($app) => new class($app->make(NpmClient::class), $this) extends DomainManager {
            public function __construct(NpmClient $npm, private $test) { parent::__construct($npm); }
            protected function resolve(string $host): array { return $this->test->dnsFor($host); }
        });

        Http::preventStrayRequests();
        Http::fake([
            'npm.test:81/api/tokens' => Http::response(['token' => 'jwt', 'expires' => 'x']),
            'npm.test:81/api/nginx/proxy-hosts' => Http::response(['id' => 41, 'certificate_id' => 77]),
            'npm.test:81/api/nginx/proxy-hosts/*' => Http::response(true),
            'npm.test:81/api/nginx/certificates/*' => Http::response(true),
        ]);

        $this->owner = User::factory()->create();
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
    }

    public function dnsFor(string $host): array
    {
        return $this->dns[$host] ?? [];
    }

    private function giveDomainPlan(bool $allow = true): void
    {
        $plan = Plan::create(['name' => 'Pro', 'price' => 100000, 'is_active' => true, 'allow_custom_domain' => $allow]);
        $this->business->forceFill(['plan_id' => $plan->id, 'subscription_ends_at' => now()->addMonth()])->save();
    }

    public function test_plan_without_feature_cannot_add_domain(): void
    {
        $this->giveDomainPlan(false);
        $this->actingAs($this->owner)->get(route('admin.domain.index'))->assertOk()->assertSee('belum termasuk domain sendiri');
        $this->actingAs($this->owner)->post(route('admin.domain.store'), ['domain' => 'tagihan.contoh.com'])->assertForbidden();
    }

    public function test_domain_is_validated_dns_checked_and_provisioned_in_npm(): void
    {
        $this->giveDomainPlan();

        $this->actingAs($this->owner)->post(route('admin.domain.store'), ['domain' => 'bukan domain'])->assertSessionHasErrors('domain');
        $this->actingAs($this->owner)->post(route('admin.domain.store'), ['domain' => 'https://Tagihan.Contoh.com/portal'])->assertSessionHas('success');
        $this->assertSame(['tagihan.contoh.com', 'pending'], [$this->business->fresh()->custom_domain, $this->business->fresh()->domain_status]);

        // DNS belum mengarah
        $this->actingAs($this->owner)->post(route('admin.domain.check'))->assertSessionHas('error');
        Http::assertNothingSent();

        // CNAME ke domain utama → pasang di NPM
        $this->dns = ['tagihan.contoh.com' => ['203.0.113.10']];
        $this->actingAs($this->owner)->post(route('admin.domain.check'))->assertSessionHas('success');

        $b = $this->business->fresh();
        $this->assertSame(['active', 41, 77], [$b->domain_status, $b->domain_npm_host_id, $b->domain_npm_cert_id]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://npm.test:81/api/nginx/proxy-hosts' && $r->method() === 'POST'
            && $r['domain_names'] === ['tagihan.contoh.com'] && $r['forward_host'] === '10.0.0.5' && $r['forward_port'] === 8091
            && $r['certificate_id'] === 'new' && $r['meta']['letsencrypt_agree'] === true && $r->header('Authorization')[0] === 'Bearer jwt');

        // Domain lain tidak boleh memakai domain yang sama
        $other = User::factory()->create();
        $ob = Business::registerFor($other, 'Net Lain');
        $ob->forceFill(['plan_id' => $b->plan_id, 'subscription_ends_at' => now()->addMonth()])->save();
        $this->actingAs($other->fresh())->post(route('admin.domain.store'), ['domain' => 'tagihan.contoh.com'])->assertSessionHasErrors('domain');
    }

    public function test_custom_domain_serves_only_that_business_portal(): void
    {
        $this->giveDomainPlan();
        $this->business->forceFill(['custom_domain' => 'tagihan.contoh.com', 'domain_status' => 'active'])->save();

        $mine = new Customer(['name' => 'Budi', 'type' => 'pppoe', 'status' => 'active', 'phone' => '081233334444']);
        $mine->business_id = $this->business->id;
        $mine->save();
        $other = new Customer(['name' => 'Siti', 'type' => 'pppoe', 'status' => 'active', 'phone' => '081255556666']);
        $other->business_id = Business::registerFor(User::factory()->create(), 'Net Lain')->id;
        $other->save();

        // Tautan di pesan memakai domain usaha
        $this->assertStringStartsWith('https://tagihan.contoh.com/p/', $mine->fresh()->portalUrl());

        $this->get('http://tagihan.contoh.com/')->assertRedirect('http://tagihan.contoh.com/portal');
        $this->get('http://tagihan.contoh.com/portal')->assertOk()->assertSee('RTRW Net');
        $this->get('http://tagihan.contoh.com/login')->assertRedirect('http://localhost/login');

        // Pelanggan usaha lain tidak bisa masuk lewat domain ini
        $this->get('http://tagihan.contoh.com/p/' . $other->portalToken())->assertSessionHas('error');
        $this->get('http://tagihan.contoh.com/p/' . $mine->portalToken())->assertRedirect();
        $this->get('http://tagihan.contoh.com/portal')->assertSee('Budi');

        // Paket habis → domain berhenti melayani
        $this->business->forceFill(['subscription_ends_at' => now()->subDays(3)])->save();
        $this->get('http://tagihan.contoh.com/portal')->assertNotFound();
    }

    public function test_removing_domain_deletes_npm_host_and_certificate(): void
    {
        $this->giveDomainPlan();
        $this->business->forceFill(['custom_domain' => 'tagihan.contoh.com', 'domain_status' => 'active', 'domain_npm_host_id' => 41, 'domain_npm_cert_id' => 77])->save();

        $this->actingAs($this->owner)->delete(route('admin.domain.destroy'))->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/nginx/proxy-hosts/41'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/nginx/certificates/77'));
        $this->assertNull($this->business->fresh()->custom_domain);
    }

    public function test_only_owner_can_manage_domain(): void
    {
        $this->giveDomainPlan();
        $admin = User::factory()->create();
        $this->business->users()->attach($admin->id, ['role' => 'admin']);
        $admin->forceFill(['current_business_id' => $this->business->id])->save();

        $this->actingAs($admin)->get(route('admin.domain.index'))->assertForbidden();
    }
}
