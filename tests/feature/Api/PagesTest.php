<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Etapa 6: recurso "pages" (páginas de um capítulo).
 *
 * Observação: testar envio de arquivos binários (multipart) e extração de CBZ
 * não é viável em ambiente CLI, pois CodeIgniter valida uploads com
 * is_uploaded_file(), que sempre retorna false fora de um upload HTTP real.
 * Por isso os cenários abaixo cobrem as rotas por URL https e as validações
 * comuns; o envio de arquivo/CBZ é conferido manualmente (ver doc/capitulos-paginas.md).
 *
 * @internal
 */
final class PagesTest extends ApiTestCase
{
    private function seedChapter(int $mangaId): int
    {
        return $this->insert('chapters', [
            'manga_id'   => $mangaId,
            'number'     => '1.00',
            'title'      => 'Capítulo 1',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Insere uma página direto no banco.
     */
    private function seedPage(int $chapterId, int $position, string $image = 'https://example.com/p.jpg'): int
    {
        return $this->insert('pages', [
            'chapter_id' => $chapterId,
            'image'      => $image,
            'position'   => $position,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testCreateRequiresManagementPermission(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $this->json('POST', 'api/chapters/' . $chapterId . '/pages', ['urls' => ['https://example.com/a.jpg']], 'user')
            ->assertStatus(403);
    }

    public function testCreateWithUrlsSuccess(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $result = $this->json('POST', 'api/chapters/' . $chapterId . '/pages', [
            'urls' => ['https://example.com/a.jpg', 'https://example.com/b.jpg'],
        ]);
        $result->assertStatus(201);

        $data = $this->decode($result)['data'];
        $this->assertCount(2, $data);
        $this->assertSame(1, $data[0]['position']);
        $this->assertSame('https://example.com/a.jpg', $data[0]['image_url']);
    }

    public function testCreateWithoutPagesFails(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $this->json('POST', 'api/chapters/' . $chapterId . '/pages', [])->assertStatus(422);
    }

    public function testCreateWithInsecureUrlFails(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $this->json('POST', 'api/chapters/' . $chapterId . '/pages', ['urls' => ['http://example.com/a.jpg']])
            ->assertStatus(422);
    }

    public function testCreateForMissingChapterReturnsNotFound(): void
    {
        $this->json('POST', 'api/chapters/999999/pages', ['urls' => ['https://example.com/a.jpg']])
            ->assertStatus(404);
    }

    public function testReorderSuccess(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $first     = $this->seedPage($chapterId, 1);
        $second    = $this->seedPage($chapterId, 2);

        $result = $this->json('PUT', 'api/chapters/' . $chapterId . '/pages/order', [
            'order' => [$second, $first],
        ]);
        $result->assertStatus(200);

        $data = $this->decode($result)['data'];
        $this->assertSame($second, $data[0]['id']);
        $this->assertSame(1, $data[0]['position']);
        $this->assertSame($first, $data[1]['id']);
        $this->assertSame(2, $data[1]['position']);
    }

    public function testReorderRequiresAllPages(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $first     = $this->seedPage($chapterId, 1);
        $this->seedPage($chapterId, 2);

        $this->json('PUT', 'api/chapters/' . $chapterId . '/pages/order', ['order' => [$first]])
            ->assertStatus(422);
    }

    public function testReorderWithInvalidItemFails(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $this->seedPage($chapterId, 1);

        $this->json('PUT', 'api/chapters/' . $chapterId . '/pages/order', ['order' => ['abc']])
            ->assertStatus(422);
    }

    public function testDeletePage(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $pageId    = $this->seedPage($chapterId, 1);

        $this->json('DELETE', 'api/pages/' . $pageId)->assertStatus(200);

        $this->assertSame(0, db_connect()->table('pages')->where('id', $pageId)->countAllResults());
    }

    public function testDeleteMissingPageReturnsNotFound(): void
    {
        $this->json('DELETE', 'api/pages/999999')->assertStatus(404);
    }

    public function testDeletePageRequiresManagementPermission(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $pageId    = $this->seedPage($chapterId, 1);

        $this->json('DELETE', 'api/pages/' . $pageId, [], 'user')->assertStatus(403);
    }

    public function testCbzWithoutFileFails(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);

        $this->json('POST', 'api/chapters/' . $chapterId . '/pages/cbz')->assertStatus(422);
    }

    public function testCbzConflictWhenChapterAlreadyHasPages(): void
    {
        $seed      = $this->seedManga();
        $chapterId = $this->seedChapter($seed['manga_id']);
        $this->seedPage($chapterId, 1);

        $this->json('POST', 'api/chapters/' . $chapterId . '/pages/cbz')->assertStatus(409);
    }

    public function testCbzForMissingChapterReturnsNotFound(): void
    {
        $this->json('POST', 'api/chapters/999999/pages/cbz')->assertStatus(404);
    }
}
