<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu paket outlet bisa berisi beberapa jenis voucher dengan harga berbeda
 * (mis. 3.000, 20.000, bulanan). Isi paket pindah ke baris per jenis voucher.
 * Kolom lama deposits.voucher_qty / voucher_unit_price disalin ke sini lalu tidak dipakai lagi
 * (dibiarkan supaya rollback aman).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_voucher_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deposit_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable(); // paket hotspot di server, bila dipilih dari daftar
            $table->string('product_name')->nullable();
            $table->unsignedInteger('qty');
            $table->decimal('unit_price', 15, 2); // harga jual 1 voucher (nilai saat dipakai)
            $table->timestamps();
        });

        $now = now();
        DB::table('deposits')->whereNotNull('voucher_qty')->where('voucher_qty', '>', 0)->where('voucher_unit_price', '>', 0)
            ->orderBy('id')->each(function ($d) use ($now) {
                DB::table('deposit_voucher_lines')->insert([
                    'deposit_id' => $d->id, 'product_name' => null, 'qty' => $d->voucher_qty,
                    'unit_price' => $d->voucher_unit_price, 'created_at' => $now, 'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_voucher_lines');
    }
};
