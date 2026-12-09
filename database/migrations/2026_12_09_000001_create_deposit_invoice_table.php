<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cegah pembayaran dobel: satu tagihan (pelanggan + periode) hanya boleh "dipegang" oleh
 * satu setoran yang masih berlaku (menunggu konfirmasi / diterima). Dijaga UNIQUE(invoice_id)
 * di database, jadi dua kolektor yang menyimpan bersamaan tetap tidak bisa sama-sama masuk.
 * Satu setoran boleh melunasi beberapa bulan sekaligus (1, 3, 6, 12 bulan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->unsignedTinyInteger('months')->default(1)->after('invoice_id');
        });

        Schema::create('deposit_invoice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deposit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 15, 2)->default(0); // bagian setoran untuk tagihan ini
            $table->timestamps();

            $table->unique('invoice_id');
        });

        // Setoran lama yang masih berlaku ikut memegang tagihannya (yang pertama menang bila sudah dobel)
        $rows = DB::table('deposits')
            ->join('invoices', 'invoices.id', '=', 'deposits.invoice_id')
            ->whereIn('deposits.status', ['pending', 'approved'])
            ->orderBy('deposits.id')
            ->get(['deposits.id', 'deposits.invoice_id', 'deposits.amount']);

        $now = now();
        foreach ($rows as $row) {
            DB::table('deposit_invoice')->insertOrIgnore([
                'deposit_id' => $row->id,
                'invoice_id' => $row->invoice_id,
                'amount' => $row->amount,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_invoice');

        Schema::table('deposits', function (Blueprint $table) {
            $table->dropColumn('months');
        });
    }
};
