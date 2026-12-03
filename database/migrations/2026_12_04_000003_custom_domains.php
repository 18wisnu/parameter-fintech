<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Domain sendiri untuk Portal Pelanggan (mis. tagihan.rtrwnetku.com).
 * Dipasang otomatis di Nginx Proxy Manager (proxy host + sertifikat Let's Encrypt).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('custom_domain')->nullable()->unique();
            $table->string('domain_status', 20)->nullable(); // pending | provisioning | active | failed
            $table->text('domain_error')->nullable();
            $table->unsignedInteger('domain_npm_host_id')->nullable();
            $table->unsignedInteger('domain_npm_cert_id')->nullable();
            $table->timestamp('domain_verified_at')->nullable();
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('allow_custom_domain')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('plans', fn (Blueprint $t) => $t->dropColumn('allow_custom_domain'));
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropUnique(['custom_domain']);
            $table->dropColumn(['custom_domain', 'domain_status', 'domain_error', 'domain_npm_host_id', 'domain_npm_cert_id', 'domain_verified_at']);
        });
    }
};
