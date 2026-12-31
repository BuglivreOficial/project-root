<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;
use RuntimeException;

/**
 * Armazena e valida os arquivos enviados (capas e páginas) em public/uploads.
 *
 * Regras de segurança:
 *  - confere o MIME real do arquivo (finfo) e confirma que é uma imagem válida;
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

    public function __construct(?string $basePath = null)
    {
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

        $directory = trim($directory, '/\\');
        $this->ensureDirectory($this->basePath . DIRECTORY_SEPARATOR . $directory);

        $name = $prefix . bin2hex(random_bytes(16)) . '.' . self::EXT[$mime];
        $file->move($this->basePath . DIRECTORY_SEPARATOR . $directory, $name);

        return $directory . '/' . $name;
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
     * Move um arquivo já validado (por caminho temporário) para a pasta base.
     *
     * @return string Caminho relativo gravado.
     */
    public function storeFile(string $tmpPath, string $directory, string $mime, string $prefix = ''): string
    {
        $directory = trim($directory, '/\\');
        $this->ensureDirectory($this->basePath . DIRECTORY_SEPARATOR . $directory);

        $name = $prefix . bin2hex(random_bytes(16)) . '.' . self::EXT[$mime];
        $dest = $this->basePath . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . $name;

        if (! @rename($tmpPath, $dest)) {
            throw new RuntimeException('Falha ao gravar o arquivo.');
        }

        return $directory . '/' . $name;
    }

    /**
     * Remove um arquivo pelo caminho relativo. Ignora o que estiver fora da base.
     */
    public function delete(?string $relativePath): void
    {
        if ($relativePath === null || $relativePath === '' || str_starts_with($relativePath, 'http')) {
            return;
        }

        $path = $this->absolute($relativePath);

        if ($path !== null && is_file($path)) {
            @unlink($path);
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
        helper('url');

        return rtrim(base_url(), '/') . '/uploads/' . ltrim($relativePath, '/');
    }

    private function ensureDirectory(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException('Não foi possível criar a pasta de uploads.');
        }
    }
}
