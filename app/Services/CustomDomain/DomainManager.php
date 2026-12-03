<?php

namespace App\Services\CustomDomain;

use App\Models\Business;
use RuntimeException;

/** Alur domain sendiri: simpan → cek DNS → pasang di NPM (lewat queue) → aktif / gagal. */
class DomainManager
{
    public function __construct(private NpmClient $npm)
    {
    }

    public static function mainHost(): string
    {
        return strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
    }

    /** "https://Tagihan.Contoh.com/" → "tagihan.contoh.com"; null bila bukan nama domain yang sah. */
    public static function normalize(?string $input): ?string
    {
        $d = strtolower(trim((string) $input));
        $d = preg_replace('#^[a-z]+://#', '', $d);
        $d = rtrim(explode('/', $d)[0], '.');

        $valid = strlen($d) <= 253
            && preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d)
            && $d !== self::mainHost()
            && !str_ends_with($d, '.' . self::mainHost());

        return $valid ? $d : null;
    }

    /** Alamat tujuan DNS yang harus dipakai pelanggan. */
    public static function targets(): array
    {
        $cfg = (array) config('netbill.custom_domain');

        return ['ip' => $cfg['target_ip'] ?? null, 'cname' => ($cfg['cname'] ?? null) ?: self::mainHost()];
    }

    /** DNS domain sudah mengarah ke server ini (A ke IP tujuan, atau CNAME ke domain utama)? */
    public function dnsPointsHere(string $domain): bool
    {
        $targets = self::targets();
        $want = array_filter([$targets['ip']]);
        if ($targets['cname']) {
            $want = array_merge($want, $this->resolve($targets['cname']));
        }

        return $want && array_intersect($this->resolve($domain), $want);
    }

    protected function resolve(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }

    /** Dipanggil job: pasang proxy host + sertifikat. */
    public function provision(Business $business): void
    {
        $domain = $business->custom_domain;
        if (!$domain) {
            return;
        }

        try {
            if (!$this->npm->configured()) {
                throw new RuntimeException('Pemasangan otomatis belum dikonfigurasi oleh pengelola NetBill.');
            }
            if (!$this->dnsPointsHere($domain)) {
                throw new RuntimeException('DNS ' . $domain . ' belum mengarah ke server NetBill.');
            }

            // Pasangan lama (mis. percobaan gagal sebelumnya) dibersihkan dulu
            $this->npm->deleteProxyHost($business->domain_npm_host_id, $business->domain_npm_cert_id);
            $ids = $this->npm->createProxyHost($domain);

            $business->forceFill([
                'domain_status' => 'active', 'domain_error' => null, 'domain_verified_at' => now(),
                'domain_npm_host_id' => $ids['host_id'], 'domain_npm_cert_id' => $ids['cert_id'],
            ])->save();
        } catch (\Throwable $e) {
            $business->forceFill(['domain_status' => 'failed', 'domain_error' => mb_substr($e->getMessage(), 0, 500)])->save();
        }
    }

    /** Lepas domain dari usaha dan hapus dari NPM. */
    public function remove(Business $business): void
    {
        if ($business->domain_npm_host_id || $business->domain_npm_cert_id) {
            $this->npm->deleteProxyHost($business->domain_npm_host_id, $business->domain_npm_cert_id);
        }

        $business->forceFill([
            'custom_domain' => null, 'domain_status' => null, 'domain_error' => null, 'domain_verified_at' => null,
            'domain_npm_host_id' => null, 'domain_npm_cert_id' => null,
        ])->save();
    }
}
