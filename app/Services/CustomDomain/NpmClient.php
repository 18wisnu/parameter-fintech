<?php

namespace App\Services\CustomDomain;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Klien API Nginx Proxy Manager: membuat / menghapus proxy host + sertifikat Let's Encrypt. */
class NpmClient
{
    private array $cfg;

    public function __construct()
    {
        $this->cfg = (array) config('netbill.custom_domain');
    }

    public function configured(): bool
    {
        return filled($this->cfg['npm_url'] ?? null) && filled($this->cfg['npm_email'] ?? null)
            && filled($this->cfg['npm_password'] ?? null) && filled($this->cfg['forward_host'] ?? null)
            && filled($this->cfg['letsencrypt_email'] ?? null);
    }

    private function url(string $path): string
    {
        return rtrim($this->cfg['npm_url'], '/') . '/api/' . ltrim($path, '/');
    }

    private function token(bool $fresh = false): string
    {
        if ($fresh) {
            Cache::forget('npm-token');
        }

        return Cache::remember('npm-token', now()->addMinutes(50), function () {
            $res = Http::timeout(20)->acceptJson()->post($this->url('tokens'), [
                'identity' => $this->cfg['npm_email'],
                'secret' => $this->cfg['npm_password'],
            ]);
            if (!$res->successful() || !$res->json('token')) {
                throw new RuntimeException('Login ke Nginx Proxy Manager gagal (HTTP ' . $res->status() . ').');
            }

            return $res->json('token');
        });
    }

    private function request(string $method, string $path, array $body = [], int $timeout = 30)
    {
        $send = fn (bool $fresh) => Http::timeout($timeout)->acceptJson()->withToken($this->token($fresh))
            ->send($method, $this->url($path), $body ? ['json' => $body] : []);

        $res = $send(false);
        if ($res->status() === 401) {
            $res = $send(true);
        }

        return $res;
    }

    private static function error($res): string
    {
        return $res->json('error.message') ?? $res->json('message') ?? ('HTTP ' . $res->status());
    }

    /** Proxy host baru + sertifikat Let's Encrypt (NPM menerbitkannya langsung; butuh DNS sudah mengarah). */
    public function createProxyHost(string $domain): array
    {
        $res = $this->request('POST', 'nginx/proxy-hosts', [
            'domain_names' => [$domain],
            'forward_scheme' => 'http',
            'forward_host' => $this->cfg['forward_host'],
            'forward_port' => (int) $this->cfg['forward_port'],
            'access_list_id' => 0,
            'certificate_id' => 'new',
            'ssl_forced' => true,
            'http2_support' => true,
            'hsts_enabled' => false,
            'hsts_subdomains' => false,
            'block_exploits' => true,
            'caching_enabled' => false,
            'allow_websocket_upgrade' => false,
            'advanced_config' => '',
            'locations' => [],
            'meta' => [
                'letsencrypt_agree' => true,
                'letsencrypt_email' => $this->cfg['letsencrypt_email'],
                'dns_challenge' => false,
            ],
        ], 180);

        if (!$res->successful()) {
            throw new RuntimeException('Nginx Proxy Manager: ' . self::error($res));
        }

        return ['host_id' => (int) $res->json('id'), 'cert_id' => (int) $res->json('certificate_id') ?: null];
    }

    /** Hapus proxy host & sertifikatnya. Yang sudah tidak ada dianggap beres. */
    public function deleteProxyHost(?int $hostId, ?int $certId): void
    {
        if ($hostId) {
            $res = $this->request('DELETE', "nginx/proxy-hosts/{$hostId}");
            if (!$res->successful() && $res->status() !== 404) {
                throw new RuntimeException('Nginx Proxy Manager: ' . self::error($res));
            }
        }
        if ($certId) {
            $res = $this->request('DELETE', "nginx/certificates/{$certId}");
            if (!$res->successful() && $res->status() !== 404) {
                throw new RuntimeException('Nginx Proxy Manager (sertifikat): ' . self::error($res));
            }
        }
    }
}
