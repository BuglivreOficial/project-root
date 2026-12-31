<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Models\CommentModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Comentários de mangás e capítulos: respostas em um nível, curtidas e denúncias.
 * Cada usuário apaga os seus; admin e superadmin apagam qualquer um.
 */
class Comment extends ApiController
{
    private const MAX_BODY   = 1000;
    private const PER_MINUTE = 10;
    private const MANAGERS   = ['admin', 'superadmin'];

    // -----------------------------------------------------------------
    // Listagens
    // -----------------------------------------------------------------

    public function mangaList(int $mangaId): ResponseInterface
    {
        if ($this->visibleManga($mangaId) === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        return $this->renderThread(['comments.manga_id' => $mangaId, 'comments.chapter_id' => null]);
    }

    public function chapterList(int $chapterId): ResponseInterface
    {
        if ($this->activeChapter($chapterId) === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        return $this->renderThread(['comments.chapter_id' => $chapterId]);
    }

    /** Respostas de um comentário principal, da mais antiga para a mais nova. */
    public function replies(int $id): ResponseInterface
    {
        $comment = $this->visible($id);

        if ($comment === null) {
            return $this->failNotFound('Comentário não encontrado.');
        }

        $model = $this->query()->where('comments.parent_id', $id)->orderBy('comments.id', 'ASC');

        return $this->renderPage($model);
    }

    /** Comentários denunciados, dos mais denunciados para os menos (admin e superadmin). */
    public function reported(): ResponseInterface
    {
        $model = $this->query()
            ->select($this->sql('(SELECT COUNT(*) FROM {comment_reports} r WHERE r.comment_id = {comments}.id) AS reports_count'), false)
            ->where($this->sql('EXISTS (SELECT 1 FROM {comment_reports} r WHERE r.comment_id = {comments}.id)'), null, false)
            ->orderBy('reports_count', 'DESC')->orderBy('comments.id', 'DESC');

        return $this->renderPage($model);
    }

    // -----------------------------------------------------------------
    // Escrita
    // -----------------------------------------------------------------

    public function createOnManga(int $mangaId): ResponseInterface
    {
        if ($this->visibleManga($mangaId) === null) {
            return $this->failNotFound('Mangá não encontrado.');
        }

        return $this->store(['manga_id' => $mangaId]);
    }

    public function createOnChapter(int $chapterId): ResponseInterface
    {
        $chapter = $this->activeChapter($chapterId);

        if ($chapter === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        return $this->store(['manga_id' => (int) $chapter['manga_id'], 'chapter_id' => $chapterId]);
    }

    /** Responder a uma resposta cria outra no mesmo nível, dirigida ao autor dela. */
    public function reply(int $id): ResponseInterface
    {
        $target = $this->visible($id);

        if ($target === null) {
            return $this->failNotFound('Comentário não encontrado.');
        }

        return $this->store([
            'manga_id'         => (int) $target['manga_id'],
            'chapter_id'       => $target['chapter_id'],
            'parent_id'        => (int) ($target['parent_id'] ?? $target['id']),
            'reply_to_user_id' => $target['parent_id'] === null ? null : (int) $target['user_id'],
        ]);
    }

    public function delete(int $id): ResponseInterface
    {
        $comment = $this->visible($id);

        if ($comment === null) {
            return $this->failNotFound('Comentário não encontrado.');
        }

        $user = auth()->user();

        if ((int) $comment['user_id'] !== (int) $user->id && ! $user->inGroup(...self::MANAGERS)) {
            return $this->failForbidden('Você só pode apagar os seus comentários.');
        }

        // As respostas somem junto: elas só são listadas por meio do comentário principal
        (new CommentModel())->where('id', $id)->orWhere('parent_id', $id)->delete();

        return $this->respondDeleted(['id' => $id]);
    }

    public function like(int $id): ResponseInterface
    {
        return $this->mark('comment_likes', $id, true);
    }

    public function unlike(int $id): ResponseInterface
    {
        return $this->mark('comment_likes', $id, false);
    }

    public function report(int $id): ResponseInterface
    {
        return $this->mark('comment_reports', $id, true);
    }

    /** Descarta as denúncias de um comentário que pode ficar (admin e superadmin). */
    public function dismissReports(int $id): ResponseInterface
    {
        db_connect()->table('comment_reports')->where('comment_id', $id)->delete();

        return $this->respondDeleted(['id' => $id]);
    }

    // -----------------------------------------------------------------
    // Auxiliares
    // -----------------------------------------------------------------

    private function store(array $data): ResponseInterface
    {
        $user = auth()->user();

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $text = is_string($body['body'] ?? null) ? trim($body['body']) : '';

        if ($text === '' || mb_strlen($text) > self::MAX_BODY) {
            return $this->failValidationErrors([
                'body' => 'Escreva um comentário de até ' . self::MAX_BODY . ' caracteres.',
            ]);
        }

        if (! service('throttler')->check('comment_' . $user->id, self::PER_MINUTE, MINUTE)) {
            return $this->fail('Você está comentando rápido demais. Espere um pouco.', 429);
        }

        $id = (new CommentModel())->insert($data + ['user_id' => $user->id, 'body' => $text]);

        return $this->respondCreated(['data' => $this->present($this->query()->find($id))]);
    }

    /** Liga ou desliga a marca (curtida ou denúncia) do usuário. Repetir não muda nada. */
    private function mark(string $table, int $id, bool $on): ResponseInterface
    {
        if ($this->visible($id) === null) {
            return $this->failNotFound('Comentário não encontrado.');
        }

        $db  = db_connect();
        $key = ['comment_id' => $id, 'user_id' => auth()->id()];

        if ($on) {
            $db->table($table)->ignore(true)->insert($key + ['created_at' => date('Y-m-d H:i:s')]);
        } else {
            $db->table($table)->where($key)->delete();
        }

        return $this->respond(['data' => $this->present($this->query()->find($id))]);
    }

    private function renderThread(array $where): ResponseInterface
    {
        $total = (new CommentModel())->where($where)->countAllResults();
        $model = $this->query()->where($where)->where('comments.parent_id', null);

        // Padrão: mais curtidos primeiro, como em redes sociais. ?sort=recent mostra os novos
        if ($this->request->getGet('sort') !== 'recent') {
            $model->orderBy('likes_count', 'DESC')->orderBy('replies_count', 'DESC');
        }

        // comments_count inclui as respostas; pager.total conta só os principais
        return $this->renderPage($model->orderBy('comments.id', 'DESC'), ['comments_count' => $total]);
    }

    private function renderPage(CommentModel $model, array $extra = []): ResponseInterface
    {
        $perPage = $this->perPage();
        $rows    = $model->paginate($perPage);

        return $this->respond([
            'data'  => array_map($this->present(...), $rows),
            'pager' => $this->pagerInfo($model, $perPage),
        ] + $extra);
    }

    private function query(): CommentModel
    {
        $me = (int) auth()->id();

        return (new CommentModel())
            ->select('comments.*, u.username, t.username AS reply_to')
            ->select($this->sql('(SELECT COUNT(*) FROM {comment_likes} l WHERE l.comment_id = {comments}.id) AS likes_count'), false)
            ->select($this->sql('(SELECT COUNT(*) FROM {comments} c WHERE c.parent_id = {comments}.id AND c.deleted_at IS NULL) AS replies_count'), false)
            ->select($this->sql("EXISTS (SELECT 1 FROM {comment_likes} m WHERE m.comment_id = {comments}.id AND m.user_id = {$me}) AS liked"), false)
            ->join('users u', 'u.id = comments.user_id')
            ->join('users t', 't.id = comments.reply_to_user_id', 'left');
    }

    private function present(array $row): array
    {
        $user = auth()->user();
        $mine = (int) $row['user_id'] === (int) $user->id;
        $data = [
            'id'            => (int) $row['id'],
            'manga_id'      => (int) $row['manga_id'],
            'chapter_id'    => $row['chapter_id'] === null ? null : (int) $row['chapter_id'],
            'parent_id'     => $row['parent_id'] === null ? null : (int) $row['parent_id'],
            'user_id'       => (int) $row['user_id'],
            'username'      => $row['username'],
            'reply_to'      => $row['reply_to'],
            'body'          => $row['body'],
            'likes_count'   => (int) $row['likes_count'],
            'replies_count' => (int) $row['replies_count'],
            'liked'         => (bool) $row['liked'],
            'mine'          => $mine,
            'can_delete'    => $mine || $user->inGroup(...self::MANAGERS),
            'created_at'    => $this->isoDate($row['created_at']),
        ];

        if (isset($row['reports_count'])) {
            $data['reports_count'] = (int) $row['reports_count'];
        }

        return $data;
    }

    private function visible(int $id): ?array
    {
        $comment = (new CommentModel())->find($id);

        return $comment !== null && $this->visibleManga((int) $comment['manga_id']) !== null ? $comment : null;
    }
}
