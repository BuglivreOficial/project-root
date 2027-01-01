<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Libraries\NexusCatalog;
use App\Libraries\NexusException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Consulta ao catálogo do nexustoons, para o app admin não precisar da chave.
 */
class Nexus extends ApiController
{
    public function search(): ResponseInterface
    {
        $term = $this->searchTerm();

        if ($term === '') {
            return $this->failValidationErrors(['search' => 'Informe o nome do mangá.']);
        }

        return $this->answer(static fn (NexusCatalog $nexus): array => $nexus->search($term));
    }

    public function show(int $id): ResponseInterface
    {
        return $this->answer(static fn (NexusCatalog $nexus): array => $nexus->find($id));
    }

    /** @param callable(NexusCatalog): array<mixed> $query */
    private function answer(callable $query): ResponseInterface
    {
        try {
            return $this->respond(['data' => $query(new NexusCatalog(config('Nexus')))]);
        } catch (NexusException $e) {
            if ($e->retryAfter !== null) {
                $this->response->setHeader('Retry-After', (string) $e->retryAfter);
            }

            return $this->fail($e->getMessage(), $e->getCode());
        }
    }
}
