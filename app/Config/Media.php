<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Onde ficam as capas e páginas: "local" (public/uploads) ou "r2" (Cloudflare R2).
 * As chaves ficam só no .env (ver doc/vps-e-r2.md).
 */
class Media extends BaseConfig
{
    public string $driver = 'local';

    /** https://<id da conta>.r2.cloudflarestorage.com */
    public string $endpoint  = '';
    public string $bucket    = '';
    public string $accessKey = '';
    public string $secretKey = '';

    /** Domínio público do bucket (ex.: https://img.exemplo.com). */
    public string $publicUrl = '';

    /** Segundos de espera por arquivo e envios simultâneos. */
    public int $timeout     = 60;
    public int $concurrency = 8;

    public function __construct()
    {
        parent::__construct();

        $this->driver    = strtolower(trim((string) env('MEDIA_DRIVER', $this->driver)));
        $this->endpoint  = rtrim(trim((string) env('R2_ENDPOINT', $this->endpoint)), '/');
        $this->bucket    = trim((string) env('R2_BUCKET', $this->bucket));
        $this->accessKey = trim((string) env('R2_ACCESS_KEY_ID', $this->accessKey));
        $this->secretKey = trim((string) env('R2_SECRET_ACCESS_KEY', $this->secretKey));
        $this->publicUrl = rtrim(trim((string) env('R2_PUBLIC_URL', $this->publicUrl)), '/');
    }
}
