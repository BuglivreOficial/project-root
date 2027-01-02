<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Etapa 4: recurso "mangas" (busca, filtros, detalhes, capa, lixeira).
 *
 * @internal
 */
final class MangasTest extends ApiTestCase
{
    /**
     * Corpo válido mínimo para criar um mangá (capa por URL https).
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function validBody(array $overrides = []): array
    {
        $suffix = bin2hex(random_bytes(4));

        return array_merge([
            'names'        => ['Mangá ' . $suffix],
            'cover_url'    => 'https://example.com/' . $suffix . '.jpg',
            'synopsis'     => 'Uma sinopse.',
            'status'       => 'em_andamento',
            'author_id'    => $this->insert('authors', ['name' => 'A ' . $suffix, 'created_at' => date('Y-m-d H:i:s')]),
            'type_id'      => $this->insert('types', ['name' => 'T ' . $suffix, 'created_at' => date('Y-m-d H:i:s')]),
            'category_ids' => [$this->insert('categories', ['name' => 'C ' . $suffix, 'created_at' => date('Y-m-d H:i:s')])],
        ], $overrides);
    }

    public function testListRequiresAuthentication(): void
    {
        $this->call('GET', 'api/mangas')->assertStatus(401);
    }

    public function testCreateRequiresManagementPermission(): void
    {
        $this->json('POST', 'api/mangas', $this->validBody(), 'user')->assertStatus(403);
    }

    public function testCreateSuccess(): void
    {
        $body = $this->validBody();

        $result = $this->json('POST', 'api/mangas', $body);
        $result->assertStatus(201);

        $data = $this->decode($result)['data'];
        $this->assertSame($body['names'][0], $data['primary_name']);
        $this->assertCount(1, $data['names']);
        $this->assertTrue($data['names'][0]['is_primary']);
        $this->assertSame($body['cover_url'], $data['cover_url']);
        $this->assertSame('em_andamento', $data['status']);
        $this->assertSame(0, $data['chapters_count']);
        $this->assertSame($body['category_ids'][0], $data['categories'][0]['id']);
    }

    public function testCreateWithoutNamesFails(): void
    {
        $body = $this->validBody();
        unset($body['names']);

        $this->json('POST', 'api/mangas', $body)->assertStatus(422);
    }

    public function testCreateWithoutCoverFails(): void
    {
        $body = $this->validBody();
        unset($body['cover_url']);

        $this->json('POST', 'api/mangas', $body)->assertStatus(422);
    }

    public function testCreateWithInsecureCoverUrlFails(): void
    {
        $this->json('POST', 'api/mangas', $this->validBody(['cover_url' => 'http://example.com/x.jpg']))
            ->assertStatus(422);
    }

    public function testCreateWithInvalidStatusFails(): void
    {
        $this->json('POST', 'api/mangas', $this->validBody(['status' => 'invalido']))
            ->assertStatus(422);
    }

    public function testCreateWithUnknownAuthorFails(): void
    {
        $this->json('POST', 'api/mangas', $this->validBody(['author_id' => 999999]))
            ->assertStatus(422);
    }

    public function testCreateWithEmptyCategoriesFails(): void
    {
        $this->json('POST', 'api/mangas', $this->validBody(['category_ids' => []]))
            ->assertStatus(422);
    }

    public function testCreateWithDuplicateNamesFails(): void
    {
        $this->json('POST', 'api/mangas', $this->validBody(['names' => ['Igual', 'Igual']]))
            ->assertStatus(422);
    }

    public function testDuplicateNameReturnsConflict(): void
    {
        $name = 'Nome Unico ' . bin2hex(random_bytes(3));

        $this->json('POST', 'api/mangas', $this->validBody(['names' => [$name]]))->assertStatus(201);
        $this->json('POST', 'api/mangas', $this->validBody(['names' => [$name]]))->assertStatus(409);
    }

    public function testShowReturnsDetails(): void
    {
        $seed = $this->seedManga();

        $result = $this->getJson('api/mangas/' . $seed['manga_id']);
        $result->assertStatus(200);

        $data = $this->decode($result)['data'];
        $this->assertSame($seed['manga_id'], $data['id']);
        $this->assertArrayHasKey('chapters_count', $data);
        $this->assertNotNull($data['author']);
        $this->assertNotNull($data['type']);
    }

    public function testShowMissingReturnsNotFound(): void
    {
        $this->getJson('api/mangas/999999')->assertStatus(404);
    }

    public function testSearchFindsByName(): void
    {
        $seed = $this->seedManga();
        $name = db_connect()->table('manga_names')->where('manga_id', $seed['manga_id'])->get()->getRow()->name;

        $body = $this->decode($this->getJson('api/mangas?search=' . urlencode($name)));
        $this->assertSame(1, $body['pager']['total']);
        $this->assertSame($seed['manga_id'], $body['data'][0]['id']);
    }

    public function testFilterByStatus(): void
    {
        $this->seedManga(['status' => 'completo']);
        $this->seedManga(['status' => 'hiato']);

        $body = $this->decode($this->getJson('api/mangas?status=hiato'));
        $this->assertSame(1, $body['pager']['total']);
        $this->assertSame('hiato', $body['data'][0]['status']);
    }

    public function testFilterByCategory(): void
    {
        $seed = $this->seedManga();
        $this->seedManga();

        $body = $this->decode($this->getJson('api/mangas?category_ids=' . $seed['category_id']));
        $this->assertSame(1, $body['pager']['total']);
        $this->assertSame($seed['manga_id'], $body['data'][0]['id']);
    }

    public function testInvalidStatusFilterFails(): void
    {
        $this->getJson('api/mangas?status=x')->assertStatus(422);
    }

    public function testUpdateChangesStatusAndSynopsis(): void
    {
        $seed = $this->seedManga();

        $result = $this->json('PATCH', 'api/mangas/' . $seed['manga_id'], [
            'status'   => 'completo',
            'synopsis' => 'Nova sinopse.',
        ]);
        $result->assertStatus(200);

        $data = $this->decode($result)['data'];
        $this->assertSame('completo', $data['status']);
        $this->assertSame('Nova sinopse.', $data['synopsis']);
    }

    public function testOneshotIsSavedEditedAndFiltered(): void
    {
        $created = $this->json('POST', 'api/mangas', $this->validBody(['is_oneshot' => true]));
        $created->assertStatus(201);
        $oneshot = $this->decode($created)['data'];
        $this->assertTrue($oneshot['is_oneshot']);

        $other = $this->decode($this->json('POST', 'api/mangas', $this->validBody()))['data'];
        $this->assertFalse($other['is_oneshot']);

        foreach (['1' => $oneshot['id'], '0' => $other['id']] as $value => $id) {
            $rows = $this->decode($this->getJson('api/mangas', ['is_oneshot' => (string) $value], 'admin'))['data'];
            $this->assertSame([$id], array_column($rows, 'id'));
            $this->assertSame((bool) $value, $rows[0]['is_oneshot']);
        }
        $this->getJson('api/mangas', ['is_oneshot' => 'talvez'], 'admin')->assertStatus(422);

        // Editar outro campo não muda a marcação; o formulário multipart envia "0"
        $path = 'api/mangas/' . $oneshot['id'];
        $this->assertTrue($this->decode($this->json('PATCH', $path, ['status' => 'completo']))['data']['is_oneshot']);
        $this->assertFalse($this->decode($this->json('PATCH', $path, ['is_oneshot' => '0']))['data']['is_oneshot']);
        $this->assertFalse($this->decode($this->getJson($path, null, 'admin'))['data']['is_oneshot']);
        $this->json('PATCH', $path, ['is_oneshot' => 'talvez'])->assertStatus(422);
    }

    public function testUpdateWithoutFieldsFails(): void
    {
        $seed = $this->seedManga();

        $result = $this->json('PATCH', 'api/mangas/' . $seed['manga_id'], []);
        $this->assertSame(400, $result->response()->getStatusCode(), $result->getJSON());
    }

    public function testSoftDeleteMovesToTrash(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'];

        $deleted = $this->json('DELETE', $path);
        $deleted->assertStatus(200);
        $this->assertNotEmpty($this->decode($deleted)['purge_at']);

        $this->getJson($path)->assertStatus(404);

        $trash = $this->decode($this->getJson('api/mangas/trash', null, 'admin'));
        $this->assertContains($seed['manga_id'], array_column($trash['data'], 'id'));
    }

    public function testRestoreFromTrash(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'];

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('POST', $path . '/restore')->assertStatus(200);
        $this->getJson($path)->assertStatus(200);
    }

    public function testCannotReuseNameFromTrash(): void
    {
        $name = 'Fantasma ' . bin2hex(random_bytes(3));

        $created = $this->json('POST', 'api/mangas', $this->validBody(['names' => [$name]]));
        $id      = $this->decode($created)['data']['id'];

        $this->json('DELETE', 'api/mangas/' . $id)->assertStatus(200);

        $this->json('POST', 'api/mangas', $this->validBody(['names' => [$name]]))->assertStatus(409);
    }

    public function testForceDeleteRequiresSuperadmin(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'];

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force', [], 'admin')->assertStatus(403);
    }

    public function testForceDeleteRequiresConfirmation(): void
    {
        $seed = $this->seedManga();
        $path = 'api/mangas/' . $seed['manga_id'];

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force', [], 'superadmin')->assertStatus(400);
    }

    public function testForceDeleteRemovesRelatedRows(): void
    {
        $seed      = $this->seedManga();
        $mangaId  = $seed['manga_id'];
        $chapterId = $this->insert('chapters', [
            'manga_id'   => $mangaId,
            'number'     => '1.00',
            'title'      => 'Capítulo 1',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insert('pages', [
            'chapter_id' => $chapterId,
            'image'      => 'https://example.com/1.jpg',
            'position'   => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $path = 'api/mangas/' . $mangaId;
        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force?confirm=true', [], 'superadmin')->assertStatus(200);

        $db = db_connect();
        $this->assertSame(0, $db->table('manga_names')->where('manga_id', $mangaId)->countAllResults());
        $this->assertSame(0, $db->table('manga_categories')->where('manga_id', $mangaId)->countAllResults());
        $this->assertSame(0, $db->table('chapters')->where('manga_id', $mangaId)->countAllResults());
        $this->assertSame(0, $db->table('pages')->where('chapter_id', $chapterId)->countAllResults());
    }

    public function testForceDeleteOnlyFromTrash(): void
    {
        $seed = $this->seedManga();

        $this->json('DELETE', 'api/mangas/' . $seed['manga_id'] . '/force', [], 'superadmin')
            ->assertStatus(404);
    }

    public function testTrashRequiresManagementPermission(): void
    {
        $this->getJson('api/mangas/trash', null, 'user')->assertStatus(403);
    }
}
