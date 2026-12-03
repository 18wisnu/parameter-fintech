<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifikasi otomatis via WhatsApp (Fonnte / Cloud API resmi), Telegram & Email.
 *  - businesses.notification_channels : kredensial kanal (terenkripsi)
 *  - businesses.notification_settings : event yang aktif per kanal + teks pesan
 *  - telegram_chat_id                 : hasil "Hubungkan Telegram" (pelanggan & pegawai per usaha)
 *  - users.phone                      : nomor WhatsApp pegawai
 *  - notification_logs                : antrean & riwayat kirim
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->text('notification_channels')->nullable();
            $table->json('notification_settings')->nullable();
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('telegram_chat_id', 32)->nullable();
        });

        Schema::table('business_user', function (Blueprint $table) {
            $table->string('telegram_chat_id', 32)->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 32)->nullable()->after('email');
        });

        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->string('channel', 20);          // whatsapp | telegram | email
            $table->string('recipient');            // nomor / chat id / email
            $table->string('recipient_name')->nullable();
            $table->string('subject')->nullable();
            $table->text('message');
            $table->string('status', 20)->default('queued'); // queued | sent | failed
            $table->text('error')->nullable();
            $table->string('dedupe_key')->nullable(); // cegah kirim ganda (pengingat harian dsb.)
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
            $table->unique(['business_id', 'dedupe_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('phone'));
        Schema::table('business_user', fn (Blueprint $t) => $t->dropColumn('telegram_chat_id'));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('telegram_chat_id'));
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn(['notification_channels', 'notification_settings']));
    }
};
