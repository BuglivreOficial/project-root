<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Media;
use RuntimeException;

/**
 * Armazena e valida os arquivos enviados (capas e páginas), em public/uploads
 * ou no Cloudflare R2 (ver Config\Media). O banco guarda o mesmo caminho relativo
 * nos dois casos.
 *
 * Regras de segurança:
 *  - confere o MIME real do arquivo (finfo) e confirma que é uma imagem válida;
 *  - converte AVIF em WEBP, que todos os celulares abrem;
 *  - ignora o nome original e gera o nome no servidor;
 *  - grava apenas dentro do diretório base (sem path traversal).
 */
final class MediaStorage
{
    /** @var array<string, string> MIME => extensão. */
    private const EXT = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    private string $basePath;
    private Media $config;
    private ?R2Client $r2 = null;

    public function __construct(?string $basePath = null)
    {
        $this->config   = config(Media::class);
        $this->basePath = rtrim($basePath ?? FCPATH . 'uploads', '/\\');
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    /**
     * Confere o conteúdo real do arquivo e devolve o MIME detectado,
     * ou null se não for uma imagem aceita / ultrapassar o tamanho máximo.
     */
    public function detectImage(UploadedFile $file): ?string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return null;
        }

        $path = $file->getTempName();

        if (! is_file($path) || filesize($path) > config('Catalog')->imageMaxSize) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo ? (finfo_file($finfo, $path) ?: null) : null;

        if ($finfo !== false) {
            finfo_close($finfo);
        }

        if ($mime === null || ! in_array($mime, config('Catalog')->imageMimes, true)) {
            return null;
        }

        // getimagesize confirma que o conteúdo é mesmo uma imagem.
        if (@getimagesize($path) === false) {
            return null;
        }

        return $mime;
    }

    /**
     * Valida e grava uma imagem enviada.
     *
     * @param string $directory Subpasta dentro de uploads (ex.: "mangas").
     *
     * @return string Caminho relativo gravado (ex.: "mangas/ab12.jpg").
     */
    public function storeImage(UploadedFile $file, string $directory, string $prefix = ''): string
    {
        $mime = $this->detectImage($file);

        if ($mime === null) {
            throw new RuntimeException('Arquivo de imagem inválido.');
        }

        return $this->storeFiles([['path' => $file->getTempName(), 'mime' => $mime]], $directory, $prefix)[0];
    }

    /**
     * Valida (sem gravar) e devolve o MIME de um caminho temporário qualquer.
     * Usado na extração de CBZ, onde o conteúdo vem de dentro do ZIP.
     */
    public function detectImageFile(string $path): ?string
    {
        if (! is_file($path) || filesize($path) > config('Catalog')->imageMaxSize) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo ? (finfo_file($finfo, $path) ?: null) : null;

        if ($finfo !== false) {
            finfo_close($finfo);
        }

        if ($mime === null || ! in_array($mime, config('Catalog')->imageMimes, true)) {
            return null;
        }

        if (@getimagesize($path) === false) {
            return null;
        }

        return $mime;
    }

    /**
     * Grava arquivos temporários já validados, todos ou nenhum. Os temporários são removidos.
     *
     * @throws StorageException falha do servidor
     * @throws RuntimeException AVIF que não pôde ser lido
     *
     * @param list<array{path: string, mime: string}> $files
     *
     * @return list<string> Caminhos relativos gravados, na mesma ordem.
     */
    public function storeFiles(array $files, string $directory, string $prefix = ''): array
    {
        $directory = trim($directory, '/\\');
        $targets   = [];

        try {
            foreach ($files as $i => $file) {
                if ($file['mime'] === 'image/avif') {
                    $files[$i] = $this->convertAvif($file['path']);
                }
            }
        } catch (RuntimeException $e) {
            foreach ($files as $file) {
                @unlink($file['path']);
            }

            throw $e;
        }

        foreach ($files as $file) {
            $targets[$directory . '/' . $prefix . bin2hex(random_bytes(16)) . '.' . self::EXT[$file['mime']]] = $file;
        }

        $paths = array_keys($targets);

        try {
            if ($this->usesR2()) {
                $this->r2()->put($targets);
            } else {
                $this->moveToBase($targets, $directory);
            }
        } catch (StorageException $e) {
            log_message('error', $e->getMessage());
            $this->deleteMany($paths);

            throw $e;
        } finally {
            foreach ($files as $file) {
                @unlink($file['path']);
            }
        }

        return $paths;
    }

    /**
     * Troca um AVIF temporário por um WEBP. O original só é removido se der certo.
     *
     * @return array{path: string, mime: string}
     */
    private function convertAvif(string $path): array
    {
        $config = config('Catalog');
        $size   = @getimagesize($path);

        if ($size === false || $size[0] * $size[1] > $config->avifMaxPixels) {
            throw new RuntimeException('AVIF inválido ou grande demais.');
        }

        if (! is_executable($config->avifDecoder)) {
            log_message('error', 'AVIF não convertido: instale o pacote libavif-bin.');

            throw new StorageException('Falta o avifdec no servidor.');
        }

        // O avifdec escolhe o formato de saída pela extensão.
        $png    = $path . '.png';
        $output = $path . '.webp';

        try {
            $process = proc_open(
                ['timeout', '60', $config->avifDecoder, '--jobs', '1', '--depth', '8', '--png-compress', '0', '--size-limit', (string) $config->avifMaxPixels, '--', $path, $png],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes,
            );

            if ($process === false) {
                throw new StorageException('Não foi possível executar o avifdec.');
            }

            $image = proc_close($process) === 0 ? @imagecreatefrompng($png) : false;

            if ($image === false) {
                throw new RuntimeException('AVIF inválido.');
            }

            // O WEBP vai até 16383 pixels por lado; acima disso, JPG.
            $webp = max(imagesx($image), imagesy($image)) <= 16383;

            imagepalettetotruecolor($image);
            $saved = $webp ? imagewebp($image, $output, $config->avifWebpQuality) : imagejpeg($image, $output, 88);

            if (! $saved || filesize($output) === 0) {
                throw new StorageException('Não foi possível converter o AVIF.');
            }
        } catch (RuntimeException $e) {
            @unlink($output);

            throw $e;
        } finally {
            @unlink($png);
        }

        @unlink($path);

        return ['path' => $output, 'mime' => $webp ? 'image/webp' : 'image/jpeg'];
    }

    /**
     * Remove um arquivo pelo caminho relativo. Ignora o que estiver fora da base.
     */
    public function delete(?string $relativePath): void
    {
        $this->deleteMany([$relativePath]);
    }

    /**
     * Remove vários arquivos. URLs externas e valores vazios são ignorados, e uma
     * falha não interrompe a operação de quem chamou (fica no log).
     *
     * @param array<string|null> $relativePaths
     */
    public function deleteMany(array $relativePaths): void
    {
        $paths = array_values(array_filter(
            $relativePaths,
            static fn ($path) => is_string($path) && $path !== '' && ! str_starts_with($path, 'http'),
        ));

        if ($paths === []) {
            return;
        }

        if ($this->usesR2()) {
            try {
                $this->r2()->delete($paths);
            } catch (StorageException $e) {
                log_message('error', 'Arquivos não apagados. ' . $e->getMessage());
            }

            return;
        }

        foreach ($paths as $path) {
            $absolute = $this->absolute($path);

            if ($absolute !== null && is_file($absolute)) {
                @unlink($absolute);
            }
        }
    }

    /**
     * Resolve o caminho absoluto, garantindo que fica dentro da pasta base.
     */
    public function absolute(string $relativePath): ?string
    {
        $relativePath = str_replace(['\\', '..'], ['/', ''], $relativePath);
        $path         = $this->basePath . DIRECTORY_SEPARATOR . ltrim($relativePath, '/');

        return str_starts_with($path, $this->basePath) ? $path : null;
    }

    public function url(string $relativePath): string
    {
        if ($this->usesR2()) {
            return $this->config->publicUrl . '/' . ltrim($relativePath, '/');
        }

        helper('url');

        return rtrim(base_url(), '/') . '/uploads/' . ltrim($relativePath, '/');
    }

    private function usesR2(): bool
    {
        return match ($this->config->driver) {
            'local' => false,
            'r2'    => $this->config->publicUrl !== ''
                ? true
                : throw new StorageException('Falta R2_PUBLIC_URL no .env.'),
            default => throw new StorageException('MEDIA_DRIVER deve ser "local" ou "r2".'),
        };
    }

    private function r2(): R2Client
    {
        return $this->r2 ??= new R2Client($this->config);
    }

    /**
     * @param array<string, array{path: string, mime: string}> $targets
     */
    private function moveToBase(array $targets, string $directory): void
    {
        $this->ensureDirectory($this->basePath . DIRECTORY_SEPARATOR . $directory);

        foreach ($targets as $relative => $file) {
            $absolute = $this->basePath . DIRECTORY_SEPARATOR . $relative;

            if (! @rename($file['path'], $absolute)) {
                throw new StorageException('Falha ao gravar o arquivo.');
            }

            // Temporários nascem 0600; o servidor web precisa ler.
            @chmod($absolute, 0644);
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new StorageException('Não foi possível criar a pasta de uploads.');
        }
    }
}
