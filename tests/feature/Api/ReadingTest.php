<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Views, progresso, histórico e as ordenações da listagem que dependem deles.
 *
 * @internal
 */
final class ReadingTest extends ApiTestCase
{
    private function seedChapter(int $mangaId, string $number, ?string $createdAt = null): int
    {
        return $this->insert('chapters', [
            'manga_id'   => $mangaId,
            'number'     => $number,
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ]);
    }

    public function testRoutesRequireAuthentication(): void
    {
        $this->call('GET', 'api/history')->assertStatus(401);
        $this->call('POST', 'api/chapters/1/view')->assertStatus(401);
    }

    public function testViewCountsOncePerUserAndDay(): void
    {
        $mangaId = $this->seedManga()['manga_id'];
        $chapter = $this->seedChapter($mangaId, '1.00');

        $first  = $this->decode($this->json('POST', "api/chapters/{$chapter}/view", [], 'user'));
        $second = $this->decode($this->json('POST', "api/chapters/{$chapter}/view", [], 'user'));
        $other  = $this->decode($this->json('POST', "api/chapters/{$chapter}/view", [], 'admin'));

        $this->assertSame(['counted' => true, 'views' => 1], $first['data']);
        $this->assertSame(['counted' => false, 'views' => 1], $second['data']);
        $this->assertSame(['counted' => true, 'views' => 2], $other['data']);
        $this->assertSame(2, $this->decode($this->getJson("api/mangas/{$mangaId}"))['data']['views']);
    }

    public function testViewOnTrashedMangaReturnsNotFound(): void
    {
        $mangaId = $this->seedManga(['deleted_at' => date('Y-m-d H:i:s')])['manga_id'];
        $chapter = $this->seedChapter($mangaId, '1.00');

        $this->json('POST', "api/chapters/{$chapter}/view", [], 'user')->assertStatus(404);
    }

    public function testProgressIsUpdatedAndMarksChapterAsRead(): void
    {
        $mangaId = $this->seedManga()['manga_id'];
        $one     = $this->seedChapter($mangaId, '1.00');
        $two     = $this->seedChapter($mangaId, '2.00');
        $three   = $this->seedChapter($mangaId, '3.00');

        $this->json('PUT', "api/chapters/{$two}/progress", ['page' => 3], 'user')->assertStatus(200);
        $this->json('PUT', "api/chapters/{$two}/progress", ['page' => 7], 'user')->assertStatus(200);
        $this->json('PUT', "api/chapters/{$two}/progress", ['page' => 0], 'user')->assertStatus(422);

        $chapter = $this->decode($this->getJson("api/chapters/{$two}"))['data'];
        $this->assertSame(7, $chapter['page']);
        $this->assertSame($one, $chapter['previous_id']);
        $this->assertSame($three, $chapter['next_id']);

        $list = $this->decode($this->getJson("api/mangas/{$mangaId}/chapters"))['data'];
        $this->assertSame([false, true, false], array_column($list, 'read'));

        $lastRead = $this->decode($this->getJson("api/mangas/{$mangaId}"))['data']['last_read'];
        $this->assertSame($two, $lastRead['id']);
        $this->assertNull($this->decode($this->getJson("api/mangas/{$mangaId}", null, 'admin'))['data']['last_read']);
    }

    public function testHistoryHasOneItemPerMangaAndCanBeCleared(): void
    {
        $first  = $this->seedManga()['manga_id'];
        $second = $this->seedManga()['manga_id'];
        $a      = $this->seedChapter($first, '1.00');
        $b      = $this->seedChapter($first, '2.00');
        $c      = $this->seedChapter($second, '1.00');

        foreach ([$c, $b, $a] as $id) {
            $this->json('PUT', "api/chapters/{$id}/progress", ['page' => 1], 'user')->assertStatus(200);
        }

        $body = $this->decode($this->getJson('api/history'));
        $this->assertSame(2, $body['pager']['total']);
        $this->assertSame([$a, $c], array_column($body['data'], 'chapter_id'));
        $this->assertSame([], $this->decode($this->getJson('api/history', null, 'admin'))['data']);

        $this->json('DELETE', "api/history/{$first}", [], 'user')->assertStatus(200);
        $this->assertSame([$c], array_column($this->decode($this->getJson('api/history'))['data'], 'chapter_id'));

        $this->json('DELETE', 'api/history', [], 'user')->assertStatus(200);
        $this->assertSame([], $this->decode($this->getJson('api/history'))['data']);
    }

    public function testSortByViewsInPeriodIgnoresOldViews(): void
    {
        $old    = $this->seedManga(['views' => 50])['manga_id'];
        $recent = $this->seedManga()['manga_id'];
        $oldChapter = $this->seedChapter($old, '1.00');
        $chapter    = $this->seedChapter($recent, '1.00');

        $this->token('user');
        $userId = (int) db_connect()->table('users')->selectMax('id')->get()->getRow()->id;
        $past   = date('Y-m-d H:i:s', strtotime('-10 days'));
        $this->insert('chapter_views', ['user_id' => $userId, 'manga_id' => $old, 'chapter_id' => $oldChapter,
            'viewed_on' => substr($past, 0, 10), 'created_at' => $past]);
        $this->json('POST', "api/chapters/{$chapter}/view", [], 'user')->assertStatus(200);

        $week = $this->decode($this->getJson('api/mangas', ['sort' => 'views', 'period' => 'week']));
        $this->assertSame([$recent], array_column($week['data'], 'id'));
        $this->assertSame(1, $week['data'][0]['period_views']);
        $this->assertSame(1, $week['pager']['total']);

        $all = $this->decode($this->getJson('api/mangas', ['sort' => 'views', 'order' => 'desc']));
        $this->assertSame([$old, $recent], array_column($all['data'], 'id'));
    }

    public function testSortByLastChapterAndLatestChapters(): void
    {
        $first  = $this->seedManga()['manga_id'];
        $second = $this->seedManga()['manga_id'];
        $empty  = $this->seedManga()['manga_id'];
        $this->seedChapter($second, '1.00', '2026-01-01 10:00:00');
        foreach (['1.00', '2.00', '10.00'] as $number) {
            $this->seedChapter($first, $number, '2026-02-01 10:00:00');
        }

        $data = $this->decode($this->getJson('api/mangas', ['sort' => 'last_chapter']))['data'];
        $this->assertSame([$first, $second, $empty], array_column($data, 'id'));
        $this->assertSame([10.0, 2.0], array_map(floatval(...), array_column($data[0]['latest_chapters'], 'number')));
        $this->assertSame('2026-02-01T10:00:00+00:00', $data[0]['latest_chapters'][0]['created_at']);
    }

    public function testFilterByAllOrAnyCategory(): void
    {
        $both  = $this->seedManga();
        $other = $this->seedManga();
        $this->insert('manga_categories', ['manga_id' => $both['manga_id'], 'category_id' => $other['category_id']]);
        $ids = $both['category_id'] . ',' . $other['category_id'];

        $any = $this->decode($this->getJson('api/mangas', ['category_ids' => $ids]));
        $all = $this->decode($this->getJson('api/mangas', ['category_ids' => $ids, 'category_match' => 'all']));

        $this->assertSame(2, $any['pager']['total']);
        $this->assertSame([$both['manga_id']], array_column($all['data'], 'id'));
    }
}
