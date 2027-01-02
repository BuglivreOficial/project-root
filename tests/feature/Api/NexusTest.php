<?php

declare(strict_types=1);

use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use Config\App;
use Config\Nexus;
use Config\Services;
use Tests\Support\ApiTestCase;

/**
 * Consulta ao nexustoons, com as respostas da Nexus simuladas.
 *
 * @internal
 */
final class NexusTest extends ApiTestCase
{
    private const WORK = [
        'id' => 893, 'slug' => 'obra', 'titulo' => 'Obra', 'tipo' => 'manhwa', 'status' => 'ongoing',
        'capa' => 'https://example.com/capa.webp', 'adulto' => false, 'capitulos' => 223, 'ano' => 2021,
        'autor' => 'Autor', 'ultimoCapituloEm' => '2026-11-29T21:00:00Z', 'link' => 'https://nexustoons.com/manhwa/obra',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        cache()->clean();
        $this->key('id', 'segredo');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Factories::reset('config');
        Services::resetSingle('curlrequest');
    }

    private function key(string $id, string $secret): void
    {
        $config               = new Nexus();
        $config->clientId     = $id;
        $config->clientSecret = $secret;
        Factories::injectMock('config', 'Nexus', $config);
    }

    /** @param array<string, mixed> $body */
    private function nexus(int $status, array $body = [], array $headers = [], int $calls = 1, ?string $adult = null): void
    {
        $response = (new Response(config(App::class)))->setStatusCode($status)->setBody(json_encode($body));
        foreach ($headers as $name => $value) {
            $response->setHeader($name, $value);
        }

        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->exactly($calls))->method('request')
            ->willReturnCallback(function (string $method, string $url, array $options) use ($response, $adult): Response {
                $this->assertSame('GET', $method);
                $this->assertStringStartsWith('https://nexustoons.com/api/v1/catalogo/obras', $url);
                $this->assertSame(['id', 'segredo', 'basic'], $options['auth']);
                $this->assertSame($adult, $options['query']['adulto'] ?? null);

                return $response;
            });
        Services::injectMock('curlrequest', $client);
    }

    public function testOnlyManagersCanQuery(): void
    {
        $this->nexus(200, [], [], 0);
        $this->getJson('api/admin/nexus/mangas', ['search' => 'Obra'])->assertStatus(403);
        $this->getJson('api/admin/nexus/mangas/893')->assertStatus(403);
    }

    public function testSearch(): void
    {
        $this->nexus(200, ['obras' => [self::WORK]]);
        $result = $this->getJson('api/admin/nexus/mangas', ['search' => 'Obra'], 'admin');

        $result->assertStatus(200);
        $data = $this->decode($result)['data'];
        $this->assertCount(1, $data);
        $this->assertSame(893, $data[0]['id']);
        $this->assertSame('Obra', $data[0]['name']);
        $this->assertSame('https://nexustoons.com/manhwa/obra', $data[0]['url']);
    }

    public function testEmptySearchDoesNotCallNexus(): void
    {
        $this->nexus(200, [], [], 0);
        $this->getJson('api/admin/nexus/mangas', ['search' => ' '], 'admin')->assertStatus(422);
    }

    public function testShowBringsTheLastChapter(): void
    {
        $this->nexus(200, [
            'obra'                => self::WORK,
            'titulosAlternativos' => [['idioma' => 'en', 'titulo' => 'Work']],
            'generos'             => [['nome' => 'Ação', 'slug' => 'acao']],
            'catalogos'           => ['anilist' => 140407, 'mangadex' => null],
            'ultimoCapitulo'      => ['numero' => '223.5', 'titulo' => null, 'publicadoEm' => '2026-11-29T21:00:00Z'],
        ]);
        $data = $this->decode($this->getJson('api/admin/nexus/mangas/893', null, 'admin'))['data'];

        $this->assertSame(['number' => '223.5', 'published_at' => '2026-11-29T21:00:00Z'], $data['last_chapter']);
        $this->assertSame(['Work'], $data['names']);
        $this->assertSame(['Ação'], $data['genres']);
        $this->assertSame(140407, $data['external_ids']['anilist']);
    }

    public function testShowWithoutChapters(): void
    {
        $this->nexus(200, ['obra' => self::WORK, 'ultimoCapitulo' => null]);
        $data = $this->decode($this->getJson('api/admin/nexus/mangas/893', null, 'admin'))['data'];
        $this->assertNull($data['last_chapter']);
    }

    public function testMissingKey(): void
    {
        $this->key('', '');
        $this->nexus(200, [], [], 0);
        $this->getJson('api/admin/nexus/mangas/893', null, 'admin')->assertStatus(503);
    }

    public function testWrongKeyIsNotRetried(): void
    {
        $this->nexus(401, ['error' => 'credenciais_invalidas']);
        $this->getJson('api/admin/nexus/mangas/893', null, 'admin')->assertStatus(502);
        $this->getJson('api/admin/nexus/mangas/893', null, 'admin')->assertStatus(502);
    }

    public function testRateLimit(): void
    {
        $this->nexus(429, ['error' => 'limite_excedido'], ['Retry-After' => '12']);
        $result = $this->getJson('api/admin/nexus/mangas/893', null, 'admin');
        $result->assertStatus(429);
        $result->assertHeader('Retry-After', '12');
    }

    public function testAdultAndMissingWorks(): void
    {
        $this->nexus(403, ['error' => 'obra_adulta']);
        $this->getJson('api/admin/nexus/mangas/893', null, 'admin')->assertStatus(403);

        $this->nexus(404, ['error' => 'nao_encontrada']);
        $this->getJson('api/admin/nexus/mangas/1', null, 'admin')->assertStatus(404);
    }

    public function testAdultWorksOnlyWhenAsked(): void
    {
        $work = ['adulto' => true] + self::WORK;

        $this->nexus(200, ['obras' => [$work]], [], 1, 'incluir');
        $rows = $this->decode($this->getJson('api/admin/nexus/mangas', ['search' => 'Obra', 'adult' => '1'], 'admin'))['data'];
        $this->assertTrue($rows[0]['adult']);

        $this->nexus(200, ['obra' => $work], [], 1, 'incluir');
        $this->getJson('api/admin/nexus/mangas/893', ['adult' => '1'], 'admin')->assertStatus(200);

        $this->nexus(200, ['obras' => [self::WORK]]);
        $this->getJson('api/admin/nexus/mangas', ['search' => 'Obra', 'adult' => '0'], 'admin')->assertStatus(200);

        $this->nexus(200, [], [], 0);
        $this->getJson('api/admin/nexus/mangas/893', ['adult' => 'talvez'], 'admin')->assertStatus(422);
    }

    public function testNetworkFailure(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willThrowException(HTTPException::forCurlError('28', 'timeout'));
        Services::injectMock('curlrequest', $client);
        $this->getJson('api/admin/nexus/mangas/893', null, 'admin')->assertStatus(502);
    }
}
