<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Comentários: respostas, curtidas, exclusão, denúncias e limites.
 *
 * @internal
 */
final class CommentsTest extends ApiTestCase
{
    private int $mangaId;

    protected function setUp(): void
    {
        parent::setUp();
        // O throttler compartilhado guarda o cache do teste anterior
        \Config\Services::resetSingle('throttler');
        $this->mangaId = $this->seedManga()['manga_id'];
    }

    private function comment(string $body, string $group = 'user', ?string $path = null): int
    {
        $result = $this->json('POST', $path ?? "api/mangas/{$this->mangaId}/comments", ['body' => $body], $group);
        $result->assertStatus(201);

        return $this->decode($result)['data']['id'];
    }

    public function testRequiresAuthentication(): void
    {
        $this->call('GET', "api/mangas/{$this->mangaId}/comments")->assertStatus(401);
    }

    public function testValidatesBody(): void
    {
        $path = "api/mangas/{$this->mangaId}/comments";
        $this->json('POST', $path, ['body' => '   '], 'user')->assertStatus(422);
        $this->json('POST', $path, ['body' => str_repeat('a', 1001)], 'user')->assertStatus(422);
        $this->json('POST', $path, ['body' => ['x']], 'user')->assertStatus(422);
        $this->json('POST', 'api/mangas/999999/comments', ['body' => 'oi'], 'user')->assertStatus(404);
    }

    public function testMangaAndChapterThreadsAreSeparate(): void
    {
        $chapter = $this->insert('chapters', ['manga_id' => $this->mangaId, 'number' => '1.00']);
        $this->comment('no mangá');
        $this->comment('no capítulo', 'user', "api/chapters/{$chapter}/comments");

        $manga = $this->decode($this->getJson("api/mangas/{$this->mangaId}/comments"));
        $this->assertSame(['no mangá'], array_column($manga['data'], 'body'));
        $list = $this->decode($this->getJson("api/chapters/{$chapter}/comments"));
        $this->assertSame(['no capítulo'], array_column($list['data'], 'body'));
        $this->assertSame(1, $this->decode($this->getJson("api/chapters/{$chapter}"))['data']['comments_count']);
        $this->assertSame(1, $this->decode($this->getJson("api/mangas/{$this->mangaId}"))['data']['comments_count']);
    }

    public function testRepliesStayInOneLevel(): void
    {
        $root   = $this->comment('principal');
        $first  = $this->comment('resposta', 'admin', "api/comments/{$root}/replies");
        $second = $this->comment('resposta da resposta', 'user', "api/comments/{$first}/replies");

        $replies = $this->decode($this->getJson("api/comments/{$root}/replies"))['data'];
        $this->assertSame([$first, $second], array_column($replies, 'id'));
        $this->assertSame([$root, $root], array_column($replies, 'parent_id'));
        $this->assertNull($replies[0]['reply_to']);
        $this->assertSame($replies[0]['username'], $replies[1]['reply_to']);

        $list = $this->decode($this->getJson("api/mangas/{$this->mangaId}/comments"));
        $this->assertSame(1, $list['pager']['total']);
        $this->assertSame(3, $list['comments_count']);
        $this->assertSame(2, $list['data'][0]['replies_count']);
    }

    public function testLikeIsIdempotentAndSortsPopularFirst(): void
    {
        $old = $this->comment('curtido');
        $new = $this->comment('novo');

        $this->json('PUT', "api/comments/{$old}/like", [], 'user')->assertStatus(200);
        $liked = $this->decode($this->json('PUT', "api/comments/{$old}/like", [], 'user'))['data'];
        $this->assertSame(1, $liked['likes_count']);
        $this->assertTrue($liked['liked']);

        $path = "api/mangas/{$this->mangaId}/comments";
        $this->assertSame([$old, $new], array_column($this->decode($this->getJson($path))['data'], 'id'));
        $recent = $this->decode($this->getJson($path, ['sort' => 'recent']))['data'];
        $this->assertSame([$new, $old], array_column($recent, 'id'));
        $this->assertFalse($this->decode($this->getJson($path, null, 'admin'))['data'][0]['liked']);

        $unliked = $this->decode($this->json('DELETE', "api/comments/{$old}/like", [], 'user'))['data'];
        $this->assertSame(0, $unliked['likes_count']);
    }

    public function testDeletePermissions(): void
    {
        $mine  = $this->comment('do admin', 'admin');
        $this->json('DELETE', "api/comments/{$mine}", [], 'user')->assertStatus(403);

        $root = $this->comment('do usuário');
        $this->comment('resposta', 'admin', "api/comments/{$root}/replies");
        $this->json('DELETE', "api/comments/{$root}", [], 'user')->assertStatus(200);

        $list = $this->decode($this->getJson("api/mangas/{$this->mangaId}/comments"));
        $this->assertSame([$mine], array_column($list['data'], 'id'));
        $this->assertSame(1, $list['comments_count']);
        $this->getJson("api/comments/{$root}/replies")->assertStatus(404);

        $other = $this->comment('moderado');
        $this->json('DELETE', "api/comments/{$other}", [], 'admin')->assertStatus(200);
    }

    public function testReportsAreForManagers(): void
    {
        $id = $this->comment('ofensivo');
        $this->json('POST', "api/comments/{$id}/report", [], 'admin')->assertStatus(200);
        $this->getJson('api/comments/reported')->assertStatus(403);
        $this->json('DELETE', "api/comments/{$id}/reports", [], 'user')->assertStatus(403);

        $reported = $this->decode($this->getJson('api/comments/reported', null, 'admin'))['data'];
        $this->assertSame([$id], array_column($reported, 'id'));
        $this->assertSame(1, $reported[0]['reports_count']);

        $this->json('DELETE', "api/comments/{$id}/reports", [], 'admin')->assertStatus(200);
        $this->assertSame([], $this->decode($this->getJson('api/comments/reported', null, 'admin'))['data']);
    }

    public function testBannedUserCannotComment(): void
    {
        $this->token('user');
        db_connect()->table('users')->update(['status' => 'banned']);

        $this->json('POST', "api/mangas/{$this->mangaId}/comments", ['body' => 'oi'], 'user')->assertStatus(401);
    }

    public function testLimitsCommentsPerMinute(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->comment('spam ' . $i);
        }

        $this->json('POST', "api/mangas/{$this->mangaId}/comments", ['body' => 'mais um'], 'user')->assertStatus(429);
    }
}
