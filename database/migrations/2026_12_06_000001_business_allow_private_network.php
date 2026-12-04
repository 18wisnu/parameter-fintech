<?php

use App\Models\Business;
use App\Support\NetworkGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Izin memakai alamat jaringan lokal untuk gateway WA / SMTP / server jaringan (diatur superadmin)
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('allow_private_network')->default(false)->after('notification_settings');
        });

        // Usaha yang SUDAH memakai alamat lokal tetap jalan seperti sebelumnya (izin bisa dicabut di Platform)
        Business::query()->each(function (Business $b) {
            try {
                $wa = $b->notification_channels['whatsapp'] ?? [];
                $targets = [
                    in_array($wa['provider'] ?? null, ['mpwa', 'wablas', 'gowa'], true) ? ($wa['url'] ?? null) : null,
                    $b->notification_channels['email']['host'] ?? null,
                    $b->mixradius_base_url,
                ];
            } catch (\Throwable $e) {
                return; // kredensial tidak bisa dibaca: biarkan tanpa izin
            }
            foreach ($targets as $t) {
                if (NetworkGuard::isPrivate($t)) {
                    $b->forceFill(['allow_private_network' => true])->saveQuietly();
                    break;
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('allow_private_network');
        });
    }
};
