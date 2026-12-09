<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\OutletVoucherPackages;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Paket voucher outlet: selisih nilai voucher vs harga paket, keuntungan outlet per voucher, perkiraan sisa. */
class OutletVoucherPackageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private User $kolektor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00'));
        $this->owner = User::factory()->create();
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
        $this->kolektor = User::factory()->create();
        $this->business->users()->attach($this->kolektor->id, ['role' => 'kolektor']);
        $this->kolektor->switchBusiness($this->business);
        $this->kolektor->refresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function outlet(array $attrs = []): Customer
    {
        $c = new Customer($attrs + ['name' => 'Warung Sari', 'type' => Customer::OUTLET_TYPE, 'status' => 'active']);
        $c->business_id = $this->business->id;
        $c->save();

        return $c;
    }

    /** @param array<int, array{0: int, 1: float, 2?: string}> $lines [jumlah, harga, nama] */
    private function deposit(Customer $c, float $amount, array $lines, string $date): Deposit
    {
        $d = new Deposit(['user_id' => $this->owner->id, 'customer_id' => $c->id, 'amount' => $amount, 'status' => 'approved', 'approved_at' => Carbon::parse($date)]);
        $d->business_id = $this->business->id;
        $d->save();
        foreach ($lines as $l) {
            $d->voucherLines()->create(['qty' => $l[0], 'unit_price' => $l[1], 'product_name' => $l[2] ?? null]);
        }

        return $d;
    }

    public function test_bundle_gap_is_face_value_minus_paid(): void
    {
        $o = $this->outlet();
        $p = OutletVoucherPackages::package($this->deposit($o, 400000, [[200, 3000]], '2026-12-01'));

        $this->assertEqualsWithDelta(600000, $p['face'], 0.01);
        $this->assertEqualsWithDelta(200000, $p['gap'], 0.01);
        $this->assertEqualsWithDelta(1000, $p['gap_per_voucher'], 0.01);
        $this->assertEqualsWithDelta(2000, $p['paid_per_voucher'], 0.01);
        $this->assertEqualsWithDelta(33.33, $p['gap_percent'], 0.01);
    }

    public function test_margin_rule_percent_and_rupiah(): void
    {
        $pct = $this->outlet(['voucher_margin_type' => 'percent', 'voucher_margin_value' => 20]);
        $this->assertEqualsWithDelta(600, OutletVoucherPackages::marginPerVoucher($pct, 3000), 0.01);
        $this->assertEqualsWithDelta(480000, OutletVoucherPackages::expectedPrice($pct, 200, 3000), 0.01);

        $rp = $this->outlet(['voucher_margin_type' => 'rupiah', 'voucher_margin_value' => 1000]);
        $this->assertEqualsWithDelta(400000, OutletVoucherPackages::expectedPrice($rp, 200, 3000), 0.01);

        $none = $this->outlet();
        $this->assertNull(OutletVoucherPackages::expectedPrice($none, 200, 3000));
    }

    public function test_summary_and_remaining_estimate_from_buying_pattern(): void
    {
        $o = $this->outlet();
        // 200 voucher tiap 20 hari → laku ±10/hari. Paket terakhir 9 hari lalu → sisa ±110.
        $this->deposit($o, 400000, [[200, 3000]], '2026-11-10');
        $this->deposit($o, 400000, [[200, 3000]], '2026-11-30');
        $this->deposit($o, 50000, [], '2026-12-05'); // setoran tanpa isi paket: tidak dihitung

        $s = OutletVoucherPackages::summarize([$o->id])->get($o->id);

        $this->assertSame(400, $s['qty']);
        $this->assertSame(2, $s['packages']);
        $this->assertSame(1, $s['unrecorded']);
        $this->assertEqualsWithDelta(400000, $s['gap'], 0.01);
        $this->assertEqualsWithDelta(1000, $s['gap_per_voucher'], 0.01);
        $this->assertSame(110, $s['estimate']['remaining']);
        $this->assertEqualsWithDelta(10, $s['types'][0]['estimate']['per_day'], 0.01);
        $this->assertSame(11, $s['types'][0]['estimate']['days_left']);
    }

    public function test_one_package_with_several_voucher_prices(): void
    {
        $o = $this->outlet(['voucher_margin_type' => 'percent', 'voucher_margin_value' => 20]);
        // 100 × 3.000 + 10 × 20.000 + 2 × 100.000 = 700.000 nilai voucher, dibayar 560.000
        $d = $this->deposit($o, 560000, [[100, 3000, '1 Hari'], [10, 20000, '1 Minggu'], [2, 100000, 'Bulanan']], '2026-12-01');

        $p = OutletVoucherPackages::package($d->fresh());
        $this->assertSame(112, $p['qty']);
        $this->assertEqualsWithDelta(700000, $p['face'], 0.01);
        $this->assertEqualsWithDelta(140000, $p['gap'], 0.01);
        $this->assertEqualsWithDelta(560000, OutletVoucherPackages::expectedForLines($o, $p['lines']), 0.01);

        $s = OutletVoucherPackages::summarize([$o->id])->get($o->id);
        $types = collect($s['types'])->keyBy('label');
        $this->assertCount(3, $types);
        // Untung dibagi sebanding nilai voucher: Bulanan 200.000 / 700.000 × 140.000 = 40.000 → 20.000 per voucher
        $this->assertEqualsWithDelta(40000, $types['Bulanan']['gap'], 0.01);
        $this->assertEqualsWithDelta(20000, $types['Bulanan']['gap_per_voucher'], 0.01);
        $this->assertEqualsWithDelta(600, $types['1 Hari']['gap_per_voucher'], 0.01);

        $this->actingAs($this->owner)->get(route('customers.show', $o))->assertOk()
            ->assertSee('Bulanan')->assertSee('Rp 20.000')->assertSee('3 jenis harga');
    }

    public function test_outlet_deposit_stores_package_and_ledger_keeps_paid_amount(): void
    {
        $o = $this->outlet();

        $this->actingAs($this->kolektor)->post(route('mobile.deposits.store'), [
            'customer_id' => $o->id, 'amount' => 500000, 'lines' => [
                ['product_id' => '7', 'product_name' => '1 Hari', 'qty' => 100, 'unit_price' => 3000],
                ['product_id' => '', 'product_name' => '', 'qty' => 15, 'unit_price' => 20000],
                ['product_id' => '', 'product_name' => '', 'qty' => '', 'unit_price' => ''], // baris kosong dilewati
            ],
        ])->assertSessionHasNoErrors();

        $d = Deposit::where('customer_id', $o->id)->firstOrFail();
        $lines = $d->voucherLines;
        $this->assertCount(2, $lines);
        $this->assertSame(7, $lines[0]->product_id);
        $this->assertSame('1 Hari', $lines[0]->product_name);
        $this->assertSame(15, $lines[1]->qty);
        $this->assertEqualsWithDelta(600000, OutletVoucherPackages::package($d)['face'], 0.01);
        // Pendapatan di buku kas tetap sebesar uang yang disetor, bukan nilai voucher
        $this->assertEqualsWithDelta(500000, (float) Transaction::where('customer_id', $o->id)->sum('amount'), 0.01);
    }

    public function test_deposit_form_shows_package_fields_with_outlet_rule(): void
    {
        $o = $this->outlet(['voucher_margin_type' => 'rupiah', 'voucher_margin_value' => 1000]);

        $this->actingAs($this->kolektor)->get(route('mobile.deposits.create', ['customer_id' => $o->id]))
            ->assertOk()->assertSee('Isi paket voucher')
            ->assertSee('Tambah jenis voucher')->assertSee('data-margin-type="rupiah"', false);
    }

    public function test_deposit_form_lists_voucher_types_from_server(): void
    {
        $this->business->update(['mixradius_enabled' => true, 'mixradius_base_url' => 'https://panel.test', 'mixradius_api_key' => 'mk', 'mixradius_api_secret' => 'sk']);
        \Illuminate\Support\Facades\Http::fake([
            'panel.test/api/v1/products/catalog*' => \Illuminate\Support\Facades\Http::response(['success' => true, 'data' => ['items' => [
                ['id' => 12, 'name' => 'Voucher Bulanan', 'type' => 'hotspot', 'price' => 100000],
                ['id' => 11, 'name' => 'Voucher 1 Hari', 'type' => 'hotspot', 'price' => 3000],
            ], 'total_pages' => 1]]),
        ]);
        $this->outlet();

        $this->actingAs($this->kolektor)->get(route('mobile.deposits.create'))->assertOk()
            ->assertSee('Voucher 1 Hari')->assertSee('Voucher Bulanan');
    }

    public function test_package_fields_ignored_for_monthly_customer(): void
    {
        $c = new Customer(['name' => 'Budi', 'type' => 'pppoe', 'package_fee' => 150000, 'status' => 'active']);
        $c->business_id = $this->business->id;
        $c->save();

        $this->actingAs($this->kolektor)->post(route('mobile.deposits.store'), [
            'customer_id' => $c->id, 'amount' => 150000, 'lines' => [['qty' => 10, 'unit_price' => 3000]],
        ]);

        $this->assertSame(0, Deposit::where('customer_id', $c->id)->firstOrFail()->voucherLines()->count());
    }

    public function test_owner_sets_margin_rule_and_backfills_old_deposit(): void
    {
        $o = $this->outlet();
        $old = $this->deposit($o, 400000, [], '2026-11-01');

        $this->actingAs($this->owner)->put(route('outlets.margin', $o), [
            'voucher_margin_type' => 'percent', 'voucher_margin_value' => 25,
        ])->assertSessionHasNoErrors();
        $this->assertSame('percent', $o->fresh()->voucher_margin_type);

        $this->actingAs($this->owner)->put(route('outlets.margin', $o), ['voucher_margin_type' => 'percent', 'voucher_margin_value' => 150])
            ->assertSessionHasErrors('voucher_margin_value');

        $this->actingAs($this->owner)->put(route('outlets.package', $old), ['lines' => [['qty' => 200, 'unit_price' => 3000, 'product_name' => '']]])
            ->assertSessionHasNoErrors();
        $this->assertSame(200, (int) $old->voucherLines()->sum('qty'));

        $this->actingAs($this->owner)->get(route('customers.show', $o))
            ->assertOk()->assertSee('Paket Voucher')->assertSee('Rp 200.000')->assertSee('aturan: bayar Rp 450.000');

        $this->actingAs($this->owner)->get(route('outlets.index'))->assertOk()->assertSee('Rp 1.000 / voucher', false);
    }

    public function test_kolektor_cannot_change_margin_rule(): void
    {
        $o = $this->outlet();

        $this->actingAs($this->kolektor)->put(route('outlets.margin', $o), ['voucher_margin_type' => 'rupiah', 'voucher_margin_value' => 500]);

        $this->assertNull($o->fresh()->voucher_margin_type);
    }

    public function test_cannot_edit_package_of_other_business_deposit(): void
    {
        $other = User::factory()->create();
        $otherBiz = Business::registerFor($other, 'Lain');
        $c = new Customer(['name' => 'Outlet Lain', 'type' => Customer::OUTLET_TYPE, 'status' => 'active']);
        $c->business_id = $otherBiz->id;
        $c->save();
        $d = new Deposit(['user_id' => $other->id, 'customer_id' => $c->id, 'amount' => 100000, 'status' => 'approved']);
        $d->business_id = $otherBiz->id;
        $d->save();

        $this->actingAs($this->owner)->put(route('outlets.package', $d->id), ['lines' => [['qty' => 50, 'unit_price' => 3000]]])->assertNotFound();
        $this->assertSame(0, $d->voucherLines()->count());
    }
}
