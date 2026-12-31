<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Base dos testes de API do catálogo.
 *
 * Cada método de teste roda com o banco recriado do zero (migrations de
 * todos os namespaces: App, Shield e Settings) e fornece atalhos para
 * autenticar via Bearer Token em um determinado grupo.
 */
abstract class ApiTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    /** Migra todos os namespaces (App + Shield + Settings). */
    protected $namespace = null;

    /** Recria o banco a cada método de teste. */
    protected $refresh = true;

    /** @var array<string, string> cache de token por grupo */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tokens = [];
        $this->resetGlobals();
    }

    /**
     * Limpa os superglobais de request para evitar vazamento entre chamadas
     * no mesmo processo de teste (o FeatureTestTrait só zera a sessão).
     *
     * O FeatureTestTrait grava o corpo de POST no serviço "superglobals", que
     * mantém cópia própria separada de $_POST. Sem limpá-lo, um PATCH/DELETE
     * herdaria o corpo do último POST do mesmo processo, pois o controlador
     * lê getPost() (que consulta esse serviço).
     */
    private function resetGlobals(): void
    {
        $_GET     = [];
        $_POST    = [];
        $_REQUEST = [];

        $globals = service('superglobals');
        $globals->setGetArray([]);
        $globals->setPostArray([]);
        $globals->setRequestArray([]);
    }

    /**
     * Cria um usuário do grupo informado e devolve um Bearer Token válido.
     */
    protected function token(string $group = 'user'): string
    {
        if (isset($this->tokens[$group])) {
            return $this->tokens[$group];
        }

        $users  = model(UserModel::class);
        $suffix = bin2hex(random_bytes(5));

        $user = new User([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.com',
            'password' => 'passw0rd123',
        ]);

        $users->save($user);
        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        return $this->tokens[$group] = $user->generateAccessToken('test')->raw_token;
    }

    /**
     * Autentica a próxima requisição com o token do grupo informado.
     */
    protected function asUser(string $group = 'user'): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token($group)]);
    }

    /**
     * Dispara uma requisição JSON autenticada.
     *
     * @param array<string, mixed> $body
     */
    protected function json(string $method, string $path, array $body = [], string $group = 'admin'): TestResponse
    {
        $this->resetGlobals();

        return $this->asUser($group)
            ->withBodyFormat('json')
            ->call($method, $path, $body);
    }

    /**
     * Dispara uma requisição GET autenticada.
     *
     * @param array<string, mixed>|null $params
     */
    protected function getJson(string $path, ?array $params = null, string $group = 'user'): TestResponse
    {
        $this->resetGlobals();

        return $this->asUser($group)->call('GET', $path, $params);
    }

    /**
     * Cria um registro direto no banco (sem passar pela API) e devolve o id.
     *
     * @param array<string, mixed> $data
     */
    protected function insert(string $table, array $data): int
    {
        $db = db_connect();
        $db->table($table)->insert($data);

        return (int) $db->insertID();
    }

    /**
     * Cria as peças mínimas de um mangá (autor, tipo, categorias) e o mangá.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array{manga_id: int, author_id: int, type_id: int, category_id: int}
     */
    protected function seedManga(array $overrides = []): array
    {
        $suffix = bin2hex(random_bytes(3));

        $authorId   = $this->insert('authors', ['name' => 'Autor ' . $suffix, 'created_at' => date('Y-m-d H:i:s')]);
        $typeId     = $this->insert('types', ['name' => 'Tipo ' . $suffix, 'created_at' => date('Y-m-d H:i:s')]);
        $categoryId = $this->insert('categories', ['name' => 'Cat ' . $suffix, 'created_at' => date('Y-m-d H:i:s')]);

        $mangaId = $this->insert('mangas', array_merge([
            'cover'      => 'https://example.com/' . $suffix . '.jpg',
            'synopsis'   => 'Sinopse de teste.',
            'status'     => 'em_andamento',
            'adult'      => 0,
            'author_id'  => $authorId,
            'type_id'    => $typeId,
            'created_at' => date('Y-m-d H:i:s'),
        ], $overrides));

        $this->insert('manga_names', [
            'manga_id'   => $mangaId,
            'name'       => 'Manga ' . $suffix,
            'is_primary' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->insert('manga_categories', ['manga_id' => $mangaId, 'category_id' => $categoryId]);

        return [
            'manga_id'    => $mangaId,
            'author_id'   => $authorId,
            'type_id'     => $typeId,
            'category_id' => $categoryId,
        ];
    }

    /**
     * Atalho para decodificar o corpo JSON de uma resposta.
     *
     * @return array<string, mixed>
     */
    protected function decode(TestResponse $result): array
    {
        return json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
    }
}
