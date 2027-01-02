<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\Exceptions\HTTPException;
use Config\Nexus;

/**
 * Cliente da Catálogo API do nexustoons (https://nexustoons.com/dev/docs/catalogo).
 *
 * Sem o parâmetro "adulto", a Nexus deixa as obras 18+ de fora.
 */
class NexusCatalog
{
    private const SEARCH_LIMIT = 20;
    private const WITH_ADULT   = ['adulto' => 'incluir'];

    /** Muitas chaves erradas seguidas bloqueiam o IP na Nexus; depois de um 401, espera antes de insistir. */
    private const BAD_KEY_WAIT = 300;

    public function __construct(private readonly Nexus $config)
    {
    }

    /** @return list<array<string, mixed>> */
    public function search(string $term, bool $adult = false): array
    {
        $body = $this->get('/obras', ['busca' => $term, 'por_pagina' => self::SEARCH_LIMIT] + ($adult ? self::WITH_ADULT : []));

        return array_map($this->summary(...), array_values(array_filter($body['obras'] ?? [], 'is_array')));
    }

    /** @return array<string, mixed> */
    public function find(int $id, bool $adult = false): array
    {
        $body = $this->get('/obras/' . $id, $adult ? self::WITH_ADULT : []);

        if (! is_array($body['obra'] ?? null)) {
            throw new NexusException('A Nexus respondeu em um formato inesperado.', 502);
        }

        $last = $body['ultimoCapitulo'] ?? null;

        return $this->summary($body['obra']) + [
            'synopsis'     => $body['sinopse'] ?? null,
            'names'        => array_values(array_filter(array_column($body['titulosAlternativos'] ?? [], 'titulo'))),
            'genres'       => array_column($body['generos'] ?? [], 'nome'),
            'external_ids' => [
                'anilist'      => $body['catalogos']['anilist'] ?? null,
                'mangadex'     => $body['catalogos']['mangadex'] ?? null,
                'mangaupdates' => $body['catalogos']['mangaupdates'] ?? null,
                'myanimelist'  => $body['catalogos']['myanimelist'] ?? null,
            ],
            'last_chapter' => is_array($last) && isset($last['numero']) ? [
                'number'       => (string) $last['numero'],
                'published_at' => $last['publicadoEm'] ?? null,
            ] : null,
        ];
    }

    /**
     * @param array<string, mixed> $work
     *
     * @return array<string, mixed>
     */
    private function summary(array $work): array
    {
        return [
            'id'              => (int) ($work['id'] ?? 0),
            'name'            => $work['titulo'] ?? null,
            'type'            => $work['tipo'] ?? null,
            'status'          => $work['status'] ?? null,
            'adult'           => (bool) ($work['adulto'] ?? false),
            'cover_url'       => $work['capa'] ?? null,
            'author'          => $work['autor'] ?? null,
            'year'            => $work['ano'] ?? null,
            'chapters_count'  => $work['capitulos'] ?? null,
            'last_chapter_at' => $work['ultimoCapituloEm'] ?? null,
            'url'             => $work['link'] ?? null,
        ];
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        if ($this->config->clientId === '' || $this->config->clientSecret === '') {
            throw new NexusException('Configure NEXUS_CLIENT_ID e NEXUS_CLIENT_SECRET no .env da API.', 503);
        }

        $badKey = 'nexus_bad_key_' . hash('sha256', $this->config->clientId . ':' . $this->config->clientSecret);

        if (cache($badKey) !== null) {
            throw $this->badKey();
        }

        try {
            $response = service('curlrequest')->request('GET', $this->config->baseUrl . $path, [
                'auth'            => [$this->config->clientId, $this->config->clientSecret, 'basic'],
                'headers'         => ['Accept' => 'application/json'],
                'query'           => $query,
                'timeout'         => $this->config->timeout,
                'connect_timeout' => 5,
                'http_errors'     => false,
            ]);
        } catch (HTTPException $e) {
            log_message('error', 'Nexus: ' . $e->getMessage());

            throw new NexusException('Não foi possível falar com a Nexus.', 502);
        }

        $status = $response->getStatusCode();

        if ($status === 401) {
            cache()->save($badKey, 1, self::BAD_KEY_WAIT);

            throw $this->badKey();
        }

        if ($status === 404) {
            throw new NexusException('Obra não encontrada na Nexus.', 404);
        }

        if ($status === 429) {
            throw new NexusException(
                'Limite de pedidos da Nexus atingido.',
                429,
                max(1, (int) $response->getHeaderLine('Retry-After')),
            );
        }

        $body = json_decode((string) $response->getBody(), true);

        if ($status === 403 && ($body['error'] ?? null) === 'obra_adulta') {
            throw new NexusException('A obra é 18+ e fica fora desta consulta.', 403);
        }

        if ($status !== 200 || ! is_array($body)) {
            log_message('error', "Nexus: resposta {$status} em {$path}");

            throw new NexusException("A Nexus recusou o pedido (código {$status}).", 502);
        }

        return $body;
    }

    /** 502, e não 401: no app, 401 significa que a sessão da própria pessoa acabou. */
    private function badKey(): NexusException
    {
        return new NexusException('A Nexus não aceitou a chave. Confira NEXUS_CLIENT_ID e NEXUS_CLIENT_SECRET; a nova tentativa é liberada em 5 minutos ou ao trocar a chave.', 502);
    }
}
