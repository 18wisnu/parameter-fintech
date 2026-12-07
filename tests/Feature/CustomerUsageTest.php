<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\User;
use App\Services\Mixradius\CustomerUsage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerUsageTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/126');
        $this->travelTo(Carbon::parse('2026-12-07 12:00:00', 'Asia/Jakarta'));
        Http::preventStrayRequests();
    }

    public function test_sessions_are_split_over_days_and_months(): void
    {
        $u = CustomerUsage::summarize([
            ['started_at' => '2026-12-07 10:00:00', 'stopped_at' => null, 'duration' => 3600, 'download' => self::GB, 'upload' => 0, 'is_active' => true],
            // 4 hari, separuh di November
            ['started_at' => '2026-11-29 00:00:00', 'stopped_at' => '2026-12-03 00:00:00', 'duration' => 345600, 'download' => 8 * self::GB, 'upload' => 4 * self::GB],
            ['started_at' => '2026-11-10 08:00:00', 'stopped_at' => '2026-11-10 08:00:00', 'duration' => 0, 'download' => 100, 'upload' => 0],
        ]);

        $this->assertEqualsWithDelta(7 * self::GB, $u['this_month']['total'], 5);
        $this->assertNull($u['this_month']['since']);
        $this->assertEqualsWithDelta(6 * self::GB + 100, $u['last_month']['total'], 5);
        $this->assertSame('2026-11-10', $u['last_month']['since']->toDateString());
        $this->assertCount(30, $u['days']);
        $days = collect($u['days'])->keyBy(fn ($d) => $d['date']->toDateString());
        $this->assertEqualsWithDelta(3 * self::GB, $days['2026-12-02']['total'], 5);
        $this->assertEquals(0, $days['2026-12-03']['total']);
        $this->assertEqualsWithDelta(self::GB, $days['2026-12-07']['total'], 5);

        $new = CustomerUsage::summarize([['started_at' => '2026-12-06 10:00:00', 'stopped_at' => '2026-12-06 11:00:00', 'duration' => 3600, 'download' => 5, 'upload' => 0]]);
        $this->assertNull($new['last_month']);
        $this->assertNull(CustomerUsage::summarize([])['this_month']);
    }

    public function test_term_follows_due_date_and_server_policy(): void
    {
        $t = CustomerUsage::term('2027-01-08', ['expiry_policy' => 'suspend', 'last_renewed_at' => '2026-12-07 05:33:20']);
        $this->assertSame(['Sisa 32 hari', 'Diperpanjang 07 Des 2026'], $t['Masa aktif']);
        $this->assertSame('08 Jan 2027', $t['Jatuh tempo'][0]);
        $this->assertSame('Tidak ada', $t['Masa tenggang'][0]);
        $this->assertSame('Habis 29 hari lalu', CustomerUsage::term('2026-11-08')['Masa aktif'][0]);
        $this->assertSame('Habis hari ini', CustomerUsage::term('2026-12-07')['Masa aktif'][0]);
        $t = CustomerUsage::term(null, ['expiry_policy' => 'keep_connected']);
        $this->assertSame(['Tanpa batas', 'Tanpa isolir'], [$t['Masa aktif'][0], $t['Masa tenggang'][0]]);
    }

    public function test_customer_page_loads_usage_from_server_for_own_business_only(): void
    {
        $owner = User::factory()->create();
        $business = Business::registerFor($owner, 'RTRW Net');
        $owner->refresh();
        $business->update(['mixradius_enabled' => true, 'mixradius_base_url' => 'https://panel.test', 'mixradius_api_key' => 'k', 'mixradius_api_secret' => 's']);
        $c = new Customer(['name' => 'Budi', 'type' => 'pppoe', 'package_fee' => 200000, 'status' => 'active', 'mixradius_id' => '32', 'mixradius_service_id' => '32', 'mixradius_username' => 'budi@net']);
        $c->business_id = $business->id;
        $c->save();

        Http::fake([
            'panel.test/api/v1/customers/32' => Http::response(['success' => true, 'data' => ['id' => 32, 'services' => [
                ['service_id' => 32, 'username' => 'budi@net', 'service_type' => 'ppp', 'status' => 'active', 'is_online' => true, 'expiry_date' => '2027-01-08', 'expiry_policy' => 'suspend', 'product_name' => 'Bulanan-20Mbps', 'bandwidth_name' => '20Mbps', 'price' => 200000, 'billing_type' => 'prepaid', 'billing_cycle' => 'monthly', 'last_renewed_at' => '2026-12-07 05:33:20'],
            ]]]),
            'panel.test/api/v1/radius/sessions/budi%40net*' => Http::response(['success' => true, 'data' => ['sessions' => collect(range(0, 32))->map(fn ($i) => [
                'started_at' => now('Asia/Jakarta')->startOfDay()->subDays($i)->toDateTimeString(), 'stopped_at' => now('Asia/Jakarta')->startOfDay()->subDays($i)->addHours(9)->toDateTimeString(),
                'duration' => 32400, 'download' => (3 + ($i * 7) % 11) * self::GB, 'upload' => self::GB,
            ])->all()]]),
        ]);

        $this->actingAs($owner)->get(route('customers.show', $c))->assertOk()
            ->assertSeeInOrder(['Masa aktif', 'Sisa 32 hari', 'Jatuh tempo', '08 Jan 2027', 'Masa tenggang', 'Kolektor:']);
        $this->get(route('customers.usage', $c))->assertOk()->assertSee('Pemakaian bulan ini')->assertSee('Tercatat sejak 05 Nov')->assertSee('Trafik per hari');
        $this->get(route('customers.usage', $c))->assertOk();
        Http::assertSentCount(2); // pemakaian memakai cache

        $other = User::factory()->create();
        Business::registerFor($other, 'Net Lain');
        $this->actingAs($other->refresh())->get(route('customers.usage', $c))->assertNotFound();
    }
}
