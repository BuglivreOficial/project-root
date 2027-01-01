<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Models\CollectionModel;
use App\Models\MangaModel;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Model;

/**
 * Recurso "collections": mangás separados ligados em uma ordem de leitura.
 * Veja TaxonomyController para as regras comuns (nome único, lixeira...).
 */
class Collection extends TaxonomyController
{
    private const MAX_MANGAS = 200;

    protected string $modelClass = CollectionModel::class;

    protected array $extraRules = [
        'description' => 'permit_empty|string|max_length[255]',
    ];

    /**
     * Troca a lista inteira de mangás; a ordem enviada é a ordem de leitura.
     */
    public function setMangas(int $id): ResponseInterface
    {
        if ($this->model()->find($id) === null) {
            return $this->failNotFound('Registro não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $ids = $body['manga_ids'] ?? null;

        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::MAX_MANGAS) {
            return $this->failValidationErrors(['manga_ids' => 'manga_ids deve ser uma lista de até ' . self::MAX_MANGAS . ' ids.']);
        }

        foreach ($ids as $mangaId) {
            if (! is_int($mangaId) || $mangaId < 1) {
                return $this->failValidationErrors(['manga_ids' => 'Cada mangá deve ser um id válido.']);
            }
        }

        if (count($ids) !== count(array_unique($ids))) {
            return $this->failValidationErrors(['manga_ids' => 'Não repita mangás.']);
        }

        if ($ids !== [] && (new MangaModel())->whereIn('id', $ids)->countAllResults() !== count($ids)) {
            return $this->failValidationErrors(['manga_ids' => 'Um ou mais mangás não existem ou estão na lixeira.']);
        }

        $db = db_connect();
        $db->transStart();
        $ids = $this->keepTrashed($id, $ids);
        $db->table('collection_mangas')->where('collection_id', $id)->delete();

        if ($ids !== []) {
            $rows = [];
            foreach ($ids as $index => $mangaId) {
                $rows[] = ['collection_id' => $id, 'manga_id' => $mangaId, 'position' => $index + 1];
            }
            $db->table('collection_mangas')->insertBatch($rows);
        }

        $db->transComplete();

        if (! $db->transStatus()) {
            return $this->failServerError('Não foi possível salvar a coleção.');
        }

        return $this->respond(['data' => $this->detail($this->model()->find($id))]);
    }

    /**
     * Recoloca na nova ordem os mangás que estão na lixeira, cada um depois do vizinho que vinha
     * antes dele: quem manda a lista não os vê, e eles precisam voltar ao lugar se forem restaurados.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function keepTrashed(int $id, array $ids): array
    {
        $rows = db_connect()->table('collection_mangas cm')->select('cm.manga_id, m.deleted_at')
            ->join('mangas m', 'm.id = cm.manga_id')->where('cm.collection_id', $id)
            ->orderBy('cm.position')->orderBy('cm.manga_id')->get()->getResultArray();
        $previous = null;

        foreach ($rows as $row) {
            $mangaId = (int) $row['manga_id'];

            if ($row['deleted_at'] !== null) {
                $index = $previous === null ? 0 : array_search($previous, $ids, true) + 1;
                array_splice($ids, $index, 0, [$mangaId]);
            }
            if (in_array($mangaId, $ids, true)) {
                $previous = $mangaId;
            }
        }

        return $ids;
    }

    /**
     * Acrescenta um mangá no fim da coleção: é a continuação que acabou de sair.
     */
    public function addManga(int $id): ResponseInterface
    {
        if ($this->model()->find($id) === null) {
            return $this->failNotFound('Registro não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $mangaId = $body['manga_id'] ?? null;

        if (! is_int($mangaId) || (new MangaModel())->find($mangaId) === null) {
            return $this->failValidationErrors(['manga_id' => 'O mangá não existe ou está na lixeira.']);
        }

        $links = db_connect()->table('collection_mangas');

        if ($links->where(['collection_id' => $id, 'manga_id' => $mangaId])->countAllResults() > 0) {
            return $this->respond(['data' => $this->detail($this->model()->find($id))]);
        }

        if ($links->where('collection_id', $id)->countAllResults() >= self::MAX_MANGAS) {
            return $this->failValidationErrors(['manga_id' => 'A coleção já tem ' . self::MAX_MANGAS . ' mangás.']);
        }

        $last = $links->selectMax('position', 'last')->where('collection_id', $id)->get()->getRow()->last;
        $links->insert(['collection_id' => $id, 'manga_id' => $mangaId, 'position' => (int) $last + 1]);

        return $this->respondCreated(['data' => $this->detail($this->model()->find($id))]);
    }

    /**
     * Tira um mangá da coleção; o mangá continua no catálogo.
     */
    public function removeManga(int $id, int $mangaId): ResponseInterface
    {
        $row = $this->model()->find($id);

        if ($row === null) {
            return $this->failNotFound('Registro não encontrado.');
        }

        db_connect()->table('collection_mangas')->where(['collection_id' => $id, 'manga_id' => $mangaId])->delete();

        return $this->respond(['data' => $this->detail($row)]);
    }

    /**
     * Leitores não veem coleções sem nenhum mangá visível para eles: nem o nome aparece.
     */
    protected function visibleModel(): Model
    {
        $model = $this->model();

        if ($this->isManager()) {
            return $model;
        }

        return $model->where(
            $this->sql('id IN (SELECT cm.collection_id FROM {collection_mangas} cm JOIN {mangas} m ON m.id = cm.manga_id'
                . ' WHERE m.deleted_at IS NULL' . ($this->canViewAdult() ? '' : ' AND m.adult = 0') . ')'),
            null,
            false,
        );
    }

    protected function decorate(array $rows): array
    {
        $parts = $this->collectionParts(array_column($rows, 'id'));

        return array_map(static function (array $row) use ($parts): array {
            $mangas = $parts[(int) $row['id']] ?? [];

            return array_merge($row, [
                'id'           => (int) $row['id'],
                'mangas_count' => count($mangas),
                'cover'        => $mangas[0]['cover'] ?? null,
                'cover_url'    => $mangas[0]['cover_url'] ?? null,
            ]);
        }, $rows);
    }

    protected function detail(array $row): array
    {
        $id = (int) $row['id'];

        return $this->decorate([$row])[0] + ['mangas' => $this->collectionParts([$id])[$id] ?? []];
    }
}
