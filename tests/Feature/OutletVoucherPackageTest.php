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

    private function deposit(Customer $c, float $amount, ?int $qty, ?float $unit, string $date): Deposit
    {
        $d = new Deposit(['user_id' => $this->owner->id, 'customer_id' => $c->id, 'amount' => $amount, 'status' => 'approved',
            'voucher_qty' => $qty, 'voucher_unit_price' => $unit, 'approved_at' => Carbon::parse($date)]);
        $d->business_id = $this->business->id;
        $d->save();

        return $d;
    }

    public function test_bundle_gap_is_face_value_minus_paid(): void
    {
        $o = $this->outlet();
        $p = OutletVoucherPackages::package($this->deposit($o, 400000, 200, 3000, '2026-12-01'));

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
        $this->deposit($o, 400000, 200, 3000, '2026-11-10');
        $this->deposit($o, 400000, 200, 3000, '2026-11-30');
        $this->deposit($o, 50000, null, null, '2026-12-05'); // setoran tanpa isi paket: tidak dihitung

        $s = OutletVoucherPackages::summarize([$o->id])->get($o->id);

        $this->assertSame(400, $s['qty']);
        $this->assertSame(2, $s['packages']);
        $this->assertSame(1, $s['unrecorded']);
        $this->assertEqualsWithDelta(400000, $s['gap'], 0.01);
        $this->assertEqualsWithDelta(1000, $s['gap_per_voucher'], 0.01);
        $this->assertSame(110, $s['estimate']['remaining']);
        $this->assertEqualsWithDelta(10, $s['estimate']['per_day'], 0.01);
        $this->assertSame(11, $s['estimate']['days_left']);
    }

    public function test_outlet_deposit_stores_package_and_ledger_keeps_paid_amount(): void
    {
        $o = $this->outlet();

        $this->actingAs($this->kolektor)->post(route('mobile.deposits.store'), [
            'customer_id' => $o->id, 'amount' => 400000, 'voucher_qty' => 200, 'voucher_unit_price' => 3000,
        ])->assertSessionHasNoErrors();

        $d = Deposit::where('customer_id', $o->id)->firstOrFail();
        $this->assertSame(200, $d->voucher_qty);
        $this->assertEqualsWithDelta(3000, $d->voucher_unit_price, 0.01);
        $this->assertEqualsWithDelta(3000, $o->fresh()->voucher_unit_price, 0.01); // jadi isian bawaan berikutnya
        // Pendapatan di buku kas tetap sebesar uang yang disetor, bukan nilai voucher
        $this->assertEqualsWithDelta(400000, (float) Transaction::where('customer_id', $o->id)->sum('amount'), 0.01);
    }

    public function test_deposit_form_shows_package_fields_with_outlet_rule(): void
    {
        $o = $this->outlet(['voucher_margin_type' => 'rupiah', 'voucher_margin_value' => 1000, 'voucher_unit_price' => 3000]);

        $this->actingAs($this->kolektor)->get(route('mobile.deposits.create', ['customer_id' => $o->id]))
            ->assertOk()->assertSee('Isi paket voucher')
            ->assertSee('data-unit-price="3000"', false)->assertSee('data-margin-type="rupiah"', false);
    }

    public function test_package_fields_ignored_for_monthly_customer(): void
    {
        $c = new Customer(['name' => 'Budi', 'type' => 'pppoe', 'package_fee' => 150000, 'status' => 'active']);
        $c->business_id = $this->business->id;
        $c->save();

        $this->actingAs($this->kolektor)->post(route('mobile.deposits.store'), [
            'customer_id' => $c->id, 'amount' => 150000, 'voucher_qty' => 10, 'voucher_unit_price' => 3000,
        ]);

        $this->assertNull(Deposit::where('customer_id', $c->id)->first()?->voucher_qty);
    }

    public function test_owner_sets_margin_rule_and_backfills_old_deposit(): void
    {
        $o = $this->outlet();
        $old = $this->deposit($o, 400000, null, null, '2026-11-01');

        $this->actingAs($this->owner)->put(route('outlets.margin', $o), [
            'voucher_margin_type' => 'percent', 'voucher_margin_value' => 25, 'voucher_unit_price' => 3000,
        ])->assertSessionHasNoErrors();
        $this->assertSame('percent', $o->fresh()->voucher_margin_type);

        $this->actingAs($this->owner)->put(route('outlets.margin', $o), ['voucher_margin_type' => 'percent', 'voucher_margin_value' => 150])
            ->assertSessionHasErrors('voucher_margin_value');

        $this->actingAs($this->owner)->put(route('outlets.package', $old), ['voucher_qty' => 200, 'voucher_unit_price' => 3000])
            ->assertSessionHasNoErrors();
        $this->assertSame(200, $old->fresh()->voucher_qty);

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

        $this->actingAs($this->owner)->put(route('outlets.package', $d->id), ['voucher_qty' => 50, 'voucher_unit_price' => 3000])->assertNotFound();
        $this->assertNull($d->fresh()->voucher_qty);
    }
}
