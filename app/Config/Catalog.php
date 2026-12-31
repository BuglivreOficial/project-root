<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Parâmetros do catálogo de mangás: exclusão agendada, uploads de imagem e CBZ.
 * Todos os limites podem ser ajustados por ambiente (.env) sem mudar código.
 */
class Catalog extends BaseConfig
{
    /** Dias padrão até a exclusão definitiva depois do soft delete. */
    public int $purgeDays = 30;

    /** Paginação das listagens. */
    public int $defaultLimit = 20;
    public int $maxLimit     = 100;

    /** Imagens (capa e páginas): tamanho máximo em bytes e tipos aceitos. */
    public int $imageMaxSize = 10 * 1024 * 1024; // 10 MB

    /** @var list<string> */
    public array $imageMimes = ['image/jpeg', 'image/png', 'image/webp'];

    /** CBZ: limites de arquivo, páginas e total extraído. */
    public int $cbzMaxSize          = 200 * 1024 * 1024; // 200 MB
    public int $cbzMaxPages         = 500;
    public int $cbzMaxExtractedSize = 500 * 1024 * 1024; // 500 MB
}
