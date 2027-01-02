<?php

declare(strict_types=1);

use App\Libraries\MediaStorage;
use App\Libraries\R2Client;
use App\Libraries\StorageException;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Media;
use Tests\Support\ApiTestCase;

/**
 * Armazenamento das imagens, local e no R2. Os testes do R2 precisam de um servidor
 * compatível com S3 em R2_TEST_ENDPOINT (ver doc/vps-e-r2.md); sem ele, são pulados.
 *
 * @internal
 */
final class MediaTest extends ApiTestCase
{
    use StreamFilterTrait;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir() . '/media_' . bin2hex(random_bytes(4));
        mkdir($this->base);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Factories::reset('config');
    }

    private function config(string $driver, string $secret = ''): Media
    {
        $config            = new Media();
        $config->driver    = $driver;
        $config->endpoint  = (string) getenv('R2_TEST_ENDPOINT');
        $config->bucket    = (string) getenv('R2_TEST_BUCKET');
        $config->accessKey = (string) getenv('R2_TEST_ACCESS_KEY_ID');
        $config->secretKey = $secret ?: (string) getenv('R2_TEST_SECRET_ACCESS_KEY');
        $config->publicUrl = 'https://img.example.com';
        Factories::injectMock('config', Media::class, $config);

        return $config;
    }

    private function needR2(): void
    {
        if (getenv('R2_TEST_ENDPOINT') === false) {
            $this->markTestSkipped('Sem R2_TEST_ENDPOINT.');
        }
    }

    private function image(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        // PNG 1x1 com bytes extras, para cada arquivo ser diferente.
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true) . random_bytes(50));

        return $path;
    }

    public function testLocalStorageKeepsWorking(): void
    {
        $this->config('local');
        $storage = new MediaStorage($this->base);
        $tmp     = $this->image();

        [$path] = $storage->storeFiles([['path' => $tmp, 'mime' => $storage->detectImageFile($tmp)]], 'mangas/1');

        $this->assertMatchesRegularExpression('#^mangas/1/[0-9a-f]{32}\.png$#', $path);
        $this->assertFileExists($this->base . '/' . $path);
        $this->assertSame(0644, fileperms($this->base . '/' . $path) & 0777);
        $this->assertStringEndsWith('/uploads/' . $path, $storage->url($path));

        $storage->deleteMany([$path, null, '', 'https://example.com/a.jpg']);
        $this->assertFileDoesNotExist($this->base . '/' . $path);
    }

    public function testR2RequiresConfiguration(): void
    {
        $config            = new Media();
        $config->accessKey = '';
        $this->expectException(StorageException::class);
        new R2Client($config);
    }

    public function testR2UrlComesFromPublicDomain(): void
    {
        $this->config('r2');
        $this->assertSame('https://img.example.com/mangas/a.jpg', (new MediaStorage())->url('mangas/a.jpg'));
    }

    public function testR2StoresListsAndDeletes(): void
    {
        $this->needR2();
        $client  = new R2Client($this->config('r2'));
        $storage = new MediaStorage($this->base);
        $files   = array_map(fn () => ['path' => $this->image(), 'mime' => 'image/png'], range(1, 20));
        $hashes  = array_map(static fn (array $file) => md5_file($file['path']), $files);
        $dir     = 'mangas/' . bin2hex(random_bytes(4)) . '/com espaço';

        $paths = $storage->storeFiles($files, $dir);

        $this->assertCount(20, $paths);
        $this->assertFileDoesNotExist($files[0]['path']);
        $this->assertSame([], array_diff($paths, array_keys($client->all())));
        $this->assertCount(20, array_unique($hashes));

        $storage->deleteMany($paths);
        $this->assertSame([], array_intersect($paths, array_keys($client->all())));
    }

    public function testR2FailureIsReported(): void
    {
        $this->needR2();
        $this->config('r2', 'chave-errada');

        $this->expectException(StorageException::class);
        (new MediaStorage($this->base))->storeFiles([['path' => $this->image(), 'mime' => 'image/png']], 'mangas');
    }

    public function testSyncCopiesUploadsAndChecksDatabase(): void
    {
        $this->needR2();
        $client = new R2Client($this->config('local'));
        $key    = 'mangas/' . bin2hex(random_bytes(8)) . '.png';
        $file   = FCPATH . 'uploads/' . $key;
        @mkdir(dirname($file), 0755, true);
        rename($this->image(), $file);
        $this->seedManga(['cover' => $key]);

        try {
            command('media:sync --check');
            $this->assertArrayNotHasKey($key, $client->all());
            $this->assertStringContainsString($key, $this->getStreamFilterBuffer());

            $this->resetStreamFilterBuffer();
            command('media:sync');
            $this->assertSame(filesize($file), $client->all()[$key] ?? null);
            $this->assertStringContainsString('Todas as imagens', $this->getStreamFilterBuffer());
            $this->assertFileExists($file);
        } finally {
            unlink($file);
            $client->delete([$key]);
        }
    }
}
