<?php

return [
    // Merek produk & badan usaha pemilik (tampil di footer semua halaman)
    'name' => 'NetBill',
    'tagline' => 'Billing untuk usaha internet kecil-kecilan',
    'company' => env('NETBILL_COMPANY', 'CV. Parameter Digital Inovation'),

    // Masa coba untuk usaha yang baru mendaftar (hari)
    'trial_days' => (int) env('NETBILL_TRIAL_DAYS', 14),

    // Pengingat perpanjangan muncul N hari sebelum langganan berakhir
    'reminder_days' => 7,

    // Batas waktu membayar pesanan langganan (jam)
    'order_expiry_hours' => 72,

    // Payment gateway untuk checkout (null = belum dipasang; metode "QRIS / VA / E-wallet" tampil "segera hadir")
    'gateway' => env('NETBILL_GATEWAY'),

    // Domain sendiri untuk Portal Pelanggan, dipasang otomatis di Nginx Proxy Manager (NPM)
    'custom_domain' => [
        'target_ip' => env('CUSTOM_DOMAIN_TARGET_IP'),       // A record pelanggan diarahkan ke sini (IP publik NPM)
        'cname' => env('CUSTOM_DOMAIN_CNAME'),               // alternatif: CNAME ke domain utama
        'npm_url' => env('NPM_URL'),                          // mis. http://103.133.222.196:81
        'npm_email' => env('NPM_EMAIL'),
        'npm_password' => env('NPM_PASSWORD'),
        'forward_host' => env('CUSTOM_DOMAIN_FORWARD_HOST'),  // upstream yang sama dengan domain utama
        'forward_port' => (int) env('CUSTOM_DOMAIN_FORWARD_PORT', 80),
        'letsencrypt_email' => env('CUSTOM_DOMAIN_LE_EMAIL'),
    ],
];
