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

        return $this->answer(static fn (NexusCatalog $nexus, bool $adult): array => $nexus->search($term, $adult));
    }

    public function show(int $id): ResponseInterface
    {
        return $this->answer(static fn (NexusCatalog $nexus, bool $adult): array => $nexus->find($id, $adult));
    }

    /** @param callable(NexusCatalog, bool): array<mixed> $query */
    private function answer(callable $query): ResponseInterface
    {
        $value = $this->request->getGet('adult');
        $adult = $value === null || $value === '' ? false : $this->boolean($value);

        if ($adult === null) {
            return $this->failValidationErrors(['adult' => 'Use 1 (inclui obras 18+) ou 0 (só livres).']);
        }

        try {
            return $this->respond(['data' => $query(new NexusCatalog(config('Nexus')), $adult)]);
        } catch (NexusException $e) {
            if ($e->retryAfter !== null) {
                $this->response->setHeader('Retry-After', (string) $e->retryAfter);
            }

            return $this->fail($e->getMessage(), $e->getCode());
        }
    }
}
