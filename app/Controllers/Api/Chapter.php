<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Libraries\MediaStorage;
use App\Models\ChapterModel;
use App\Models\CommentModel;
use App\Models\MangaModel;
use App\Models\PageModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use RuntimeException;

/**
 * Recurso "chapters": capítulos de um mangá.
 * "number" é decimal e único dentro do mangá (inclusive na lixeira).
 */
class Chapter extends ApiController
{
    private const SORTABLE     = ['id', 'number', 'created_at', 'updated_at'];
    private const DEFAULT_SORT = 'number';
    private const MAX_TITLE    = 255;
    private const MAX_NUMBER   = 99999999.99;

    private ?MediaStorage $storage = null;

    // -----------------------------------------------------------------
    // Listagens e detalhes
    // -----------------------------------------------------------------

    public function list(int $mangaId): ResponseInterface
    {
        if ($this->visibleManga($mangaId) === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        return $this->renderList($mangaId, false);
    }

    public function trash(int $mangaId): ResponseInterface
    {
        if ((new MangaModel())->find($mangaId) === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        return $this->renderList($mangaId, true);
    }

    public function show(int $id): ResponseInterface
    {
        $row = $this->activeChapter($id);

        if ($row === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $data                   = $this->present($row);
        $data['pages']          = $this->pages($id);
        $data['previous_id']    = $this->neighbor($row, '<', 'DESC');
        $data['next_id']        = $this->neighbor($row, '>', 'ASC');
        $data['next_part']      = $data['next_id'] === null ? $this->nextPart((int) $row['manga_id']) : null;
        $data['comments_count'] = (new CommentModel())->where('chapter_id', $id)->countAllResults();
        $data['page']           = (int) ($this->readPages([$id])[$id] ?? 1);

        return $this->respond(['data' => $data]);
    }

    // -----------------------------------------------------------------
    // Escrita
    // -----------------------------------------------------------------

    public function create(int $mangaId): ResponseInterface
    {
        if ((new MangaModel())->find($mangaId) === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $data = $this->validateChapter($body, true);

        if ($data instanceof ResponseInterface) {
            return $data;
        }

        $conflict = $this->numberConflict($mangaId, $data['number'], null);
        if ($conflict !== null) {
            return $conflict;
        }

        try {
            $id = (new ChapterModel())->insert(array_merge(['manga_id' => $mangaId], $data));
        } catch (DatabaseException $e) {
            return $this->writeError($e, 'Não foi possível criar o capítulo.');
        }

        if ($id === false) {
            return $this->failServerError('Não foi possível criar o capítulo.');
        }

        return $this->respondCreated(['data' => $this->detail((int) $id)]);
    }

    public function update(int $id): ResponseInterface
    {
        $model = new ChapterModel();
        $row   = $model->find($id);

        if ($row === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $data = $this->validateChapter($body, false);

        if ($data instanceof ResponseInterface) {
            return $data;
        }

        if ($data === []) {
            return $this->fail('Nenhum campo para atualizar.', 400);
        }

        if (isset($data['number'])) {
            $conflict = $this->numberConflict((int) $row['manga_id'], $data['number'], $id);
            if ($conflict !== null) {
                return $conflict;
            }
        }

        try {
            $model->update($id, $data);
        } catch (DatabaseException $e) {
            return $this->writeError($e, 'Não foi possível atualizar o capítulo.');
        }

        return $this->respond(['data' => $this->detail($id)]);
    }

    public function delete(int $id): ResponseInterface
    {
        $model = new ChapterModel();

        if ($model->find($id) === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $purgeAt = $this->resolvePurgeAt();

        if ($purgeAt === false) {
            return $this->failValidationErrors(['purge_at' => 'Informe uma data futura válida (Y-m-d ou Y-m-d H:i:s).']);
        }

        $model->protect(false)->update($id, [
            'deleted_at' => Time::now()->format('Y-m-d H:i:s'),
            'purge_at'   => $purgeAt,
        ]);

        return $this->respondDeleted(['id' => $id, 'purge_at' => $purgeAt]);
    }

    public function restore(int $id): ResponseInterface
    {
        $model = new ChapterModel();
        $row   = $model->onlyDeleted()->find($id);

        if ($row === null) {
            return $this->failNotFound('Capítulo não encontrado na lixeira.');
        }

        $conflict = $this->numberConflict((int) $row['manga_id'], (string) $row['number'], $id);
        if ($conflict !== null) {
            return $conflict;
        }

        $model->protect(false)->update($id, ['deleted_at' => null, 'purge_at' => null]);

        return $this->respond(['data' => $this->detail($id)]);
    }

    public function forceDelete(int $id): ResponseInterface
    {
        $model = new ChapterModel();
        $row   = $model->onlyDeleted()->find($id);

        if ($row === null) {
            return $this->failNotFound('Capítulo não encontrado na lixeira.');
        }

        if (! $this->confirmed()) {
            return $this->fail('Confirme a exclusão definitiva com ?confirm=true.', 400);
        }

        // Arquivos das páginas são apagados junto com o capítulo.
        $files = array_column((new PageModel())->where('chapter_id', $id)->findAll(), 'image');

        $db = db_connect();
        $db->transBegin();

        try {
            $db->table('pages')->where('chapter_id', $id)->delete();
            $model->delete($id, true);
            $db->transCommit();
        } catch (DatabaseException $e) {
            $db->transRollback();

            return $this->writeError($e, 'Não foi possível excluir o capítulo definitivamente.');
        }

        foreach ($files as $path) {
            if (is_string($path) && $path !== '' && ! str_starts_with($path, 'http')) {
                $this->storage()->delete($path);
            }
        }

        return $this->respondDeleted(['id' => $id]);
    }

    // -----------------------------------------------------------------
    // Listagem
    // -----------------------------------------------------------------

    private function renderList(int $mangaId, bool $onlyDeleted): ResponseInterface
    {
        $perPage = $this->perPage();
        $model   = new ChapterModel();

        if ($onlyDeleted) {
            $model->onlyDeleted();
        }

        $model->where('manga_id', $mangaId);
        $model->orderBy($this->sortField(self::SORTABLE, self::DEFAULT_SORT), $this->sortOrder());

        $rows = $model->paginate($perPage);

        return $this->respond([
            'data'  => $this->decorate($rows),
            'pager' => $this->pagerInfo($model, $perPage),
        ]);
    }

    private function detail(int $id): array
    {
        $row = (new ChapterModel())->find($id);

        if ($row === null) {
            return [];
        }

        $data          = $this->present($row);
        $data['pages'] = $this->pages($id);

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function decorate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids   = array_map(static fn ($r) => (int) $r['id'], $rows);
        $counts = $this->pageCounts($ids);
        $read   = $this->readPages($ids);

        $result = [];
        foreach ($rows as $row) {
            $data                 = $this->present($row);
            $data['pages_count']  = $counts[(int) $row['id']] ?? 0;
            $data['read']         = isset($read[(int) $row['id']]);
            $result[]             = $data;
        }

        return $result;
    }

    /**
     * @return array{id: int, manga_id: int, number: string, title: ?string, views: int, created_at: ?string, updated_at: ?string, deleted_at: ?string, purge_at: ?string}
     */
    private function present(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'manga_id'   => (int) $row['manga_id'],
            'number'     => (string) $row['number'],
            'title'      => $row['title'],
            'views'      => (int) $row['views'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'deleted_at' => $row['deleted_at'] ?? null,
            'purge_at'   => $row['purge_at'] ?? null,
        ];
    }

    /**
     * Continuação do mangá na coleção, para seguir lendo depois do último capítulo.
     *
     * @return array{manga_id: int, primary_name: ?string, chapter_id: int}|null
     */
    private function nextPart(int $mangaId): ?array
    {
        foreach ($this->collectionsOf($mangaId) as $collection) {
            $index = array_search($mangaId, array_column($collection['mangas'], 'id'), true);
            $next  = $index === false ? null : $collection['mangas'][$index + 1] ?? null;

            if (isset($next['first_chapter_id'])) {
                return [
                    'manga_id'     => $next['id'],
                    'primary_name' => $next['primary_name'],
                    'chapter_id'   => $next['first_chapter_id'],
                ];
            }
        }

        return null;
    }

    /**
     * Página em que o usuário parou em cada capítulo já aberto.
     *
     * @param list<int> $chapterIds
     *
     * @return array<int, string>
     */
    private function readPages(array $chapterIds): array
    {
        return array_column(
            db_connect()->table('reading_history')->select('chapter_id, page')
                ->where('user_id', auth()->id())->whereIn('chapter_id', $chapterIds)->get()->getResultArray(),
            'page',
            'chapter_id',
        );
    }

    /**
     * Id do capítulo anterior ou do próximo, pelo número.
     */
    private function neighbor(array $row, string $operator, string $order): ?int
    {
        $found = (new ChapterModel())->where('manga_id', $row['manga_id'])
            ->where('number ' . $operator, $row['number'])->orderBy('number', $order)->first();

        return $found === null ? null : (int) $found['id'];
    }

    /**
     * @param list<int> $chapterIds
     *
     * @return array<int, int>
     */
    private function pageCounts(array $chapterIds): array
    {
        $rows = db_connect()->table('pages')->select('chapter_id, COUNT(*) AS total')
            ->whereIn('chapter_id', $chapterIds)->groupBy('chapter_id')->get()->getResultArray();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['chapter_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Páginas do capítulo em ordem de leitura.
     *
     * @return list<array<string, mixed>>
     */
    private function pages(int $chapterId): array
    {
        $rows = (new PageModel())->where('chapter_id', $chapterId)->orderBy('position', 'ASC')->findAll();

        $result = [];
        foreach ($rows as $row) {
            [$image, $imageUrl] = $this->mediaFields($row['image']);

            $result[] = [
                'id'         => (int) $row['id'],
                'position'   => (int) $row['position'],
                'image'      => $image,
                'image_url'  => $imageUrl,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ];
        }

        return $result;
    }

    // -----------------------------------------------------------------
    // Validação
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>|ResponseInterface
     */
    private function validateChapter(array $body, bool $required): array|ResponseInterface
    {
        $data   = [];
        $errors = [];

        if (array_key_exists('number', $body)) {
            $number = $this->normalizeNumber($body['number']);
            if ($number === false) {
                $errors['number'] = 'Informe um número decimal positivo (até 8 casas inteiras e 2 decimais).';
            } else {
                $data['number'] = $number;
            }
        } elseif ($required) {
            $errors['number'] = 'Informe o número do capítulo.';
        }

        if (array_key_exists('title', $body)) {
            $title = $body['title'];
            if ($title === null || $title === '') {
                $data['title'] = null;
            } elseif (! is_string($title)) {
                $errors['title'] = 'O título deve ser texto.';
            } elseif (mb_strlen(trim($title)) > self::MAX_TITLE) {
                $errors['title'] = 'O título deve ter no máximo ' . self::MAX_TITLE . ' caracteres.';
            } else {
                $data['title'] = trim($title);
            }
        } elseif ($required) {
            $data['title'] = null;
        }

        return $errors === [] ? $data : $this->failValidationErrors($errors);
    }

    private function normalizeNumber(mixed $value): string|false
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || ! is_numeric(trim($value))) {
            return false;
        }

        $number = (float) trim($value);

        if ($number <= 0 || $number > self::MAX_NUMBER) {
            return false;
        }

        return sprintf('%.2f', $number);
    }

    /**
     * Verifica número duplicado no mangá, considerando também a lixeira.
     */
    private function numberConflict(int $mangaId, string $number, ?int $exceptId): ?ResponseInterface
    {
        $builder = db_connect()->table('chapters')->select('id, deleted_at')
            ->where('manga_id', $mangaId)->where('number', $number);

        if ($exceptId !== null) {
            $builder->where('id !=', $exceptId);
        }

        $row = $builder->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        if ($row['deleted_at'] !== null) {
            return $this->failResourceExists('Já existe um capítulo com esse número na lixeira. Restaure-o em vez de criar um novo.');
        }

        return $this->failResourceExists('Já existe um capítulo com esse número neste mangá.');
    }

    private function writeError(DatabaseException|RuntimeException $e, string $message): ResponseInterface
    {
        log_message('error', $e->getMessage());

        if ($e instanceof DatabaseException && (int) $e->getCode() === 1062) {
            return $this->failResourceExists('Já existe um capítulo com esse número neste mangá.');
        }

        return $this->failServerError($message);
    }

    private function storage(): MediaStorage
    {
        return $this->storage ??= new MediaStorage();
    }
}
