<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Banner gambar yang ikut dikirim bersama pesan (URL publik)
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->string('image', 500)->nullable()->after('message');
        });
    }

    public function down(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};
