<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Catálogo API do nexustoons. A chave fica só no .env (NEXUS_CLIENT_ID e NEXUS_CLIENT_SECRET).
 */
class Nexus extends BaseConfig
{
    public string $baseUrl = 'https://nexustoons.com/api/v1/catalogo';

    /** Segundos de espera por resposta. */
    public int $timeout = 15;

    public string $clientId     = '';
    public string $clientSecret = '';

    public function __construct()
    {
        parent::__construct();

        $this->clientId     = trim((string) env('NEXUS_CLIENT_ID', $this->clientId));
        $this->clientSecret = trim((string) env('NEXUS_CLIENT_SECRET', $this->clientSecret));
    }
}
