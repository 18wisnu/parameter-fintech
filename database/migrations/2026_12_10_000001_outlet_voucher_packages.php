<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paket voucher outlet: outlet membeli voucher gelondongan (mis. 200 voucher Rp400.000),
 * sedangkan server jaringan baru mencatat harga voucher saat voucher dipakai.
 * - deposits: isi paket yang dibayar (jumlah voucher & harga jual satuan) supaya selisih
 *   nilai voucher dengan harga paket bisa dihitung.
 * - customers (outlet): aturan keuntungan outlet per voucher, persen atau rupiah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->unsignedInteger('voucher_qty')->nullable()->after('months');
            $table->decimal('voucher_unit_price', 15, 2)->nullable()->after('voucher_qty');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('voucher_margin_type', 10)->nullable()->after('mixradius_entity_id'); // percent | rupiah
            $table->decimal('voucher_margin_value', 15, 2)->nullable()->after('voucher_margin_type');
            $table->decimal('voucher_unit_price', 15, 2)->nullable()->after('voucher_margin_value'); // harga jual satuan yang biasa dibeli
        });
    }

    public function down(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->dropColumn(['voucher_qty', 'voucher_unit_price']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['voucher_margin_type', 'voucher_margin_value', 'voucher_unit_price']);
        });
    }
};
