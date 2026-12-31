<?php

declare(strict_types=1);

namespace App\Traits;

use App\Libraries\MediaStorage;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\I18n\Time;

/**
 * Ajudantes comuns a todos os controladores do catálogo:
 * paginação, busca/ordenação, leitura do corpo da requisição e purge_at.
 */
trait CatalogHelpers
{
    /**
     * Limite de itens por página (?limit=), entre 1 e o máximo da config.
     */
    protected function perPage(): int
    {
        $config = config('Catalog');
        $limit  = $this->request->getGet('limit');
        $limit  = (is_string($limit) && ctype_digit($limit)) ? (int) $limit : $config->defaultLimit;

        return max(1, min($limit, $config->maxLimit));
    }

    /**
     * Termo de busca (?search=). Ignora arrays e limita o tamanho.
     */
    protected function searchTerm(): string
    {
        $search = $this->request->getGet('search');

        return is_string($search) ? mb_substr(trim($search), 0, 100) : '';
    }

    /**
     * Campo de ordenação permitido (?sort=).
     *
     * @param list<string> $sortable
     */
    protected function sortField(array $sortable, string $default): string
    {
        $sort = $this->request->getGet('sort');

        return (is_string($sort) && in_array($sort, $sortable, true)) ? $sort : $default;
    }

    /**
     * Direção da ordenação (?order=asc|desc). Qualquer outro valor vira ASC.
     */
    protected function sortOrder(): string
    {
        $order = $this->request->getGet('order');

        return (is_string($order) && strtolower($order) === 'desc') ? 'DESC' : 'ASC';
    }

    /**
     * Bloco de paginação para a resposta.
     *
     * @param object $model Model já paginado (expõe ->pager).
     */
    protected function pagerInfo($model, int $perPage): array
    {
        return [
            'currentPage' => $model->pager->getCurrentPage(),
            'perPage'     => $perPage,
            'total'       => $model->pager->getTotal(),
            'pageCount'   => $model->pager->getPageCount(),
        ];
    }

    /**
     * Lê um valor da query string, do POST ou do corpo JSON.
     */
    protected function requestValue(string $key): mixed
    {
        if ($this->request->is('json')) {
            try {
                $json = $this->request->getJSON(true);
            } catch (HTTPException) {
                $json = null;
            }

            if (is_array($json) && array_key_exists($key, $json)) {
                return $json[$key];
            }
        }

        $post = $this->request->getPost($key);
        if ($post !== null) {
            return $post;
        }

        return $this->request->getGet($key);
    }

    /**
     * Lê o corpo da requisição como array. Devolve null quando o JSON é inválido.
     * Aceita JSON, formulário e multipart (inclusive PATCH/PUT via "_method").
     */
    protected function bodyArray(): ?array
    {
        if ($this->request->is('json')) {
            try {
                $data = $this->request->getJSON(true);
            } catch (HTTPException) {
                return null;
            }

            return is_array($data) ? $data : null;
        }

        $post = $this->request->getPost();
        if (is_array($post) && $post !== []) {
            return $post;
        }

        $raw = $this->request->getRawInput();

        return is_array($raw) ? $raw : [];
    }

    /**
     * Separa um campo de mídia guardado (caminho local ou URL https) em
     * (URL de exibição, URL externa).
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function mediaFields(?string $value): array
    {
        if ($value === null || $value === '') {
            return [null, null];
        }

        if (str_starts_with($value, 'http')) {
            return [$value, $value];
        }

        return [(new MediaStorage())->url($value), null];
    }

    /**
     * Indica se a exclusão definitiva foi confirmada (?confirm=true na query
     * ou no corpo). Obrigatória em todas as rotas de hard delete.
     */
    protected function confirmed(): bool
    {
        return filter_var($this->requestValue('confirm'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Lê "purge_at" do corpo/query. Sem valor, usa o padrão (hoje + purgeDays).
     * Devolve false quando a data informada é inválida ou não é futura.
     */
    protected function resolvePurgeAt(): string|false
    {
        $value = $this->requestValue('purge_at');

        if ($value === null || $value === '') {
            return Time::now()->addDays(config('Catalog')->purgeDays)->format('Y-m-d H:i:s');
        }

        if (! is_string($value)) {
            return false;
        }

        try {
            $time = Time::parse(trim($value));
        } catch (\Throwable) {
            return false;
        }

        if ($time->isBefore(Time::now())) {
            return false;
        }

        return $time->format('Y-m-d H:i:s');
    }
}
