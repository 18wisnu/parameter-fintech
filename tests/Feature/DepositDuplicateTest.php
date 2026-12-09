<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Cegah setoran dobel untuk pelanggan & periode yang sama, dan bayar 1/3/6/12 bulan sekaligus. */
class DepositDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Business $business;
    private User $kolektorA;
    private User $kolektorB;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00'));
        $this->owner = User::factory()->create(['name' => 'Pemilik']);
        $this->business = Business::registerFor($this->owner, 'RTRW Net');
        $this->owner->refresh();
        $this->kolektorA = $this->member('kolektor', 'Kolektor A');
        $this->kolektorB = $this->member('kolektor', 'Kolektor B');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $role, string $name): User
    {
        $u = User::factory()->create(['name' => $name]);
        $this->business->users()->attach($u->id, ['role' => $role]);
        $u->switchBusiness($this->business);

        return $u->refresh();
    }

    private function customer(array $attrs = []): Customer
    {
        $c = new Customer($attrs + ['name' => 'Pelanggan 1', 'type' => 'pppoe', 'package_fee' => 150000, 'status' => 'active']);
        $c->business_id = $this->business->id;
        $c->save();

        return $c;
    }

    private function invoice(Customer $c, string $period, string $status = 'unpaid'): Invoice
    {
        $i = new Invoice(['customer_id' => $c->id, 'invoice_number' => 'INV-' . substr(str_replace('-', '', $period), 0, 6) . '-' . $c->id,
            'period_date' => $period, 'amount' => $c->package_fee, 'status' => $status]);
        $i->business_id = $this->business->id;
        $i->save();

        return $i;
    }

    private function approval(bool $on): void
    {
        $this->business->update(['enabled_features' => array_merge(Business::DEFAULT_FEATURES, ['deposit_approval' => $on])]);
    }

    public function test_second_collector_is_told_customer_already_paid(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, '2026-12-01');

        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000])
            ->assertRedirect(route('mobile.home'));
        $this->assertSame('paid', $inv->fresh()->status);

        $this->actingAs($this->kolektorB)->from(route('mobile.deposits.create'))
            ->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000])
            ->assertRedirect(route('mobile.deposits.create'))
            ->assertSessionHasErrors(['customer_id' => 'Pelanggan 1 SUDAH TERBAYAR untuk Desember 2026 (disetor Kolektor A, 09/12/2026 10:00). Setoran tidak disimpan supaya tidak dobel. Jika pelanggan memang membayar di muka untuk Januari 2027 dan seterusnya, centang "Bayar di muka".']);

        $this->assertSame(1, Deposit::count());
        $this->assertSame(1, Transaction::count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->count()); // tidak ada tagihan Januari yang dibuat
    }

    public function test_already_paid_also_blocks_when_no_invoice_existed_yet(): void
    {
        $c = $this->customer(['type' => 'hotspot', 'package_fee' => 50000]);

        // Belum ada tagihan Desember: setoran pertama membuat & melunasinya
        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 50000]);
        $inv = Invoice::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('2026-12-01', Carbon::parse($inv->period_date)->toDateString());
        $this->assertSame('paid', $inv->status);

        $this->actingAs($this->kolektorB)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 50000])
            ->assertSessionHasErrors('customer_id');
        $this->assertSame(1, Deposit::count());
    }

    public function test_pending_deposit_blocks_second_collector_when_approval_is_on(): void
    {
        $this->approval(true);
        $c = $this->customer();
        $this->invoice($c, '2026-12-01');

        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000]);
        $this->assertSame('pending', Deposit::firstOrFail()->status);

        $this->actingAs($this->kolektorB)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000])
            ->assertSessionHasErrors('customer_id');
        $msg = session('errors')->first('customer_id');
        $this->assertStringContainsString('SUDAH TERBAYAR', $msg);
        $this->assertStringContainsString('Kolektor A', $msg);
        $this->assertStringContainsString('menunggu konfirmasi admin', $msg);
        $this->assertSame(1, Deposit::count());
    }

    public function test_prepay_is_allowed_when_ticked(): void
    {
        $c = $this->customer();
        $this->invoice($c, '2026-12-01', 'paid');

        $this->actingAs($this->kolektorB)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000, 'prepay' => 1])
            ->assertSessionHasNoErrors();

        $jan = Invoice::withoutGlobalScopes()->whereDate('period_date', '2027-01-01')->firstOrFail();
        $this->assertSame('paid', $jan->status);
    }

    public function test_pay_three_months_pays_arrears_first_then_next_months(): void
    {
        $c = $this->customer();
        $nov = $this->invoice($c, '2026-11-01');

        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 450000, 'months' => 3])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, '3 bulan (November 2026 – Januari 2027) LUNAS'));

        $invoices = Invoice::withoutGlobalScopes()->orderBy('period_date')->get();
        $this->assertSame(['2026-11-01', '2026-12-01', '2027-01-01'], $invoices->map(fn ($i) => Carbon::parse($i->period_date)->toDateString())->all());
        $this->assertSame(['paid', 'paid', 'paid'], $invoices->pluck('status')->all());
        $this->assertSame($nov->id, $invoices[0]->id);

        $deposit = Deposit::firstOrFail();
        $this->assertSame(3, (int) $deposit->months);
        $this->assertSame(3, $deposit->invoices()->count());

        $trx = Transaction::orderBy('id')->get();
        $this->assertCount(3, $trx);
        $this->assertEquals(450000, $trx->sum('amount'));
        $this->assertSame($invoices->pluck('id')->all(), $trx->pluck('invoice_id')->all());
        $this->assertStringContainsString('Bagian dari setoran 3 bulan', $trx[0]->notes);

        // Bulan berikutnya juga tidak bisa dibayar ulang tanpa "bayar di muka"
        $this->actingAs($this->kolektorB)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000])
            ->assertSessionHasErrors('customer_id');
        $this->assertStringContainsString('SUDAH TERBAYAR untuk Januari 2027', session('errors')->first('customer_id'));
    }

    public function test_twelve_months_with_installation_fee_only_once(): void
    {
        $c = $this->customer(['installation_fee' => 200000, 'installation_billed' => false]);

        $this->actingAs($this->kolektorA)->getJson(route('mobile.deposits.status', $c->id))
            ->assertOk()
            ->assertJsonPath('billable', true)
            ->assertJsonPath('already_paid', false)
            ->assertJsonPath('options.3.months', 12)
            ->assertJsonPath('options.3.label', 'Desember 2026 – November 2027')
            ->assertJsonPath('options.3.total', 150000 * 12 + 200000);

        $this->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000 * 12 + 200000, 'months' => 12])
            ->assertSessionHasNoErrors();
        $this->assertSame(12, Invoice::withoutGlobalScopes()->where('status', 'paid')->count());
        $this->assertEquals(150000 * 12 + 200000, Invoice::withoutGlobalScopes()->sum('amount'));
        $this->assertEquals(150000 * 12 + 200000, Transaction::sum('amount'));

        $this->getJson(route('mobile.deposits.status', $c->id))->assertJsonPath('already_paid', true)
            ->assertJsonPath('paid_info', fn ($s) => str_starts_with($s, 'November 2027'));
    }

    public function test_database_rejects_two_deposits_holding_the_same_invoice(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, '2026-12-01');
        $a = Deposit::create(['user_id' => $this->kolektorA->id, 'customer_id' => $c->id, 'amount' => 150000, 'status' => 'pending']);
        $b = Deposit::create(['user_id' => $this->kolektorB->id, 'customer_id' => $c->id, 'amount' => 150000, 'status' => 'pending']);

        DB::table('deposit_invoice')->insert(['deposit_id' => $a->id, 'invoice_id' => $inv->id, 'amount' => 150000]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('deposit_invoice')->insert(['deposit_id' => $b->id, 'invoice_id' => $inv->id, 'amount' => 150000]);
    }

    public function test_deleting_the_payment_lets_the_invoice_be_paid_again(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, '2026-12-01');

        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000]);
        $trx = Transaction::firstOrFail();
        $this->actingAs($this->owner)->delete(route('transactions.destroy', $trx->id));
        $this->assertSame('unpaid', $inv->fresh()->status);
        $this->assertSame(0, DB::table('deposit_invoice')->count());

        $this->actingAs($this->kolektorB)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000])
            ->assertSessionHasNoErrors();
        $this->assertSame('paid', $inv->fresh()->status);
    }

    public function test_approving_a_deposit_whose_invoice_was_paid_meanwhile_is_flagged(): void
    {
        $this->approval(true);
        $c = $this->customer();
        $inv = $this->invoice($c, '2026-12-01');

        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $c->id, 'amount' => 150000]);
        $inv->update(['status' => 'paid']); // mis. dilunasi admin langsung

        $this->actingAs($this->owner)->post(route('admin.deposit.approve', Deposit::firstOrFail()->id))
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'sudah lunas sebelumnya'));

        $trx = Transaction::firstOrFail();
        $this->assertNull($trx->invoice_id);
        $this->assertStringContainsString('PERIKSA', $trx->notes);
    }

    public function test_voucher_outlet_deposits_are_not_limited(): void
    {
        $outlet = $this->customer(['name' => 'Konter Jaya', 'type' => 'reseller', 'package_fee' => 0]);

        $this->actingAs($this->kolektorA)->post(route('mobile.deposits.store'), ['customer_id' => $outlet->id, 'amount' => 200000])->assertSessionHasNoErrors();
        $this->actingAs($this->kolektorB)->post(route('mobile.deposits.store'), ['customer_id' => $outlet->id, 'amount' => 100000])->assertSessionHasNoErrors();

        $this->assertSame(2, Deposit::count());
        $this->getJson(route('mobile.deposits.status', $outlet->id))->assertJsonPath('billable', false);
    }

    public function test_form_shows_month_choices(): void
    {
        $this->actingAs($this->kolektorA)->get(route('mobile.deposits.create'))->assertOk()
            ->assertSee('Bayar Untuk Berapa Bulan?')
            ->assertSee('name="months" value="12"', false)
            ->assertSee('membayar di muka', false);
    }
}
