<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Etapa 5: recurso "chapters" (capítulos de um mangá).
 *
 * @internal
 */
final class ChaptersTest extends ApiTestCase
{
    /**
     * Cria um capítulo direto no banco e devolve o id.
     */
    private function seedChapter(int $mangaId, string $number = '1.00', ?string $title = 'Capítulo 1'): int
    {
        return $this->insert('chapters', [
            'manga_id'   => $mangaId,
            'number'     => $number,
            'title'      => $title,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testListRequiresAuthentication(): void
    {
        $seed = $this->seedManga();

        $this->call('GET', 'api/mangas/' . $seed['manga_id'] . '/chapters')->assertStatus(401);
    }

    public function testListReturnsChapters(): void
    {
        $seed = $this->seedManga();
        $this->seedChapter($seed['manga_id'], '1.00');
        $this->seedChapter($seed['manga_id'], '2.00');

        $body = $this->decode($this->getJson('api/mangas/' . $seed['manga_id'] . '/chapters'));
        $this->assertSame(2, $body['pager']['total']);
        $this->assertSame('1.00', $body['data'][0]['number']);
    }

    public function testListForMissingMangaReturnsNotFound(): void
    {
        $this->getJson('api/mangas/999999/chapters')->assertStatus(404);
    }

    public function testCreateRequiresManagementPermission(): void
    {
        $seed = $this->seedManga();

        $this->json('POST', 'api/mangas/' . $seed['manga_id'] . '/chapters', ['number' => '1.00'], 'user')
            ->assertStatus(403);
    }

    public function testCreateSuccess(): void
    {
        $seed = $this->seedManga();

        $result = $this->json('POST', 'api/mangas/' . $seed['manga_id'] . '/chapters', [
            'number' => 1.5,
            'title'  => 'Começo',
        ]);
        $result->assertStatus(201);

        $data = $this->decode($result)['data'];
        $this->assertSame('1.50', $data['number']);
        $this->assertSame('Começo', $data['title']);
        $this->assertSame([], $data['pages']);
    }

    public function testCreateWithoutNumberFails(): void
    {
        $seed = $this->seedManga();

        $this->json('POST', 'api/mangas/' . $seed['manga_id'] . '/chapters', ['title' => 'x'])
            ->assertStatus(422);
    }

    public function testCreateWithInvalidNumberFails(): void
    {
        $seed = $this->seedManga();

        $this->json('POST', 'api/mangas/' . $seed['manga_id'] . '/chapters', ['number' => 'abc'])
            ->assertStatus(422);
    }

    public function testCreateWithNegativeNumberFails(): void
    {
        $seed = $this->seedManga();

        $this->json('POST', 'api/mangas/' . $seed['manga_id'] . '/chapters', ['number' => -1])
            ->assertStatus(422);
    }

    public function testChapterZeroComesBeforeChapterOne(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'] . '/chapters';
        $one  = $this->decode($this->json('POST', $path, ['number' => '1']))['data']['id'];

        $created = $this->json('POST', $path, ['number' => 0]);
        $created->assertStatus(201);
        $zero = $this->decode($created)['data'];
        $this->assertSame('0.00', $zero['number']);

        // "-0" é o mesmo capítulo.
        $this->json('POST', $path, ['number' => '-0'])->assertStatus(409);

        $this->assertSame($one, $this->decode($this->getJson('api/chapters/' . $zero['id']))['data']['next_id']);
        $this->assertSame($zero['id'], $this->decode($this->getJson('api/chapters/' . $one))['data']['previous_id']);
        $this->assertSame(
            $zero['id'],
            $this->decode($this->getJson('api/mangas/' . $seed['manga_id']))['data']['first_chapter_id'],
        );
    }

    public function testDuplicateNumberReturnsConflict(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'] . '/chapters';

        $this->json('POST', $path, ['number' => '3.00'])->assertStatus(201);
        $this->json('POST', $path, ['number' => '3.00'])->assertStatus(409);
    }

    public function testDuplicateNumberFromTrashReturnsConflict(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'] . '/chapters';

        $created = $this->json('POST', $path, ['number' => '4.00']);
        $id      = $this->decode($created)['data']['id'];

        $this->json('DELETE', 'api/chapters/' . $id)->assertStatus(200);

        $this->json('POST', $path, ['number' => '4.00'])->assertStatus(409);
    }

    public function testShowReturnsChapterWithPages(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $this->insert('pages', [
            'chapter_id' => $chapterId,
            'image'      => 'https://example.com/p1.jpg',
            'position'   => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $result = $this->getJson('api/chapters/' . $chapterId);
        $result->assertStatus(200);

        $data = $this->decode($result)['data'];
        $this->assertSame($chapterId, $data['id']);
        $this->assertCount(1, $data['pages']);
    }

    public function testShowMissingReturnsNotFound(): void
    {
        $this->getJson('api/chapters/999999')->assertStatus(404);
    }

    public function testUpdateChangesTitle(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $result = $this->json('PATCH', 'api/chapters/' . $chapterId, ['title' => 'Novo título']);
        $result->assertStatus(200);

        $this->assertSame('Novo título', $this->decode($result)['data']['title']);
    }

    public function testUpdateWithoutFieldsFails(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $this->json('PATCH', 'api/chapters/' . $chapterId, [])->assertStatus(400);
    }

    public function testSoftDeleteMovesToTrash(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $path      = 'api/chapters/' . $chapterId;

        $deleted = $this->json('DELETE', $path);
        $deleted->assertStatus(200);
        $this->assertNotEmpty($this->decode($deleted)['purge_at']);

        $this->getJson($path)->assertStatus(404);

        $trash = $this->decode($this->getJson('api/mangas/' . $seed['manga_id'] . '/chapters/trash', null, 'admin'));
        $this->assertContains($chapterId, array_column($trash['data'], 'id'));
    }

    public function testRestoreFromTrash(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $path      = 'api/chapters/' . $chapterId;

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('POST', $path . '/restore')->assertStatus(200);
        $this->getJson($path)->assertStatus(200);
    }

    public function testTrashRequiresManagementPermission(): void
    {
        $seed = $this->seedManga();

        $this->getJson('api/mangas/' . $seed['manga_id'] . '/chapters/trash', null, 'user')->assertStatus(403);
    }

    public function testForceDeleteRemovesPages(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $this->insert('pages', [
            'chapter_id' => $chapterId,
            'image'      => 'https://example.com/p1.jpg',
            'position'   => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $path = 'api/chapters/' . $chapterId;
        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force?confirm=true', [], 'superadmin')->assertStatus(200);

        $this->assertSame(0, db_connect()->table('pages')->where('chapter_id', $chapterId)->countAllResults());
        $this->assertSame(0, db_connect()->table('chapters')->where('id', $chapterId)->countAllResults());
    }

    public function testForceDeleteRequiresSuperadmin(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $path      = 'api/chapters/' . $chapterId;

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force', [], 'admin')->assertStatus(403);
    }

    public function testForceDeleteRequiresConfirmation(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $path      = 'api/chapters/' . $chapterId;

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force', [], 'superadmin')->assertStatus(400);
    }

    public function testForceDeleteOnlyFromTrash(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $this->json('DELETE', 'api/chapters/' . $chapterId . '/force', [], 'superadmin')->assertStatus(404);
    }
}
