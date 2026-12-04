<?php

namespace App\Support;

use RuntimeException;

/**
 * Penjaga alamat tujuan yang diisi pemilik usaha (gateway WhatsApp, SMTP, server jaringan).
 * Mencegah server NetBill dipakai untuk mengakses jaringan internal (SSRF):
 *  - loopback, link-local (169.254.x / metadata cloud), 0.0.0.0 & alamat cadangan: selalu ditolak;
 *  - jaringan privat (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7): hanya untuk usaha yang
 *    diizinkan superadmin (Platform → usaha → "Izinkan jaringan lokal").
 * Alamat di-resolve sekali lalu dikunci (CURLOPT_RESOLVE) supaya tidak bisa diakali DNS rebinding.
 */
class NetworkGuard
{
    /** Pengganti resolver DNS (dipakai di tes). fn(string $host): string[] */
    public static $resolver = null;

    /**
     * Opsi Guzzle untuk URL ini (IP dikunci). Melempar RuntimeException bila tujuan tidak diizinkan.
     */
    public static function httpOptions(string $url, bool $allowPrivate): array
    {
        [$host, $ip] = self::check($url, $allowPrivate);
        if ($host === $ip) {
            return []; // URL sudah berupa IP
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80);
        $pin = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pin}"]]];
    }

    /**
     * Periksa URL atau nama host. Mengembalikan [host, ip yang dipakai].
     */
    public static function check(string $urlOrHost, bool $allowPrivate): array
    {
        $host = str_contains($urlOrHost, '://') ? (string) parse_url($urlOrHost, PHP_URL_HOST) : $urlOrHost;
        $host = strtolower(trim($host, '[] '));
        if ($host === '') {
            throw new RuntimeException('Alamat tidak valid.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if (!$ips) {
            throw new RuntimeException("Alamat {$host} tidak ditemukan (DNS).");
        }
        foreach ($ips as $ip) {
            $kind = self::classify($ip);
            if ($kind === 'blocked') {
                throw new RuntimeException("Alamat {$host} ({$ip}) tidak diizinkan.");
            }
            if ($kind === 'private' && !$allowPrivate) {
                throw new RuntimeException("Alamat {$host} ({$ip}) adalah jaringan lokal. Gunakan alamat publik, atau minta pengelola NetBill mengizinkan jaringan lokal untuk usaha ini.");
            }
        }

        return [$host, $ips[0]];
    }

    /** Apakah URL/host ini mengarah ke jaringan privat? (tanpa melempar) */
    public static function isPrivate(?string $urlOrHost): bool
    {
        if (blank($urlOrHost)) {
            return false;
        }
        try {
            self::check($urlOrHost, false);

            return false;
        } catch (RuntimeException $e) {
            return str_contains($e->getMessage(), 'jaringan lokal');
        }
    }

    /** 'public' | 'private' | 'blocked' */
    public static function classify(string $ip): string
    {
        // IPv4 yang dibungkus IPv6 (::ffff:10.0.0.1) dinilai sebagai IPv4-nya
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return 'blocked';
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE)) {
            return 'blocked'; // 0/8, 127/8, 169.254/16, 240/4, ::1, ::, fe80::/10 …
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if (($long & 0xFF000000) === 0x7F000000 || ($long & 0xFFFF0000) === 0xA9FE0000 || ($long & 0xFF000000) === 0) {
                return 'blocked';
            }
            if (($long & 0xFFC00000) === 0x64400000) {
                return 'private'; // 100.64.0.0/10 (CGNAT / Tailscale)
            }
        } elseif (preg_match('/^fe[89ab]/i', $ip) || $ip === '::1' || $ip === '::') {
            return 'blocked';
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE)) {
            return 'private';
        }

        return 'public';
    }

    private static function resolve(string $host): array
    {
        if (self::$resolver) {
            return array_values((array) (self::$resolver)($host));
        }
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $r) {
            if (!empty($r['ip'])) {
                $ips[] = $r['ip'];
            } elseif (!empty($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        if (!$ips) {
            $ips = @gethostbynamel($host) ?: [];
        }

        // IPv4 dulu (sama dengan pilihan umum curl)
        usort($ips, fn ($a, $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return array_values(array_unique($ips));
    }
}
