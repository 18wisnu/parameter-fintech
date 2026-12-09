<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Models\Deposit;

// Rute maintenance sekali pakai (diag-fix, fix-owner, setup-bisnis).
// HANYA aktif saat APP_ENV=local: /fix-owner memindahkan SEMUA tenant ke user ID 1
// dan /diag-fix menampilkan semua email user, jadi jangan pernah terbuka di produksi.
if (app()->isLocal()) {
// Diagnostic + Auto-Fix route (TEMPORARY)
Route::get('/diag-fix', function() {
    $users = \Illuminate\Support\Facades\DB::table('users')->select('id','name','email','role')->get();
    $businesses = \Illuminate\Support\Facades\DB::table('businesses')->select('id','name','owner_id')->get();
    $pivots = \Illuminate\Support\Facades\DB::table('business_user')->get();

    // Auto-fix: link all business owners to their businesses via pivot
    $fixed = [];
    foreach ($businesses as $b) {
        if ($b->owner_id) {
            $exists = \Illuminate\Support\Facades\DB::table('business_user')
                ->where('business_id', $b->id)
                ->where('user_id', $b->owner_id)
                ->exists();
            if (!$exists) {
                \Illuminate\Support\Facades\DB::table('business_user')->insert([
                    'business_id' => $b->id,
                    'user_id'     => $b->owner_id,
                    'role'        => 'owner',
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
                $fixed[] = "Linked business {$b->id} ({$b->name}) → user {$b->owner_id}";
            }
        }
    }

    return response()->json([
        'users'     => $users,
        'businesses'=> $businesses,
        'pivots'    => $pivots,
        'fixed'     => $fixed,
    ]);
});

// Transfer all businesses to admin@admin.com (user ID 1)
Route::get('/fix-owner', function() {
    $adminId = 1; // admin@admin.com
    $fixed = [];

    $businesses = \Illuminate\Support\Facades\DB::table('businesses')->get();
    foreach ($businesses as $b) {
        // Update owner_id to admin
        \Illuminate\Support\Facades\DB::table('businesses')
            ->where('id', $b->id)
            ->update(['owner_id' => $adminId]);

        // Remove old pivot entries for this business
        \Illuminate\Support\Facades\DB::table('business_user')
            ->where('business_id', $b->id)
            ->delete();

        // Insert correct pivot for admin
        \Illuminate\Support\Facades\DB::table('business_user')->insert([
            'business_id' => $b->id,
            'user_id'     => $adminId,
            'role'        => 'owner',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // Reset current_business_id for all users to avoid stale references
        \Illuminate\Support\Facades\DB::table('users')
            ->where('current_business_id', $b->id)
            ->where('id', '!=', $adminId)
            ->update(['current_business_id' => null]);

        $fixed[] = "Business '{$b->name}' (ID:{$b->id}) transferred to admin (ID:{$adminId})";
    }

    return response()->json(['status' => 'OK', 'actions' => $fixed]);
});

// SETUP: Create default business for admin and link ALL legacy data
Route::get('/setup-bisnis', function() {
    $adminId = 1;
    $log = [];

    // 1. Ambil pengaturan lama (nama usaha dari profit_sharing_settings jika ada)
    $namaUsaha = \Illuminate\Support\Facades\DB::table('profit_sharing_settings')
        ->where('key', 'business_name')
        ->value('value');
    if (empty($namaUsaha)) $namaUsaha = 'Usaha Saya';

    // 2. Cek apakah bisnis untuk admin sudah ada
    $existingBusiness = \Illuminate\Support\Facades\DB::table('businesses')
        ->where('owner_id', $adminId)
        ->first();

    if ($existingBusiness) {
        $businessId = $existingBusiness->id;
        $log[] = "Bisnis sudah ada: '{$existingBusiness->name}' (ID:{$businessId})";
    } else {
        // 3. Buat bisnis baru berdasarkan nama dari settings
        $businessId = \Illuminate\Support\Facades\DB::table('businesses')->insertGetId([
            'name'             => $namaUsaha,
            'owner_id'         => $adminId,
            'theme_color'      => '#0369a1',
            'enabled_features' => json_encode([
                'profit_sharing'   => true,
                'reserve_fund'     => true,
                'salary_management'=> true,
                'voucher_analysis' => true,
                'customer_data'    => true,
                'invoices'         => true,
                'transactions'     => true,
                'staff_data'       => true,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $log[] = "Bisnis baru dibuat: '{$namaUsaha}' (ID:{$businessId})";
    }

    // 4. Link admin ke bisnis via pivot (jika belum)
    $pivotExists = \Illuminate\Support\Facades\DB::table('business_user')
        ->where('business_id', $businessId)
        ->where('user_id', $adminId)
        ->exists();
    if (!$pivotExists) {
        \Illuminate\Support\Facades\DB::table('business_user')->insert([
            'business_id' => $businessId,
            'user_id'     => $adminId,
            'role'        => 'owner',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        $log[] = "Pivot owner dibuat.";
    }

    // 5. Set current_business_id untuk admin
    \Illuminate\Support\Facades\DB::table('users')
        ->where('id', $adminId)
        ->update(['current_business_id' => $businessId]);
    $log[] = "current_business_id admin diset ke {$businessId}.";

    // 6. Hubungkan semua data lama (business_id = null) ke bisnis ini
    $tables = ['customers', 'transactions', 'deposits', 'profit_distributions',
               'salaries', 'incomes', 'expenses', 'profit_sharing_stakeholders'];

    foreach ($tables as $table) {
        try {
            // Cek apakah kolom business_id ada
            $columns = \Illuminate\Support\Facades\Schema::getColumnListing($table);
            if (in_array('business_id', $columns)) {
                $affected = \Illuminate\Support\Facades\DB::table($table)
                    ->whereNull('business_id')
                    ->update(['business_id' => $businessId]);
                $log[] = "Tabel '{$table}': {$affected} baris diupdate.";
            } else {
                $log[] = "Tabel '{$table}': kolom business_id belum ada, dilewati.";
            }
        } catch (\Exception $e) {
            $log[] = "Tabel '{$table}': ERROR - " . $e->getMessage();
        }
    }

    return response()->json(['status' => 'SELESAI', 'log' => $log]);
});
} // end app()->isLocal()


// Controller Imports
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Auth\SocialiteController;
use App\Http\Controllers\Mobile\DepositController;
use App\Http\Controllers\Mobile\SalaryController as MobileSalaryController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ExpenseController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\IncomeController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\InvoiceController;
use App\Http\Controllers\Admin\TransactionController; 
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\SalaryController as AdminSalaryController;

/*
|--------------------------------------------------------------------------
| 1. RUTE PUBLIK (Bisa diakses siapa saja)
|--------------------------------------------------------------------------
*/
Route::get('/', function () {
    return view('welcome', [
        'plans' => \App\Models\Plan::where('is_active', true)->orderBy('sort')->orderBy('price')->get(),
    ]);
});

Route::post('/telegram/webhook/{business}', \App\Http\Controllers\TelegramWebhookController::class)->name('telegram.webhook');

// Portal Pelanggan (tanpa akun): tautan pribadi atau nomor HP + kode OTP
Route::controller(\App\Http\Controllers\PortalController::class)->group(function () {
    Route::get('/portal', 'index')->name('portal.index');
    Route::get('/p/{token}', 'link')->middleware('throttle:30,1')->name('portal.link');
    Route::post('/portal/login', 'login')->middleware('throttle:20,1')->name('portal.login');
    Route::put('/portal/password', 'changePassword')->middleware('throttle:10,1')->name('portal.password');
    Route::post('/portal/otp', 'sendOtp')->middleware('throttle:10,1')->name('portal.otp');
    Route::get('/portal/verify', 'verifyForm')->name('portal.verify');
    Route::post('/portal/verify', 'verify')->middleware('throttle:20,1')->name('portal.verify.submit');
    Route::get('/portal/invoice/{invoice}', 'invoice')->whereNumber('invoice')->name('portal.invoice');
    Route::post('/portal/switch/{customer}', 'switch')->whereNumber('customer')->name('portal.switch');
    Route::post('/portal/logout', 'logout')->name('portal.logout');
});
// Cek voucher hotspot untuk pembeli (tanpa login). Nama 'portal.*' supaya dilayani juga di domain sendiri
Route::get('/voucher/{key?}', \App\Http\Controllers\PublicVoucherController::class)->middleware('throttle:30,1')->name('portal.voucher');
Route::get('/auth/google', [SocialiteController::class, 'redirect'])->name('auth.google');
Route::get('/auth/google/callback', [SocialiteController::class, 'callback']);

/*
|--------------------------------------------------------------------------
| 2. RUTE MOBILE (Khusus Teknisi/Kolektor/Staff)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->prefix('mobile')->group(function () {
    Route::get('/home', function () {
        $user = Auth::user();
        
        $totalHariIni = Deposit::where('user_id', $user->id)
            ->whereDate('created_at', now()->today())
            ->where('status', '!=', 'rejected') // setoran yang dibatalkan tidak dihitung
            ->sum('amount');

        $riwayatHariIni = Deposit::where('user_id', $user->id)
            ->whereDate('created_at', now()->today())
            ->latest()
            ->get();

        return view('mobile.home', compact('totalHariIni', 'riwayatHariIni'));
    })->name('mobile.home');

    Route::get('/deposits', [DepositController::class, 'index'])->name('mobile.deposits.index');
    Route::get('/deposits/create', [DepositController::class, 'create'])->name('mobile.deposits.create');
    Route::get('/deposits/status/{customer}', [DepositController::class, 'status'])->name('mobile.deposits.status');
    Route::post('/deposits', [DepositController::class, 'store'])->name('mobile.deposits.store');
    Route::get('/salary', [MobileSalaryController::class, 'show'])->name('mobile.salary.show');
    Route::get('/collections', [\App\Http\Controllers\Mobile\CollectionController::class, 'index'])->name('mobile.collections.index');
    Route::get('/voucher', \App\Http\Controllers\Mobile\VoucherCheckController::class)->middleware(['network', 'tenant.role:owner,admin,teknisi,kolektor', 'throttle:20,1'])->name('mobile.vouchers.check');
});

/*
|--------------------------------------------------------------------------
| 3. RUTE ADMIN / OWNER (Wajib Login & Verified)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'verified'])->group(function () {

    // --- MULTI TENANCY / BISNIS (semua anggota tenant) ---
    Route::get('/business/select', [\App\Http\Controllers\Admin\BusinessController::class, 'index'])->name('admin.business.index');
    Route::post('/business/create', [\App\Http\Controllers\Admin\BusinessController::class, 'store'])->name('admin.business.store');
    Route::post('/business/{business}/select', [\App\Http\Controllers\Admin\BusinessController::class, 'select'])->name('admin.business.select');
    Route::post('/business/{business}/restore', [\App\Http\Controllers\Admin\DangerZoneController::class, 'restore'])->name('admin.business.restore');
    Route::post('/business/invitations/{invitation}/accept', [\App\Http\Controllers\Admin\InvitationController::class, 'accept'])->name('admin.business.invitations.accept');
    Route::post('/business/invitations/{invitation}/decline', [\App\Http\Controllers\Admin\InvitationController::class, 'decline'])->name('admin.business.invitations.decline');

    // --- PROFILE ---
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/telegram/disconnect', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'disconnectTelegram'])->name('profile.telegram.disconnect');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // --- NOTIFIKASI ---
    Route::get('/notifications/read-all', function () {
        auth()->user()->unreadNotifications->markAsRead();
        return redirect()->back();
    })->name('notifications.readAll');

    // --- LANGGANAN NETBILL (semua anggota bisa melihat; kirim pembayaran: pemilik) ---
    Route::get('/subscription', [\App\Http\Controllers\Admin\SubscriptionController::class, 'index'])->name('subscription.index');
    Route::get('/subscription/checkout', [\App\Http\Controllers\Admin\SubscriptionController::class, 'checkout'])->name('subscription.checkout');
    Route::post('/subscription/checkout', [\App\Http\Controllers\Admin\SubscriptionController::class, 'placeOrder'])->name('subscription.place');
    Route::get('/subscription/orders/{payment}', [\App\Http\Controllers\Admin\SubscriptionController::class, 'order'])->name('subscription.order');
    Route::post('/subscription/orders/{payment}/proof', [\App\Http\Controllers\Admin\SubscriptionController::class, 'uploadProof'])->name('subscription.proof');
    Route::post('/subscription/orders/{payment}/cancel', [\App\Http\Controllers\Admin\SubscriptionController::class, 'cancel'])->name('subscription.cancel');

    // --- PANEL PENGELOLA NETBILL (superadmin) ---
    Route::middleware('superadmin')->prefix('platform')->name('platform.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Platform\TenantController::class, 'index'])->name('tenants.index');
        Route::get('/customers', [\App\Http\Controllers\Platform\CustomerController::class, 'index'])->name('customers.index');
        Route::get('/tenants/{business}',[\App\Http\Controllers\Platform\TenantController::class, 'show'])->name('tenants.show');
        Route::put('/tenants/{business}', [\App\Http\Controllers\Platform\TenantController::class, 'update'])->name('tenants.update');
        Route::post('/tenants/{business}/extend', [\App\Http\Controllers\Platform\TenantController::class, 'extend'])->name('tenants.extend');
        Route::post('/tenants/{business}/suspend', [\App\Http\Controllers\Platform\TenantController::class, 'suspend'])->name('tenants.suspend');
        Route::post('/tenants/{business}/resume', [\App\Http\Controllers\Platform\TenantController::class, 'resume'])->name('tenants.resume');
        Route::get('/payments', [\App\Http\Controllers\Platform\PaymentController::class, 'index'])->name('payments.index');
        Route::post('/payments/{payment}/confirm', [\App\Http\Controllers\Platform\PaymentController::class, 'confirm'])->name('payments.confirm');
        Route::post('/payments/{payment}/reject', [\App\Http\Controllers\Platform\PaymentController::class, 'reject'])->name('payments.reject');
        Route::get('/plans', [\App\Http\Controllers\Platform\PlanController::class, 'index'])->name('plans.index');
        Route::post('/plans', [\App\Http\Controllers\Platform\PlanController::class, 'store'])->name('plans.store');
        Route::put('/plans/{plan}', [\App\Http\Controllers\Platform\PlanController::class, 'update'])->name('plans.update');
        Route::put('/settings', [\App\Http\Controllers\Platform\PlanController::class, 'settings'])->name('settings.update');
    });

    // --- KHUSUS OWNER TENANT AKTIF ---
    // Admin = pemilik, KECUALI pengaturan API server jaringan (kunci API), domain & hapus usaha.
    Route::middleware('tenant.role:owner')->group(function () {
        // Integrasi API server jaringan (per tenant)
        Route::get('/integrations/server', [\App\Http\Controllers\Admin\MixradiusController::class, 'edit'])->name('admin.mixradius.edit');
        Route::put('/integrations/server', [\App\Http\Controllers\Admin\MixradiusController::class, 'update'])->name('admin.mixradius.update');
        Route::post('/integrations/server/test', [\App\Http\Controllers\Admin\MixradiusController::class, 'test'])->name('admin.mixradius.test');

        // Zona bahaya: reset data & hapus usaha
        Route::get('/settings/domain', [\App\Http\Controllers\Admin\CustomDomainController::class, 'index'])->name('admin.domain.index');
        Route::post('/settings/domain', [\App\Http\Controllers\Admin\CustomDomainController::class, 'store'])->name('admin.domain.store');
        Route::post('/settings/domain/check', [\App\Http\Controllers\Admin\CustomDomainController::class, 'check'])->name('admin.domain.check');
        Route::delete('/settings/domain', [\App\Http\Controllers\Admin\CustomDomainController::class, 'destroy'])->name('admin.domain.destroy');
        Route::get('/settings/danger-zone', [\App\Http\Controllers\Admin\DangerZoneController::class, 'index'])->name('admin.danger.index');
        Route::post('/settings/danger-zone/reset', [\App\Http\Controllers\Admin\DangerZoneController::class, 'reset'])->name('admin.danger.reset');
        Route::delete('/settings/danger-zone/business', [\App\Http\Controllers\Admin\DangerZoneController::class, 'destroy'])->name('admin.danger.destroy');
    });

    // --- OWNER & ADMIN TENANT AKTIF ---
    Route::middleware('tenant.role:owner,admin')->group(function () {

    // Sinkron data dari server jaringan (memakai kunci API yang sudah diatur pemilik)
    Route::post('/integrations/server/sync', [\App\Http\Controllers\Admin\MixradiusController::class, 'sync'])->name('admin.mixradius.sync');

    Route::get('/logs', [\App\Http\Controllers\Admin\LogController::class, 'index'])->name('admin.logs.index');
    Route::get('/audit', [\App\Http\Controllers\Admin\Finance\AuditController::class, 'index'])->name('admin.audit.index');

    // Tutup buku bulanan (kunci transaksi)
    Route::post('/finance/profit-loss/close', [\App\Http\Controllers\Admin\Finance\ProfitLossController::class, 'close'])->name('finance.pl.close');
    Route::delete('/finance/profit-loss/{closing}', [\App\Http\Controllers\Admin\Finance\ProfitLossController::class, 'reopen'])->name('finance.pl.reopen');

    // --- DASHBOARD UTAMA ---
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/deposit/approve-all', [DashboardController::class, 'approveAllDeposits'])->name('admin.deposit.approveAll');
    Route::post('/deposit/{id}/approve', [DashboardController::class, 'approveDeposit'])->name('admin.deposit.approve');

    // --- MANAJEMEN PEGAWAI & ROLE ---
    Route::get('/users', [UserController::class, 'index'])->name('admin.users.index');
    Route::post('/users', [UserController::class, 'store'])->name('admin.users.store');
    Route::put('/admin/users/{user}', [UserController::class, 'update'])->name('admin.users.update');
    Route::put('/admin/users/{user}/update-role', [UserController::class, 'updateRole'])->name('admin.users.updateRole');
    Route::delete('/admin/users/{user}', [UserController::class, 'destroy'])->name('admin.users.destroy');
    Route::delete('/admin/invitations/{invitation}', [\App\Http\Controllers\Admin\InvitationController::class, 'cancel'])->name('admin.invitations.cancel');

    // --- NOTIFIKASI (WhatsApp / Telegram / Email); kredensial kanal dicek khusus pemilik di controller ---
    Route::get('/settings/notifications', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'index'])->name('admin.notifications.index');
    Route::get('/settings/message-templates', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'templates'])->name('admin.notifications.templates');
    Route::put('/settings/message-templates/payment-info', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'updatePaymentInfo'])->name('admin.notifications.payment_info');
    Route::put('/settings/message-templates/{event}', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'updateTemplate'])->name('admin.notifications.template');
    Route::put('/settings/notifications/events', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'updateEvents'])->name('admin.notifications.events');
    Route::put('/settings/notifications/channels/{channel}', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'updateChannel'])->name('admin.notifications.channel');
    Route::post('/settings/notifications/test/{channel}', [\App\Http\Controllers\Admin\NotificationSettingsController::class, 'test'])->name('admin.notifications.test');

    // Broadcast & kirim manual
    Route::get('/broadcast', [\App\Http\Controllers\Admin\BroadcastController::class, 'index'])->name('admin.broadcast.index');
    Route::get('/broadcast/count', [\App\Http\Controllers\Admin\BroadcastController::class, 'count'])->name('admin.broadcast.count');
    Route::post('/broadcast', [\App\Http\Controllers\Admin\BroadcastController::class, 'store'])->middleware('throttle:10,1')->name('admin.broadcast.store');
    Route::post('/broadcast/{broadcast}/cancel', [\App\Http\Controllers\Admin\BroadcastController::class, 'cancel'])->name('admin.broadcast.cancel');
    Route::post('invoices/{id}/notify', [\App\Http\Controllers\Admin\ManualNotificationController::class, 'invoice'])->whereNumber('id')->middleware('throttle:60,1')->name('invoices.notify');
    Route::post('invoices/remind-all', [\App\Http\Controllers\Admin\ManualNotificationController::class, 'bulkReminders'])->middleware('throttle:5,1')->name('invoices.remindAll');
    Route::post('/customers/{customer}/notify', [\App\Http\Controllers\Admin\ManualNotificationController::class, 'customer'])->middleware('throttle:60,1')->name('customers.notify');
    
    // --- MANAJEMEN GAJI (Payroll) ---
    Route::get('/salaries', [AdminSalaryController::class, 'index'])->name('admin.salaries.index');
    Route::post('/salaries/generate', [AdminSalaryController::class, 'generate'])->name('admin.salaries.generate');
    Route::post('/salaries/{id}/pay', [AdminSalaryController::class, 'pay'])->name('admin.salaries.pay');
    Route::patch('/salaries/user/{userId}/update-base', [AdminSalaryController::class, 'updateBaseSalary'])->name('admin.salaries.update-base');

    // --- KEUANGAN (Pemasukan & Pengeluaran) ---
    Route::get('/incomes/create', [IncomeController::class, 'create'])->name('incomes.create');
    Route::post('/incomes', [IncomeController::class, 'store'])->name('incomes.store');
    Route::get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
    Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');

    // --- PELANGGAN (Customers) ---
    Route::get('customers/export', [CustomerController::class, 'export'])->name('customers.export');
    Route::post('customers/import', [CustomerController::class, 'import'])->name('customers.import');
    Route::put('/customers/{customer}/portal-password', [CustomerController::class, 'setPortalPassword'])->name('customers.portal.password');
    Route::post('/customers/{customer}/portal-token', [CustomerController::class, 'resetPortalToken'])->name('customers.portal.reset');
    Route::get('/customers/{customer}/usage', [CustomerController::class, 'usage'])->middleware('throttle:30,1')->name('customers.usage');
    Route::resource('customers', CustomerController::class);
    Route::get('outlets', [\App\Http\Controllers\Admin\OutletController::class, 'index'])->name('outlets.index');
    Route::put('outlets/{customer}/voucher-margin', [\App\Http\Controllers\Admin\OutletController::class, 'updateMargin'])->name('outlets.margin');
    Route::put('outlets/deposits/{deposit}/package', [\App\Http\Controllers\Admin\OutletController::class, 'updatePackage'])->name('outlets.package');

    // --- TAGIHAN (Invoice) ---
    Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('invoices/print', [InvoiceController::class, 'printList'])->name('invoices.printList');
    Route::get('invoices/{id}/print', [InvoiceController::class, 'print'])->name('invoices.print');
    Route::post('invoices/generate', [InvoiceController::class, 'generate'])->name('invoices.generate');
    Route::post('invoices/{id}/paid', [InvoiceController::class, 'markAsPaid'])->name('invoices.paid');
    Route::post('invoices/check-isolir', [InvoiceController::class, 'checkIsolir'])->name('invoices.checkIsolir');
    Route::post('invoices/{id}/renewal/retry', [InvoiceController::class, 'retryRenewal'])->name('invoices.renewal.retry');
    Route::post('invoices/{id}/renewal/resolve', [InvoiceController::class, 'resolveRenewal'])->name('invoices.renewal.resolve');

    // --- LAPORAN & DANA CADANGAN ---
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::post('/reports', [ReportController::class, 'store'])->name('reports.store');
    Route::get('/reports/export-excel', [ReportController::class, 'exportExcel'])->name('reports.export-excel');
    
    Route::get('reports/reserve', [ReportController::class, 'reserve'])->name('reports.reserve');
    Route::post('reports/reserve', [ReportController::class, 'storeUsage'])->name('reports.reserve.store');
    Route::get('reports/reserve/pdf', [ReportController::class, 'exportReservePdf'])->name('reports.reserve.pdf');
    Route::post('/reports/reserve/inject', [ReportController::class, 'storeInjection'])->name('reports.reserve.inject');

    Route::get('reports/history', [ReportController::class, 'history'])->name('reports.history');
    Route::get('reports/history/pdf', [ReportController::class, 'exportHistoryPdf'])->name('reports.history.pdf');
    Route::get('reports/history/excel', [ReportController::class, 'exportHistoryExcel'])->name('reports.history.excel');
    Route::get('reports/vouchers', [ReportController::class, 'vouchers'])->name('reports.vouchers');
    
    // --- KONTROL KEUANGAN ---
    Route::get('finance/cash-closing', [\App\Http\Controllers\Admin\Finance\CashClosingController::class, 'index'])->name('finance.cash.index');
    Route::post('finance/cash-closing', [\App\Http\Controllers\Admin\Finance\CashClosingController::class, 'store'])->name('finance.cash.store');
    Route::get('finance/receivables', [\App\Http\Controllers\Admin\Finance\ReceivableController::class, 'index'])->name('finance.receivables.index');
    Route::get('finance/receivables/print', [\App\Http\Controllers\Admin\Finance\ReceivableController::class, 'print'])->name('finance.receivables.print');
    Route::get('finance/profit-loss', [\App\Http\Controllers\Admin\Finance\ProfitLossController::class, 'index'])->name('finance.pl.index');

    // Hapus Transaksi
    Route::delete('/transactions/{id}', [TransactionController::class, 'destroy'])->name('transactions.destroy');

    // --- PENGATURAN BAGI HASIL (Master Setting) ---
    Route::get('/profit-sharing/settings', [\App\Http\Controllers\Admin\ProfitSharingController::class, 'index'])->name('admin.profit_sharing.index');
    Route::post('/profit-sharing/settings/update', [\App\Http\Controllers\Admin\ProfitSharingController::class, 'updateSettings'])->name('admin.profit_sharing.update_settings');
    Route::post('/profit-sharing/toggle-feature', [\App\Http\Controllers\Admin\ProfitSharingController::class, 'toggleFeature'])->name('admin.profit_sharing.toggle_feature');
    Route::post('/profit-sharing/stakeholders', [\App\Http\Controllers\Admin\ProfitSharingController::class, 'storeStakeholder'])->name('admin.profit_sharing.stakeholder.store');
    Route::put('/profit-sharing/stakeholders/{id}', [\App\Http\Controllers\Admin\ProfitSharingController::class, 'updateStakeholder'])->name('admin.profit_sharing.stakeholder.update');
    Route::delete('/profit-sharing/stakeholders/{id}', [\App\Http\Controllers\Admin\ProfitSharingController::class, 'destroyStakeholder'])->name('admin.profit_sharing.stakeholder.destroy');

    }); // end tenant.role:owner,admin

    // --- JARINGAN (data langsung dari server jaringan tenant) ---
    // Kunci API hanya diatur pemilik (Pengaturan → Server Jaringan). Akses menu per peran:
    //   pemilik & admin : semua, termasuk laporan jaringan & reseller/outlet (saldo/komisi)
    //   teknisi         : layanan, pengguna online, tiket, pemasangan
    //   kolektor        : cek layanan pelanggan
    Route::middleware('network')->prefix('network')->name('network.')->group(function () {
        $n = 'App\\Http\\Controllers\\Network\\';

        Route::middleware('tenant.role:owner,admin')->group(function () use ($n) {
            Route::get('partners', [$n . 'EntityController', 'index'])->name('entities.index');
            Route::get('partners/{id}', [$n . 'EntityController', 'show'])->whereNumber('id')->name('entities.show');
            Route::get('reports', [$n . 'ReportController', 'index'])->name('reports.index');
            Route::get('vouchers', [$n . 'VoucherController', 'index'])->name('vouchers.index');
            Route::get('vouchers/create', [$n . 'VoucherController', 'create'])->name('vouchers.create');
            Route::post('vouchers', [$n . 'VoucherController', 'store'])->name('vouchers.store');
            Route::get('vouchers/print', [$n . 'VoucherController', 'printList'])->name('vouchers.print');
            Route::get('vouchers/batches', [$n . 'VoucherController', 'batches'])->name('vouchers.batches');
            Route::get('vouchers/batches/{batch}', [$n . 'VoucherController', 'showBatch'])->name('vouchers.batches.show');
            Route::get('vouchers/batches/{batch}/print', [$n . 'VoucherController', 'printBatch'])->name('vouchers.batches.print');
            Route::get('vouchers/{code}', [$n . 'VoucherController', 'show'])->name('vouchers.show');
            Route::put('vouchers/{code}/status', [$n . 'VoucherController', 'updateStatus'])->name('vouchers.status');
        });

        Route::middleware('tenant.role:owner,admin,teknisi')->group(function () use ($n) {
            Route::get('online', [$n . 'ServiceController', 'online'])->name('online.index');
            Route::post('online/{username}/disconnect', [$n . 'ServiceController', 'disconnect'])->name('online.disconnect');

            Route::get('tickets', [$n . 'TicketController', 'index'])->name('tickets.index');
            Route::get('tickets/create', [$n . 'TicketController', 'create'])->name('tickets.create');
            Route::post('tickets', [$n . 'TicketController', 'store'])->name('tickets.store');
            Route::get('tickets/{id}', [$n . 'TicketController', 'show'])->whereNumber('id')->name('tickets.show');
            Route::post('tickets/{id}/reply', [$n . 'TicketController', 'reply'])->whereNumber('id')->name('tickets.reply');

            Route::get('installations', [$n . 'InstallationController', 'index'])->name('installations.index');
            Route::get('installations/create', [$n . 'InstallationController', 'create'])->name('installations.create');
            Route::post('installations', [$n . 'InstallationController', 'store'])->name('installations.store');
            Route::get('installations/{id}', [$n . 'InstallationController', 'show'])->whereNumber('id')->name('installations.show');
        });

        Route::middleware('tenant.role:owner,admin,teknisi,kolektor')->group(function () use ($n) {
            Route::get('services', [$n . 'ServiceController', 'index'])->name('services.index');
        });
    });

});

require __DIR__.'/auth.php';
