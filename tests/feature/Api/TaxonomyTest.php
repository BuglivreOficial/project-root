<?php

declare(strict_types=1);

use Tests\Support\ApiTestCase;

/**
 * Etapas 1-3: tipos, autores e categorias compartilham o mesmo contrato
 * (list/show/create/update/delete/trash/restore/force).
 *
 * @internal
 */
final class TaxonomyTest extends ApiTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function resources(): array
    {
        return [
            'types'      => ['types'],
            'authors'    => ['authors'],
            'categories' => ['categories'],
            'collections' => ['collections'],
        ];
    }

    /**
     * @dataProvider resources
     */
    public function testListRequiresAuthentication(string $resource): void
    {
        $this->call('GET', 'api/' . $resource)->assertStatus(401);
    }

    /**
     * @dataProvider resources
     */
    public function testListReturnsPaginatedData(string $resource): void
    {
        $this->insert($resource, ['name' => 'Alpha', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insert($resource, ['name' => 'Beta', 'created_at' => date('Y-m-d H:i:s')]);

        $result = $this->getJson('api/' . $resource, null, 'admin');
        $result->assertStatus(200);

        $body = $this->decode($result);
        $this->assertArrayHasKey('pager', $body);
        $this->assertSame(2, $body['pager']['total']);
    }

    /**
     * @dataProvider resources
     */
    public function testSearchFiltersByName(string $resource): void
    {
        $this->insert($resource, ['name' => 'Gato', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insert($resource, ['name' => 'Cachorro', 'created_at' => date('Y-m-d H:i:s')]);

        $body = $this->decode($this->getJson('api/' . $resource . '?search=gato', null, 'admin'));
        $this->assertSame(1, $body['pager']['total']);
        $this->assertSame('Gato', $body['data'][0]['name']);
    }

    /**
     * @dataProvider resources
     */
    public function testCreateRequiresManagementPermission(string $resource): void
    {
        $this->json('POST', 'api/' . $resource, ['name' => 'Novo'], 'user')
            ->assertStatus(403);
    }

    /**
     * @dataProvider resources
     */
    public function testValidationRejectsShortName(string $resource): void
    {
        $this->json('POST', 'api/' . $resource, ['name' => 'x'])
            ->assertStatus(422);
    }

    /**
     * @dataProvider resources
     */
    public function testDuplicateNameReturnsConflict(string $resource): void
    {
        $this->json('POST', 'api/' . $resource, ['name' => 'Duplicado'])->assertStatus(201);

        $result = $this->json('POST', 'api/' . $resource, ['name' => 'Duplicado']);
        $result->assertStatus(409);
    }

    /**
     * @dataProvider resources
     */
    public function testFullLifecycle(string $resource): void
    {
        $path = 'api/' . $resource;

        $created = $this->json('POST', $path, ['name' => 'Ciclo']);
        $created->assertStatus(201);
        $id = $this->decode($created)['data']['id'];

        $this->getJson($path . '/' . $id, null, 'admin')->assertStatus(200);

        $updated = $this->json('PATCH', $path . '/' . $id, ['name' => 'Ciclo editado']);
        $updated->assertStatus(200);
        $this->assertSame('Ciclo editado', $this->decode($updated)['data']['name']);

        $this->json('DELETE', $path . '/' . $id)->assertStatus(200);

        // Some da listagem normal e do show.
        $this->getJson($path . '/' . $id, null, 'admin')->assertStatus(404);

        $trash = $this->getJson($path . '/trash', null, 'admin');
        $trash->assertStatus(200);
        $ids = array_column($this->decode($trash)['data'], 'id');
        $this->assertContains($id, $ids);

        // Restaura e volta a aparecer.
        $this->json('POST', $path . '/' . $id . '/restore')->assertStatus(200);
        $this->getJson($path . '/' . $id, null, 'admin')->assertStatus(200);

        // Exclusão definitiva (superadmin) direto da lixeira precisa de novo soft delete.
        $this->json('DELETE', $path . '/' . $id)->assertStatus(200);
        $this->json('DELETE', $path . '/' . $id . '/force?confirm=true', [], 'superadmin')->assertStatus(200);
        $this->getJson($path . '/' . $id, null, 'admin')->assertStatus(404);
    }

    /**
     * @dataProvider resources
     */
    public function testForceDeleteRequiresSuperadmin(string $resource): void
    {
        $id = $this->insert($resource, [
            'name'       => 'F' . bin2hex(random_bytes(3)),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $path = 'api/' . $resource . '/' . $id;

        $this->json('DELETE', $path)->assertStatus(200);
        $this->json('DELETE', $path . '/force', [], 'admin')->assertStatus(403);
    }

    /**
     * @dataProvider resources
     */
    public function testForceDeleteOnlyFromTrash(string $resource): void
    {
        $id = $this->insert($resource, [
            'name'       => 'T' . bin2hex(random_bytes(3)),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->json('DELETE', 'api/' . $resource . '/' . $id . '/force', [], 'superadmin')
            ->assertStatus(404);
    }

    /**
     * @dataProvider resources
     */
    public function testTrashRequiresManagementPermission(string $resource): void
    {
        $this->getJson('api/' . $resource . '/trash', null, 'user')->assertStatus(403);
    }

    /**
     * @dataProvider resources
     */
    public function testCannotReuseNameFromTrash(string $resource): void
    {
        $path = 'api/' . $resource;

        $created = $this->json('POST', $path, ['name' => 'Fantasma']);
        $id      = $this->decode($created)['data']['id'];

        $this->json('DELETE', $path . '/' . $id)->assertStatus(200);

        // Criar outro com o mesmo nome (ainda na lixeira) → 409 pedindo restauração.
        $this->json('POST', $path, ['name' => 'Fantasma'])->assertStatus(409);
    }
}
