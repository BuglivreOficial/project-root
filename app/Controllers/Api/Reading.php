<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Models\ReadingHistoryModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Leitura do usuário autenticado: contagem de views, progresso e histórico.
 */
class Reading extends ApiController
{
    /** Conta a view do capítulo, no máximo uma por usuário e por dia. */
    public function view(int $chapterId): ResponseInterface
    {
        $chapter = $this->activeChapter($chapterId);

        if ($chapter === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $db = db_connect();
        $db->transStart();
        $db->table('chapter_views')->ignore(true)->insert([
            'user_id'    => auth()->id(),
            'manga_id'   => $chapter['manga_id'],
            'chapter_id' => $chapterId,
            'viewed_on'  => date('Y-m-d'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $counted = $db->affectedRows() > 0;

        if ($counted) {
            $db->table('chapters')->where('id', $chapterId)->set('views', 'views + 1', false)->update();
            $db->table('mangas')->where('id', $chapter['manga_id'])->set('views', 'views + 1', false)->update();
        }
        $db->transComplete();

        if (! $db->transStatus()) {
            return $this->failServerError('Não foi possível registrar a view.');
        }

        return $this->respond(['data' => [
            'counted' => $counted,
            'views'   => (int) $chapter['views'] + ($counted ? 1 : 0),
        ]]);
    }

    /** Salva em que página o usuário está. */
    public function progress(int $chapterId): ResponseInterface
    {
        $chapter = $this->activeChapter($chapterId);

        if ($chapter === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $page = filter_var($body['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);

        if ($page === false) {
            return $this->failValidationErrors(['page' => 'Informe o número da página.']);
        }

        $row = [
            'user_id'    => auth()->id(),
            'manga_id'   => $chapter['manga_id'],
            'chapter_id' => $chapterId,
            'page'       => $page,
            'read_at'    => date('Y-m-d H:i:s'),
        ];
        db_connect()->table('reading_history')->onConstraint(['user_id', 'chapter_id'])->upsert($row);

        return $this->respond(['data' => ['chapter_id' => $chapterId, 'page' => $page]]);
    }

    /** Um item por mangá, com o último capítulo lido, do mais recente para o mais antigo. */
    public function history(): ResponseInterface
    {
        // Antes de montar a consulta: conferir o grupo faz outra, que apagaria os apelidos das tabelas
        $adult   = $this->canViewAdult();
        $perPage = $this->perPage();
        $model   = (new ReadingHistoryModel())
            ->select('reading_history.*, c.number, c.title, m.cover, n.name')
            ->select($this->sql('(SELECT COUNT(*) FROM {pages} p WHERE p.chapter_id = {reading_history}.chapter_id) AS pages_count'), false)
            ->join('chapters c', 'c.id = reading_history.chapter_id AND c.deleted_at IS NULL')
            ->join('mangas m', 'm.id = reading_history.manga_id AND m.deleted_at IS NULL')
            ->join('manga_names n', 'n.manga_id = m.id AND n.is_primary = 1', 'left')
            ->where('reading_history.user_id', auth()->id())
            ->where($this->sql('NOT EXISTS (SELECT 1 FROM {reading_history} h'
                . ' JOIN {chapters} hc ON hc.id = h.chapter_id AND hc.deleted_at IS NULL'
                . ' WHERE h.user_id = {reading_history}.user_id AND h.manga_id = {reading_history}.manga_id'
                . ' AND (h.read_at > {reading_history}.read_at'
                . ' OR (h.read_at = {reading_history}.read_at AND h.id > {reading_history}.id)))'), null, false)
            ->orderBy('reading_history.read_at', 'DESC')
            ->orderBy('reading_history.id', 'DESC');

        if (! $adult) {
            $model->where('m.adult', 0);
        }

        $rows = $model->paginate($perPage);

        return $this->respond([
            'data' => array_map(fn (array $row): array => [
                'manga_id'       => (int) $row['manga_id'],
                'manga_name'     => $row['name'],
                'cover'          => $this->mediaFields($row['cover'])[0],
                'chapter_id'     => (int) $row['chapter_id'],
                'chapter_number' => (string) $row['number'],
                'chapter_title'  => $row['title'],
                'page'           => (int) $row['page'],
                'pages_count'    => (int) $row['pages_count'],
                'read_at'        => $this->isoDate($row['read_at']),
            ], $rows),
            'pager' => $this->pagerInfo($model, $perPage),
        ]);
    }

    public function clear(): ResponseInterface
    {
        (new ReadingHistoryModel())->where('user_id', auth()->id())->delete();

        return $this->respondDeleted(['message' => 'Histórico apagado.']);
    }

    public function remove(int $mangaId): ResponseInterface
    {
        (new ReadingHistoryModel())->where('user_id', auth()->id())->where('manga_id', $mangaId)->delete();

        return $this->respondDeleted(['manga_id' => $mangaId]);
    }
}
