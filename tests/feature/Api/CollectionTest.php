<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Coleções: ordem de leitura, próxima parte, busca e bloqueio 18+.
 *
 * @internal
 */
final class CollectionTest extends ApiTestCase
{
    /** @param list<int> $mangaIds */
    private function collection(string $name, array $mangaIds): int
    {
        $result = $this->json('POST', 'api/collections', ['name' => $name]);
        $result->assertStatus(201);
        $id = $this->decode($result)['data']['id'];
        $this->json('PUT', "api/collections/{$id}/mangas", ['manga_ids' => $mangaIds])->assertStatus(200);

        return $id;
    }

    private function chapter(int $mangaId, int $number = 1): int
    {
        return $this->insert('chapters', ['manga_id' => $mangaId, 'number' => $number, 'created_at' => date('Y-m-d H:i:s')]);
    }

    public function testKeepsTheReadingOrder(): void
    {
        [$a, $b, $c] = [$this->seedManga()['manga_id'], $this->seedManga()['manga_id'], $this->seedManga()['manga_id']];
        $id          = $this->collection('Série', [$c, $a, $b]);

        $data = $this->decode($this->getJson("api/collections/{$id}"))['data'];
        $this->assertSame([$c, $a, $b], array_column($data['mangas'], 'id'));
        $this->assertSame([1, 2, 3], array_column($data['mangas'], 'position'));
        $this->assertSame(3, $data['mangas_count']);
        $this->assertSame($data['mangas'][0]['cover_url'], $data['cover_url']);

        $this->json('PUT', "api/collections/{$id}/mangas", ['manga_ids' => [$b, $c]])->assertStatus(200);
        $manga = $this->decode($this->getJson("api/mangas/{$c}"))['data'];
        $this->assertSame('Série', $manga['collections'][0]['name']);
        $this->assertSame([$b, $c], array_column($manga['collections'][0]['mangas'], 'id'));
        $this->assertSame([], $this->decode($this->getJson("api/mangas/{$a}"))['data']['collections']);
    }

    public function testNewPartGoesLast(): void
    {
        [$a, $b] = [$this->seedManga()['manga_id'], $this->seedManga()['manga_id']];
        $id      = $this->collection('Série', []);

        $this->json('POST', "api/collections/{$id}/mangas", ['manga_id' => $b])->assertStatus(201);
        $result = $this->json('POST', "api/collections/{$id}/mangas", ['manga_id' => $a]);
        $result->assertStatus(201);
        $this->assertSame([$b, $a], array_column($this->decode($result)['data']['mangas'], 'id'));
        $again = $this->json('POST', "api/collections/{$id}/mangas", ['manga_id' => $b]);
        $again->assertStatus(200);
        $this->assertSame([$b, $a], array_column($this->decode($again)['data']['mangas'], 'id'));
        $this->json('POST', "api/collections/{$id}/mangas", ['manga_id' => 999])->assertStatus(422);
        $this->json('POST', 'api/collections/999/mangas', ['manga_id' => $a])->assertStatus(404);
        $this->json('POST', "api/collections/{$id}/mangas", ['manga_id' => $a], 'user')->assertStatus(403);

        $this->json('DELETE', "api/collections/{$id}/mangas/{$b}", [], 'user')->assertStatus(403);
        foreach ([1, 2] as $_) {
            $removed = $this->json('DELETE', "api/collections/{$id}/mangas/{$b}");
            $removed->assertStatus(200);
            $this->assertSame([$a], array_column($this->decode($removed)['data']['mangas'], 'id'));
        }
        $this->json('DELETE', "api/collections/999/mangas/{$b}")->assertStatus(404);
        $this->getJson("api/mangas/{$b}")->assertStatus(200);
    }

    public function testRejectsInvalidLists(): void
    {
        $manga = $this->seedManga()['manga_id'];
        $trash = $this->seedManga(['deleted_at' => date('Y-m-d H:i:s')])['manga_id'];
        $id    = $this->collection('Série', [$manga]);

        foreach ([null, 'x', [$manga, $manga], [999], [$trash], [0], ['a'], range(1, 201)] as $ids) {
            $this->json('PUT', "api/collections/{$id}/mangas", ['manga_ids' => $ids])->assertStatus(422);
        }
        $this->json('PUT', 'api/collections/999/mangas', ['manga_ids' => []])->assertStatus(404);
        $this->json('PUT', "api/collections/{$id}/mangas", ['manga_ids' => []], 'user')->assertStatus(403);
        $this->assertCount(1, $this->decode($this->getJson("api/collections/{$id}"))['data']['mangas']);
    }

    public function testLastChapterLeadsToTheNextPart(): void
    {
        [$a, $b, $c] = [$this->seedManga()['manga_id'], $this->seedManga()['manga_id'], $this->seedManga()['manga_id']];
        $first       = $this->chapter($a);
        $last        = $this->chapter($a, 2);
        $this->chapter($b, 2);
        $next = $this->chapter($b, 1);
        $this->collection('Série', [$a, $b, $c]);

        $this->assertNull($this->decode($this->getJson("api/chapters/{$first}"))['data']['next_part']);
        $part = $this->decode($this->getJson("api/chapters/{$last}"))['data']['next_part'];
        $this->assertSame([$b, $next], [$part['manga_id'], $part['chapter_id']]);
        // A parte seguinte ainda não tem capítulo
        $second = $this->decode($this->getJson("api/chapters/{$next}"))['data']['next_id'];
        $this->assertNull($this->decode($this->getJson("api/chapters/{$second}"))['data']['next_part']);
    }

    public function testAdultPartsAreHidden(): void
    {
        $free  = $this->seedManga()['manga_id'];
        $adult = $this->seedManga(['adult' => 1])['manga_id'];
        $start = $this->chapter($free);
        $this->chapter($adult);
        $mixed = $this->collection('Mista', [$adult, $free]);
        $hot   = $this->collection('Proibida', [$adult]);
        $this->collection('Ordem', [$free, $adult]);

        $data = $this->decode($this->getJson("api/collections/{$mixed}"))['data'];
        $this->assertSame([$free], array_column($data['mangas'], 'id'));
        $this->assertSame(1, $data['mangas'][0]['position']);
        $this->assertSame(1, $data['mangas_count']);
        $this->getJson("api/collections/{$hot}")->assertStatus(404);
        $this->assertSame(['Mista', 'Ordem'], array_column($this->decode($this->getJson('api/collections'))['data'], 'name'));
        $this->assertNull($this->decode($this->getJson("api/chapters/{$start}"))['data']['next_part']);
        $this->assertSame(0, $this->decode($this->getJson('api/mangas?search=proibida'))['pager']['total']);

        $this->json('PUT', 'api/profile/birth-date', ['birth_date' => '1990-01-01'], 'user')->assertStatus(200);
        $this->getJson("api/collections/{$hot}")->assertStatus(200);
        $this->assertSame(3, $this->decode($this->getJson('api/collections'))['pager']['total']);
        $this->assertNotNull($this->decode($this->getJson("api/chapters/{$start}"))['data']['next_part']);
    }

    public function testEmptyCollectionIsOnlyForManagers(): void
    {
        $id = $this->collection('Vazia', []);
        $this->getJson("api/collections/{$id}")->assertStatus(404);
        $this->getJson("api/collections/{$id}", null, 'admin')->assertStatus(200);
    }

    public function testSearchFindsByCollectionName(): void
    {
        $in = $this->seedManga()['manga_id'];
        $this->seedManga();
        $this->collection('Dragões', [$in]);

        $this->assertSame([$in], array_column($this->decode($this->getJson('api/mangas', ['search' => 'Drag']))['data'], 'id'));
    }

    public function testTrashedMangaReturnsToItsPlace(): void
    {
        [$a, $b, $c] = [$this->seedManga()['manga_id'], $this->seedManga()['manga_id'], $this->seedManga()['manga_id']];
        $id          = $this->collection('Série', [$c, $b, $a]);

        // Primeira e segunda partes na lixeira; a nova ordem é gravada sem elas
        $this->json('DELETE', "api/mangas/{$c}")->assertStatus(200);
        $this->json('DELETE', "api/mangas/{$b}")->assertStatus(200);
        $this->assertSame([$a], array_column($this->decode($this->getJson("api/collections/{$id}"))['data']['mangas'], 'id'));
        $this->json('PUT', "api/collections/{$id}/mangas", ['manga_ids' => [$a]])->assertStatus(200);
        $this->json('POST', "api/mangas/{$c}/restore")->assertStatus(200);
        $this->json('POST', "api/mangas/{$b}/restore")->assertStatus(200);
        $this->assertSame([$c, $b, $a], array_column($this->decode($this->getJson("api/collections/{$id}"))['data']['mangas'], 'id'));
    }

    public function testRemovingCollectionKeepsMangas(): void
    {
        $manga = $this->seedManga()['manga_id'];
        $id    = $this->collection('Série', [$manga]);

        $this->json('DELETE', "api/collections/{$id}")->assertStatus(200);
        $this->assertSame([], $this->decode($this->getJson("api/mangas/{$manga}"))['data']['collections']);
        $this->json('DELETE', "api/collections/{$id}/force?confirm=true", [], 'superadmin')->assertStatus(200);
        $this->dontSeeInDatabase('collection_mangas', ['collection_id' => $id]);
        $this->getJson("api/mangas/{$manga}")->assertStatus(200);

        $old = $this->collection('Vencida', [$manga]);
        db_connect()->table('collections')->where('id', $old)->update(['deleted_at' => '2020-01-01 00:00:00', 'purge_at' => '2020-02-01 00:00:00']);
        command('catalog:purge');
        $this->dontSeeInDatabase('collections', ['id' => $old]);
        $this->seeInDatabase('mangas', ['id' => $manga]);
    }
}
