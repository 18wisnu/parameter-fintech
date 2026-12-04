<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Broadcast: satu pesan ke banyak pelanggan (pengumuman gangguan, maintenance, promo)
        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject', 200)->nullable();   // judul email
            $table->text('message');
            $table->string('image', 500)->nullable();     // banner (disk public)
            $table->json('channels');
            $table->json('filters')->nullable();
            $table->unsignedInteger('recipients')->default(0); // pelanggan terpilih
            $table->unsignedInteger('queued')->default(0);     // pesan yang diantrekan
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });

        Schema::table('notification_logs', function (Blueprint $table) {
            $table->foreignId('broadcast_id')->nullable()->after('event')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('broadcast_id');
        });
        Schema::dropIfExists('broadcasts');
    }
};
