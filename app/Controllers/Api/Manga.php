<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Libraries\MediaStorage;
use App\Libraries\StorageException;
use App\Models\AuthorModel;
use App\Models\CategoryModel;
use App\Models\ChapterModel;
use App\Models\CommentModel;
use App\Models\MangaModel;
use App\Models\MangaNameModel;
use App\Models\PageModel;
use App\Models\TypeModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use RuntimeException;

/**
 * Recurso "mangas": listagem com busca por nome, detalhes completos,
 * criação/edição (com capa por upload ou URL https) e lixeira.
 *
 * Regras de exclusão (ver também o cron catalog:purge):
 *  - soft delete preenche deleted_at + purge_at (padrão: hoje + Catalog::$purgeDays);
 *  - hard delete só é permitido a partir da lixeira e apaga nomes, vínculos,
 *    capítulos, páginas e os arquivos enviados.
 */
class Manga extends ApiController
{
    private const STATUSES     = ['em_andamento', 'completo', 'cancelado', 'hiato'];
    private const SORTABLE     = ['id', 'status', 'created_at', 'updated_at', 'views'];
    /** Dias de cada período aceito em ?sort=views&period=. */
    private const PERIODS      = ['day' => 1, 'week' => 7, 'month' => 30];
    private const DEFAULT_SORT = 'id';
    private const MAX_SYNOPSIS = 5000;
    private const MAX_NAME     = 200;

    private ?MediaStorage $storage = null;

    // -----------------------------------------------------------------
    // Listagens e detalhes
    // -----------------------------------------------------------------

    public function list(): ResponseInterface
    {
        return $this->renderList(false);
    }

    public function trash(): ResponseInterface
    {
        return $this->renderList(true);
    }

    public function show(int $id): ResponseInterface
    {
        $row = $this->visibleManga($id);

        if ($row === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        $data                    = $this->decorate([$row])[0];
        $data['chapters_count']  = (new ChapterModel())->where('manga_id', $id)->countAllResults();
        $data['comments_count']  = (new CommentModel())->where('manga_id', $id)->where('chapter_id', null)->countAllResults();
        $data['last_read']       = $this->lastRead($id);
        $data['collections']     = $this->collectionsOf($id);

        $first                    = (new ChapterModel())->where('manga_id', $id)->orderBy('number', 'ASC')->first();
        $data['first_chapter_id'] = $first === null ? null : (int) $first['id'];

        return $this->respond(['data' => $data]);
    }

    /**
     * Último capítulo que o usuário leu deste mangá, para o botão de continuar.
     */
    private function lastRead(int $mangaId): ?array
    {
        $row = db_connect()->table('reading_history h')
            ->select('h.chapter_id, h.page, c.number, c.title')
            ->join('chapters c', 'c.id = h.chapter_id AND c.deleted_at IS NULL')
            ->where(['h.user_id' => auth()->id(), 'h.manga_id' => $mangaId])
            ->orderBy('h.read_at', 'DESC')->orderBy('h.id', 'DESC')
            ->get(1)->getRowArray();

        return $row === null ? null : [
            'id'     => (int) $row['chapter_id'],
            'number' => (string) $row['number'],
            'title'  => $row['title'],
            'page'   => (int) $row['page'],
        ];
    }

    // -----------------------------------------------------------------
    // Escrita
    // -----------------------------------------------------------------

    public function create(): ResponseInterface
    {
        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $scalars = $this->validateScalars($body, true);
        if ($scalars instanceof ResponseInterface) {
            return $scalars;
        }

        $names = $this->nameList($body, true);
        if ($names instanceof ResponseInterface) {
            return $names;
        }

        $categoryIds = $this->categoryList($body, true);
        if ($categoryIds instanceof ResponseInterface) {
            return $categoryIds;
        }

        $conflict = $this->nameConflict($names, null);
        if ($conflict !== null) {
            return $conflict;
        }

        $cover = $this->resolveCover(true);
        if ($cover instanceof ResponseInterface) {
            return $cover;
        }

        $db = db_connect();
        $db->transBegin();

        try {
            $mangaId = (new MangaModel())->insert(array_merge($scalars, ['cover' => $cover['value']]));

            if ($mangaId === false) {
                throw new RuntimeException('Falha ao inserir o mangá.');
            }

            $this->saveNames((int) $mangaId, $names);
            $this->saveCategories((int) $mangaId, $categoryIds);

            $db->transCommit();
        } catch (DatabaseException|RuntimeException $e) {
            $db->transRollback();

            if ($cover['uploaded']) {
                $this->storage()->delete($cover['value']);
            }

            return $this->writeError($e, 'Não foi possível criar o mangá.');
        }

        return $this->respondCreated(['data' => $this->detail((int) $mangaId)]);
    }

    public function update(int $id): ResponseInterface
    {
        $model    = new MangaModel();
        $existing = $model->find($id);

        if ($existing === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $scalars = $this->validateScalars($body, false);
        if ($scalars instanceof ResponseInterface) {
            return $scalars;
        }

        $names = $this->nameList($body, false);
        if ($names instanceof ResponseInterface) {
            return $names;
        }

        $categoryIds = $this->categoryList($body, false);
        if ($categoryIds instanceof ResponseInterface) {
            return $categoryIds;
        }

        $cover = $this->resolveCover(false);
        if ($cover instanceof ResponseInterface) {
            return $cover;
        }

        if ($scalars === [] && $names === [] && $categoryIds === [] && $cover === []) {
            return $this->fail('Nenhum campo para atualizar.', 400);
        }

        if ($names !== []) {
            $conflict = $this->nameConflict($names, $id);
            if ($conflict !== null) {
                return $conflict;
            }
        }

        $oldCover = $existing['cover'];
        $db       = db_connect();
        $db->transBegin();

        try {
            $update = $scalars;
            if ($cover !== []) {
                $update['cover'] = $cover['value'];
            }
            if ($update !== []) {
                $model->update($id, $update);
            }

            if ($names !== []) {
                $db->table('manga_names')->where('manga_id', $id)->delete();
                $this->saveNames($id, $names);
            }

            if ($categoryIds !== []) {
                $db->table('manga_categories')->where('manga_id', $id)->delete();
                $this->saveCategories($id, $categoryIds);
            }

            $db->transCommit();
        } catch (DatabaseException|RuntimeException $e) {
            $db->transRollback();

            if ($cover !== [] && $cover['uploaded']) {
                $this->storage()->delete($cover['value']);
            }

            return $this->writeError($e, 'Não foi possível atualizar o mangá.');
        }

        // Remove a capa antiga apenas quando ela era um arquivo nosso e foi trocada.
        if ($cover !== [] && is_string($oldCover) && $oldCover !== '' && ! str_starts_with($oldCover, 'http')) {
            $this->storage()->delete($oldCover);
        }

        return $this->respond(['data' => $this->detail($id)]);
    }

    public function delete(int $id): ResponseInterface
    {
        $model = new MangaModel();

        if ($model->find($id) === null) {
            return $this->failNotFound('Mangá não encontrado.');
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
        $model = new MangaModel();
        $row   = $model->onlyDeleted()->find($id);

        if ($row === null) {
            return $this->failNotFound('Mangá não encontrado na lixeira.');
        }

        $names = array_column((new MangaNameModel())->where('manga_id', $id)->findAll(), 'name');

        $conflict = $this->nameConflict($names, $id);
        if ($conflict !== null) {
            return $conflict;
        }

        $model->protect(false)->update($id, ['deleted_at' => null, 'purge_at' => null]);

        return $this->respond(['data' => $this->detail($id)]);
    }

    public function forceDelete(int $id): ResponseInterface
    {
        $model = new MangaModel();
        $row   = $model->onlyDeleted()->find($id);

        if ($row === null) {
            return $this->failNotFound('Mangá não encontrado na lixeira.');
        }

        if (! $this->confirmed()) {
            return $this->fail('Confirme a exclusão definitiva com ?confirm=true.', 400);
        }

        // Reúne os arquivos a apagar antes de remover os registros.
        $files        = [];
        $chapterIds   = array_column((new ChapterModel())->withDeleted()->where('manga_id', $id)->findAll(), 'id');
        if ($chapterIds !== []) {
            $files = array_column((new PageModel())->whereIn('chapter_id', $chapterIds)->findAll(), 'image');
        }

        $db = db_connect();
        $db->transBegin();

        try {
            $db->table('manga_names')->where('manga_id', $id)->delete();
            $db->table('manga_categories')->where('manga_id', $id)->delete();

            if ($chapterIds !== []) {
                $db->table('pages')->whereIn('chapter_id', $chapterIds)->delete();
                $db->table('chapters')->where('manga_id', $id)->delete();
            }

            // A exclusão definitiva do mangá é feita com purge (segundo parâmetro true).
            $model->delete($id, true);

            $db->transCommit();
        } catch (DatabaseException $e) {
            $db->transRollback();

            return $this->writeError($e, 'Não foi possível excluir o mangá definitivamente.');
        }

        // URLs https não têm arquivo nosso e são ignoradas.
        $this->storage()->deleteMany([$row['cover'], ...$files]);

        return $this->respondDeleted(['id' => $id]);
    }

    // -----------------------------------------------------------------
    // Listagem
    // -----------------------------------------------------------------

    private function renderList(bool $onlyDeleted): ResponseInterface
    {
        $perPage = $this->perPage();
        $model   = new MangaModel();

        if ($onlyDeleted) {
            $model->onlyDeleted();
        }

        if (! $this->canViewAdult()) {
            $model->where('adult', 0);
        }

        $adult = $this->request->getGet('adult');
        if ($adult !== null && $adult !== '') {
            $adult = $this->boolean($adult);
            if ($adult === null) {
                return $this->failValidationErrors(['adult' => 'Use 1 (só 18+) ou 0 (só livres).']);
            }
            $model->where('adult', (int) $adult);
        }

        $oneshot = $this->request->getGet('is_oneshot');
        if ($oneshot !== null && $oneshot !== '') {
            $oneshot = $this->boolean($oneshot);
            if ($oneshot === null) {
                return $this->failValidationErrors(['is_oneshot' => 'Use 1 (só capítulo único) ou 0 (só os demais).']);
            }
            $model->where('is_oneshot', (int) $oneshot);
        }

        $status = $this->request->getGet('status');
        if (is_string($status) && $status !== '') {
            if (! in_array($status, self::STATUSES, true)) {
                return $this->failValidationErrors(['status' => 'Status inválido. Use: ' . implode(', ', self::STATUSES) . '.']);
            }
            $model->where('status', $status);
        }

        foreach (['author_id', 'type_id'] as $key) {
            $value = $this->queryId($key);
            if ($value === false) {
                return $this->failValidationErrors([$key => 'Informe um id válido.']);
            }
            if ($value !== null) {
                $model->where($key, $value);
            }
        }

        $categoryIds = $this->queryIdList('category_ids');
        if ($categoryIds === false) {
            return $this->failValidationErrors(['category_ids' => 'Informe ids de categoria válidos.']);
        }
        if ($categoryIds !== null) {
            $ids = $this->mangaIdsForCategories($categoryIds, $this->request->getGet('category_match') === 'all');
            if ($ids === []) {
                return $this->emptyPage($perPage);
            }
            $model->whereIn('id', $ids);
        }

        $search = $this->searchTerm();
        if ($search !== '') {
            $ids = $this->mangaIdsForName($search);
            if ($ids === []) {
                return $this->emptyPage($perPage);
            }
            $model->whereIn('id', $ids);
        }

        $this->applySort($model);

        $rows = $model->paginate($perPage);

        return $this->respond([
            'data'  => $this->decorate($rows),
            'pager' => $this->pagerInfo($model, $perPage),
        ]);
    }

    private function emptyPage(int $perPage): ResponseInterface
    {
        return $this->respond([
            'data'  => [],
            'pager' => ['currentPage' => 1, 'perPage' => $perPage, 'total' => 0, 'pageCount' => 0],
        ]);
    }

    // -----------------------------------------------------------------
    // Consultas auxiliares
    // -----------------------------------------------------------------

    /**
     * @return list<int>
     */
    private function mangaIdsForName(string $search): array
    {
        $db = db_connect();

        $rows = array_merge(
            $db->table('manga_names')->select('manga_id')->like('name', $search)->get()->getResultArray(),
            $db->table('collection_mangas cm')->select('cm.manga_id')
                ->join('collections c', 'c.id = cm.collection_id AND c.deleted_at IS NULL')
                ->like('c.name', $search)->get()->getResultArray(),
        );

        return array_values(array_unique(array_map(static fn ($r) => (int) $r['manga_id'], $rows)));
    }

    /**
     * @param list<int> $categoryIds
     * @param bool      $all true = mangás que têm todas as categorias; false = qualquer uma delas
     *
     * @return list<int>
     */
    private function mangaIdsForCategories(array $categoryIds, bool $all): array
    {
        $db = db_connect();

        $rows = $db->table('manga_categories')
            ->select('manga_id')
            ->whereIn('category_id', $categoryIds)
            ->groupBy('manga_id')
            ->having('COUNT(*) >=', $all ? count($categoryIds) : 1)
            ->get()->getResultArray();

        return array_map(static fn ($r) => (int) $r['manga_id'], $rows);
    }

    /**
     * Além das colunas de SORTABLE, aceita ?sort=last_chapter (atualizados há pouco; sem capítulos por último) e
     * ?sort=views&period=day|week|month (só mangás lidos no período, do mais lido para o menos).
     */
    private function applySort(MangaModel $model): void
    {
        $sort   = $this->request->getGet('sort');
        $period = $this->request->getGet('period');

        if ($sort === 'views' && is_string($period) && isset(self::PERIODS[$period])) {
            $since = db_connect()->escape(Time::now()->subDays(self::PERIODS[$period])->format('Y-m-d H:i:s'));
            $model->select('mangas.*, pv.total AS period_views')
                ->join($this->sql("(SELECT manga_id, COUNT(*) AS total FROM {chapter_views} WHERE created_at >= {$since} GROUP BY manga_id) pv"),
                    $this->sql('pv.manga_id = {mangas}.id'), 'inner', false)
                ->orderBy('pv.total', 'DESC')->orderBy('mangas.id', 'DESC');

            return;
        }

        if ($sort === 'last_chapter') {
            $model->select('mangas.*')
                ->join($this->sql('(SELECT manga_id, MAX(created_at) AS last_at FROM {chapters} WHERE deleted_at IS NULL GROUP BY manga_id) lc'),
                    $this->sql('lc.manga_id = {mangas}.id'), 'left', false)
                ->orderBy('lc.last_at', 'DESC')->orderBy('mangas.id', 'DESC');

            return;
        }

        $model->orderBy($this->sortField(self::SORTABLE, self::DEFAULT_SORT), $this->sortOrder());
        // Desempate fixo, para um item não se repetir em duas páginas
        $model->orderBy('id', 'DESC');
    }

    /**
     * Dois capítulos de maior número de cada mangá.
     *
     * @param list<int> $mangaIds
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function latestChapters(array $mangaIds): array
    {
        $rows = db_connect()->query(
            $this->sql('SELECT id, manga_id, number, created_at FROM ('
            . 'SELECT id, manga_id, number, created_at,'
            . ' ROW_NUMBER() OVER (PARTITION BY manga_id ORDER BY number DESC) AS position'
            . ' FROM {chapters} WHERE deleted_at IS NULL AND manga_id IN ?'
            . ') ranked WHERE position <= 2 ORDER BY manga_id, position'),
            [$mangaIds],
        )->getResultArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['manga_id']][] = [
                'id'         => (int) $row['id'],
                'number'     => (string) $row['number'],
                'created_at' => $this->isoDate($row['created_at']),
            ];
        }

        return $result;
    }

    /**
     * Monta a resposta completa de um mangá (nomes, autor, tipo, categorias).
     */
    private function detail(int $id): array
    {
        $row = (new MangaModel())->find($id);

        if ($row === null) {
            return [];
        }

        $data                   = $this->decorate([$row])[0];
        $data['chapters_count'] = (new ChapterModel())->where('manga_id', $id)->countAllResults();

        return $data;
    }

    /**
     * Enriquece as linhas paginadas com nomes, autor, tipo e categorias,
     * evitando consultas N+1.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function decorate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $db  = db_connect();
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);

        $namesByManga = [];
        $nameRows     = $db->table('manga_names')->whereIn('manga_id', $ids)
            ->orderBy('is_primary', 'DESC')->orderBy('id', 'ASC')->get()->getResultArray();
        foreach ($nameRows as $n) {
            $namesByManga[(int) $n['manga_id']][] = [
                'id'         => (int) $n['id'],
                'name'       => $n['name'],
                'is_primary' => (bool) $n['is_primary'],
            ];
        }

        $catsByManga = $this->categoriesByManga($ids);
        $latest      = $this->latestChapters($ids);
        $authors     = $this->nameMap('authors', array_column($rows, 'author_id'));
        $types       = $this->nameMap('types', array_column($rows, 'type_id'));

        $result = [];
        foreach ($rows as $row) {
            $id     = (int) $row['id'];
            $names  = $namesByManga[$id] ?? [];
            $primary = null;
            foreach ($names as $n) {
                if ($n['is_primary']) {
                    $primary = $n['name'];
                    break;
                }
            }
            if ($primary === null && $names !== []) {
                $primary = $names[0]['name'];
            }

            [$cover, $coverUrl] = $this->mediaFields($row['cover'] ?? null);

            $result[] = [
                'id'           => $id,
                'primary_name' => $primary,
                'names'        => $names,
                'cover'        => $cover,
                'cover_url'    => $coverUrl,
                'synopsis'     => $row['synopsis'],
                'status'       => $row['status'],
                'adult'        => (bool) $row['adult'],
                'is_oneshot'   => (bool) $row['is_oneshot'],
                'author_id'    => (int) $row['author_id'],
                'author'       => $authors[(int) $row['author_id']] ?? null,
                'type_id'      => (int) $row['type_id'],
                'type'         => $types[(int) $row['type_id']] ?? null,
                'categories'   => $catsByManga[$id] ?? [],
                'views'        => (int) $row['views'],
                'period_views' => isset($row['period_views']) ? (int) $row['period_views'] : null,
                'latest_chapters' => $latest[$id] ?? [],
                'created_at'   => $row['created_at'],
                'updated_at'   => $row['updated_at'],
                'deleted_at'   => $row['deleted_at'] ?? null,
                'purge_at'     => $row['purge_at'] ?? null,
            ];
        }

        return $result;
    }

    /**
     * @param list<int> $mangaIds
     *
     * @return array<int, list<array{id: int, name: string}>>
     */
    private function categoriesByManga(array $mangaIds): array
    {
        $db    = db_connect();
        $links = $db->table('manga_categories')->whereIn('manga_id', $mangaIds)
            ->orderBy('category_id', 'ASC')->get()->getResultArray();

        if ($links === []) {
            return [];
        }

        $names     = $this->nameMap('categories', array_column($links, 'category_id'));
        $byManga   = [];

        foreach ($links as $link) {
            $mangaId = (int) $link['manga_id'];
            $catId   = (int) $link['category_id'];

            if (isset($names[$catId])) {
                $byManga[$mangaId][] = ['id' => $catId, 'name' => $names[$catId]];
            }
        }

        return $byManga;
    }

    /**
     * Mapa id => nome para uma tabela simples (authors, types, categories).
     *
     * @param list<int|string> $ids
     *
     * @return array<int, string>
     */
    private function nameMap(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $map = [];
        foreach (db_connect()->table($table)->whereIn('id', $ids)->get()->getResultArray() as $row) {
            $map[(int) $row['id']] = $row['name'];
        }

        return $map;
    }

    // -----------------------------------------------------------------
    // Validação
    // -----------------------------------------------------------------

    /**
     * Valida author_id, type_id, status, adult, is_oneshot e synopsis.
     *
     * @return array<string, mixed>|ResponseInterface
     */
    private function validateScalars(array $body, bool $required): array|ResponseInterface
    {
        $data   = [];
        $errors = [];

        if (array_key_exists('status', $body)) {
            $status = is_string($body['status']) ? trim($body['status']) : '';
            if (! in_array($status, self::STATUSES, true)) {
                $errors['status'] = 'Status inválido. Use: ' . implode(', ', self::STATUSES) . '.';
            } else {
                $data['status'] = $status;
            }
        } elseif ($required) {
            $data['status'] = 'em_andamento';
        }

        if (array_key_exists('adult', $body)) {
            $adult = $this->boolean($body['adult']);
            if ($adult === null) {
                $errors['adult'] = 'Informe true (18+) ou false (livre).';
            } else {
                $data['adult'] = (int) $adult;
            }
        } elseif ($required) {
            // Sem a marcação, fica 18+: o erro mais seguro é esconder demais
            $data['adult'] = 1;
        }

        if (array_key_exists('is_oneshot', $body)) {
            $oneshot = $this->boolean($body['is_oneshot']);
            if ($oneshot === null) {
                $errors['is_oneshot'] = 'Informe true (capítulo único) ou false.';
            } else {
                $data['is_oneshot'] = (int) $oneshot;
            }
        }

        if (array_key_exists('synopsis', $body)) {
            $synopsis = $body['synopsis'];
            if ($synopsis === null || $synopsis === '') {
                $data['synopsis'] = null;
            } elseif (! is_string($synopsis)) {
                $errors['synopsis'] = 'A sinopse deve ser texto.';
            } elseif (mb_strlen(trim($synopsis)) > self::MAX_SYNOPSIS) {
                $errors['synopsis'] = 'A sinopse deve ter no máximo ' . self::MAX_SYNOPSIS . ' caracteres.';
            } else {
                $data['synopsis'] = trim($synopsis);
            }
        } elseif ($required) {
            $data['synopsis'] = null;
        }

        foreach (['author_id' => AuthorModel::class, 'type_id' => TypeModel::class] as $field => $modelClass) {
            if (! array_key_exists($field, $body)) {
                if ($required) {
                    $errors[$field] = 'Informe ' . $field . '.';
                }
                continue;
            }

            $id = $this->positiveInt($body[$field]);
            if ($id === null) {
                $errors[$field] = 'Informe um ' . $field . ' válido.';
                continue;
            }

            if ((new $modelClass())->find($id) === null) {
                $errors[$field] = 'Registro não encontrado ou inativo.';
                continue;
            }

            $data[$field] = $id;
        }

        return $errors === [] ? $data : $this->failValidationErrors($errors);
    }

    /**
     * @return list<string>|ResponseInterface Lista vazia = "não alterar" na edição.
     */
    private function nameList(array $body, bool $required): array|ResponseInterface
    {
        if (! array_key_exists('names', $body)) {
            return $required ? $this->failValidationErrors(['names' => 'Informe pelo menos um nome.']) : [];
        }

        $raw = $body['names'];

        if (! is_array($raw)) {
            return $this->failValidationErrors(['names' => 'names deve ser uma lista de textos.']);
        }

        $names = [];

        foreach ($raw as $item) {
            if (! is_string($item)) {
                return $this->failValidationErrors(['names' => 'Cada nome deve ser texto.']);
            }

            $item = trim($item);
            if ($item === '') {
                continue;
            }

            if (mb_strlen($item) > self::MAX_NAME) {
                return $this->failValidationErrors(['names' => 'Cada nome deve ter no máximo ' . self::MAX_NAME . ' caracteres.']);
            }

            $names[] = $item;
        }

        if ($names === []) {
            return $this->failValidationErrors(['names' => 'Informe pelo menos um nome.']);
        }

        if (count($names) !== count(array_unique($names))) {
            return $this->failValidationErrors(['names' => 'Não repita nomes.']);
        }

        return $names;
    }

    /**
     * @return list<int>|ResponseInterface Lista vazia = "não alterar" na edição.
     */
    private function categoryList(array $body, bool $required): array|ResponseInterface
    {
        if (! array_key_exists('category_ids', $body)) {
            return $required ? $this->failValidationErrors(['category_ids' => 'Informe pelo menos uma categoria.']) : [];
        }

        $raw = $body['category_ids'];

        if (! is_array($raw)) {
            return $this->failValidationErrors(['category_ids' => 'category_ids deve ser uma lista de ids.']);
        }

        $ids = [];

        foreach ($raw as $item) {
            $id = $this->positiveInt($item);
            if ($id === null) {
                return $this->failValidationErrors(['category_ids' => 'Cada categoria deve ser um id válido.']);
            }
            $ids[] = $id;
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return $this->failValidationErrors(['category_ids' => 'Informe pelo menos uma categoria.']);
        }

        $found = (new CategoryModel())->whereIn('id', $ids)->findAll();
        if (count($found) !== count($ids)) {
            return $this->failValidationErrors(['category_ids' => 'Uma ou mais categorias não existem ou estão inativas.']);
        }

        return $ids;
    }

    /**
     * Resolve a capa a partir do arquivo enviado ou de "cover_url".
     *
     * @return array{value: string, uploaded: bool}|ResponseInterface Lista vazia = "não alterar".
     */
    private function resolveCover(bool $required): array|ResponseInterface
    {
        $file    = $this->request->getFile('cover');
        $hasFile = $file instanceof UploadedFile && $file->isValid() && $file->getSize() > 0;

        $urlValue = $this->requestValue('cover_url');

        if ($urlValue !== null && ! is_string($urlValue)) {
            return $this->failValidationErrors(['cover_url' => 'cover_url deve ser texto.']);
        }

        $hasUrl = is_string($urlValue) && trim($urlValue) !== '';

        if ($hasFile && $hasUrl) {
            return $this->failValidationErrors(['cover' => 'Envie a capa como arquivo OU cover_url, não ambos.']);
        }

        if (! $hasFile && ! $hasUrl) {
            return $required
                ? $this->failValidationErrors(['cover' => 'Envie a capa (arquivo JPG/PNG/WEBP/AVIF) ou cover_url.'])
                : [];
        }

        if ($hasUrl) {
            $url = trim((string) $urlValue);

            if (! preg_match('#^https://#i', $url)) {
                return $this->failValidationErrors(['cover_url' => 'A capa por URL deve usar https.']);
            }

            if (mb_strlen($url) > 500) {
                return $this->failValidationErrors(['cover_url' => 'A URL da capa deve ter no máximo 500 caracteres.']);
            }

            return ['value' => $url, 'uploaded' => false];
        }

        try {
            return ['value' => $this->storage()->storeImage($file, 'mangas'), 'uploaded' => true];
        } catch (StorageException) {
            return $this->failServerError('Não foi possível guardar a capa. Tente novamente.');
        } catch (RuntimeException) {
            return $this->failValidationErrors(['cover' => 'Arquivo de capa inválido. Use JPG, PNG, WEBP ou AVIF de até 10 MB.']);
        }
    }

    // -----------------------------------------------------------------
    // Persistência de relações
    // -----------------------------------------------------------------

    /**
     * @param list<string> $names
     */
    private function saveNames(int $mangaId, array $names): void
    {
        $rows = [];
        foreach ($names as $index => $name) {
            $rows[] = ['manga_id' => $mangaId, 'name' => $name, 'is_primary' => $index === 0 ? 1 : 0];
        }

        (new MangaNameModel())->insertBatch($rows);
    }

    /**
     * @param list<int> $categoryIds
     */
    private function saveCategories(int $mangaId, array $categoryIds): void
    {
        $rows = [];
        foreach ($categoryIds as $categoryId) {
            $rows[] = ['manga_id' => $mangaId, 'category_id' => $categoryId];
        }

        db_connect()->table('manga_categories')->insertBatch($rows);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * Verifica conflito de nomes considerando também os mangás na lixeira.
     *
     * @param list<string> $names
     */
    private function nameConflict(array $names, ?int $exceptMangaId): ?ResponseInterface
    {
        if ($names === []) {
            return null;
        }

        $db  = db_connect();
        $builder = $db->table('manga_names')->select('manga_id, name')->whereIn('name', $names);

        if ($exceptMangaId !== null) {
            $builder->where('manga_id !=', $exceptMangaId);
        }

        $rows = $builder->get()->getResultArray();

        if ($rows === []) {
            return null;
        }

        $mangaIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['manga_id'], $rows)));
        $trashed  = array_column(
            (new MangaModel())->withDeleted()->whereIn('id', $mangaIds)->where('deleted_at !=', null)->findAll(),
            'id',
        );

        foreach ($rows as $row) {
            if (in_array((int) $row['manga_id'], array_map('intval', $trashed), true)) {
                return $this->failResourceExists('Já existe um mangá com o nome "' . $row['name'] . '" na lixeira. Restaure-o em vez de criar um novo.');
            }
        }

        return $this->failResourceExists('Já existe um mangá com o nome "' . $rows[0]['name'] . '".');
    }

    /**
     * Id positivo vindo da query string. null = ausente; false = inválido.
     */
    private function queryId(string $key): int|null|false
    {
        $value = $this->request->getGet($key);

        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value) || ! ctype_digit((string) $value) || (int) $value < 1) {
            return false;
        }

        return (int) $value;
    }

    /**
     * Lista de ids da query string (aceita CSV ou array). null = ausente; false = inválido.
     *
     * @return list<int>|null|false
     */
    private function queryIdList(string $key): array|null|false
    {
        $value = $this->request->getGet($key);

        if ($value === null || $value === '') {
            return null;
        }

        $items = is_array($value) ? $value : explode(',', (string) $value);
        $ids   = [];

        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            if (! ctype_digit($item) || (int) $item < 1) {
                return false;
            }
            $ids[] = (int) $item;
        }

        return array_values(array_unique($ids));
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value > 0 ? (int) $value : null;
        }

        return null;
    }

    /**
     * Converte erros de escrita em resposta HTTP sem expor detalhes internos.
     */
    private function writeError(DatabaseException|RuntimeException $e, string $message): ResponseInterface
    {
        log_message('error', $e->getMessage());

        if ($e instanceof DatabaseException && (int) $e->getCode() === 1062) {
            return $this->failResourceExists('Já existe um mangá com um desses nomes.');
        }

        return $this->failServerError($message);
    }

    private function storage(): MediaStorage
    {
        return $this->storage ??= new MediaStorage();
    }
}
