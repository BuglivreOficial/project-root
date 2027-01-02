<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Libraries\MediaStorage;
use App\Libraries\StorageException;
use App\Models\ChapterModel;
use App\Models\PageModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use RuntimeException;
use ZipArchive;

/**
 * Páginas de um capítulo: envio múltiplo por arquivo, por URL https,
 * importação de CBZ (tudo-ou-nada) e reordenação.
 */
class Page extends ApiController
{
    private const MAX_URL       = 500;
    private const STORE_BATCH   = 16;
    private const IMAGE_EXT     = ['jpg', 'jpeg', 'png', 'webp', 'avif'];
    private const IGNORED_FILES = ['comicinfo.xml'];

    private ?MediaStorage $storage = null;

    // -----------------------------------------------------------------
    // Envio
    // -----------------------------------------------------------------

    /**
     * Envia várias páginas de uma vez: arquivos (pages[]/images[]) e/ou urls[].
     */
    public function create(int $chapterId): ResponseInterface
    {
        $chapter = (new ChapterModel())->find($chapterId);

        if ($chapter === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $files = $this->uploadedFiles();

        $urls = $this->requestUrls();
        if ($urls === false) {
            return $this->failValidationErrors(['urls' => 'Cada URL deve usar https e ter no máximo ' . self::MAX_URL . ' caracteres.']);
        }

        if ($files === [] && $urls === []) {
            return $this->failValidationErrors(['pages' => 'Envie ao menos uma página (arquivos ou urls).']);
        }

        $directory = $this->directory((int) $chapter['manga_id'], $chapterId);
        $stored    = [];
        $entries   = [];

        try {
            $valid = [];

            foreach ($files as $file) {
                $mime = $this->storage()->detectImage($file) ?? throw new RuntimeException('Imagem inválida.');

                $valid[] = ['path' => $file->getTempName(), 'mime' => $mime];
            }

            $stored = $entries = $this->storage()->storeFiles($valid, $directory);
        } catch (StorageException) {
            return $this->storageError();
        } catch (RuntimeException) {
            return $this->failValidationErrors(['pages' => 'Cada arquivo deve ser JPG, PNG, WEBP ou AVIF de até 10 MB.']);
        }

        foreach ($urls as $url) {
            $entries[] = $url;
        }

        $position = $this->nextPosition($chapterId);
        $db       = db_connect();
        $db->transBegin();

        try {
            $db->table('pages')->insertBatch($this->rows($chapterId, $entries, $position));
            $db->transCommit();
        } catch (DatabaseException $e) {
            $db->transRollback();

            $this->storage()->deleteMany($stored);

            return $this->writeError($e, 'Não foi possível salvar as páginas.');
        }

        return $this->respondCreated(['data' => $this->pagesOf($chapterId)]);
    }

    /**
     * Importa as páginas de um arquivo CBZ (ZIP). Tudo-ou-nada.
     */
    public function uploadCbz(int $chapterId): ResponseInterface
    {
        $chapter = (new ChapterModel())->find($chapterId);

        if ($chapter === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $config   = config('Catalog');
        $replace  = $this->flag('replace');
        $existing = (new PageModel())->where('chapter_id', $chapterId)->countAllResults();

        if ($existing > 0 && ! $replace) {
            return $this->failResourceExists('Este capítulo já possui páginas. Use ?replace=true para substituí-las.');
        }

        $file = $this->cbzFile();

        if ($file === null) {
            return $this->failValidationErrors(['file' => 'Envie um arquivo CBZ válido.']);
        }

        if ($file->getSize() > $config->cbzMaxSize) {
            return $this->failValidationErrors(['file' => 'O CBZ excede o tamanho máximo permitido.']);
        }

        if (! class_exists(ZipArchive::class)) {
            return $this->failServerError('Extensão ZIP indisponível no servidor.');
        }

        $zip = new ZipArchive();

        if ($zip->open($file->getTempName()) !== true) {
            return $this->failValidationErrors(['file' => 'O arquivo enviado não é um ZIP/CBZ válido.']);
        }

        $candidates = [];
        $totalSize  = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                continue;
            }

            $name = (string) $stat['name'];

            // Nunca confia no caminho interno: usa apenas o nome do arquivo.
            if ($name === '' || str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/')) {
                continue;
            }

            $base = basename($name);

            if ($base === '' || $base === '.' || $base === '..' || str_starts_with($base, '.')) {
                continue; // ocultos e metadados do macOS
            }

            if (in_array(strtolower($base), self::IGNORED_FILES, true)) {
                continue; // ComicInfo.xml
            }

            if (! in_array(strtolower(pathinfo($base, PATHINFO_EXTENSION)), self::IMAGE_EXT, true)) {
                $zip->close();

                return $this->failValidationErrors(['file' => 'O CBZ contém um arquivo não permitido: ' . $base]);
            }

            $candidates[] = ['index' => $i, 'name' => $base, 'size' => (int) $stat['size']];
            $totalSize += (int) $stat['size'];
        }

        if ($candidates === []) {
            $zip->close();

            return $this->failValidationErrors(['file' => 'O CBZ não contém imagens.']);
        }

        if (count($candidates) > $config->cbzMaxPages) {
            $zip->close();

            return $this->failValidationErrors(['file' => 'O CBZ excede o máximo de ' . $config->cbzMaxPages . ' páginas.']);
        }

        if ($totalSize > $config->cbzMaxExtractedSize) {
            $zip->close();

            return $this->failValidationErrors(['file' => 'O CBZ excede o tamanho extraído máximo.']);
        }

        // Ordem natural: 2.jpg vem antes de 10.jpg.
        usort($candidates, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $directory = $this->directory((int) $chapter['manga_id'], $chapterId);
        $stored    = [];
        $batch     = [];

        try {
            foreach ($candidates as $candidate) {
                $content = $zip->getFromIndex($candidate['index']);

                if ($content === false) {
                    throw new RuntimeException('Falha ao ler o CBZ.');
                }

                $tmp = tempnam(sys_get_temp_dir(), 'cbz');

                if ($tmp === false || file_put_contents($tmp, $content) === false) {
                    throw new RuntimeException('Falha ao extrair o CBZ.');
                }

                unset($content);

                $mime = $this->storage()->detectImageFile($tmp);

                if ($mime === null) {
                    @unlink($tmp);

                    throw new RuntimeException('Imagem inválida.');
                }

                $batch[] = ['path' => $tmp, 'mime' => $mime];

                // Em lotes, para não extrair o CBZ inteiro no disco de uma vez.
                if (count($batch) === self::STORE_BATCH) {
                    $ready  = $batch;
                    $batch  = [];
                    $stored = [...$stored, ...$this->storage()->storeFiles($ready, $directory)];
                }
            }

            if ($batch !== []) {
                $ready  = $batch;
                $batch  = [];
                $stored = [...$stored, ...$this->storage()->storeFiles($ready, $directory)];
            }
        } catch (RuntimeException $e) {
            foreach ($batch as $file) {
                @unlink($file['path']);
            }

            $this->storage()->deleteMany($stored);

            $zip->close();

            if ($e instanceof StorageException) {
                return $this->storageError();
            }

            return $this->failValidationErrors(['file' => 'O CBZ contém uma imagem inválida (use JPG, PNG, WEBP ou AVIF de até 10 MB).']);
        }

        $zip->close();

        $db       = db_connect();
        $oldFiles = [];
        $db->transBegin();

        try {
            if ($replace) {
                $oldFiles = array_column((new PageModel())->where('chapter_id', $chapterId)->findAll(), 'image');
                $db->table('pages')->where('chapter_id', $chapterId)->delete();
            }

            $db->table('pages')->insertBatch($this->rows($chapterId, $stored, 1));
            $db->transCommit();
        } catch (DatabaseException $e) {
            $db->transRollback();

            $this->storage()->deleteMany($stored);

            return $this->writeError($e, 'Não foi possível salvar as páginas.');
        }

        $this->storage()->deleteMany($oldFiles);

        return $this->respondCreated(['data' => $this->pagesOf($chapterId)]);
    }

    /**
     * Define a ordem de leitura das páginas do capítulo.
     */
    public function reorder(int $chapterId): ResponseInterface
    {
        if ((new ChapterModel())->find($chapterId) === null) {
            return $this->failNotFound('Capítulo não encontrado.');
        }

        $body = $this->bodyArray();

        if ($body === null) {
            return $this->fail('JSON inválido.', 400);
        }

        $raw = $body['order'] ?? $body['page_ids'] ?? null;

        if (! is_array($raw)) {
            return $this->failValidationErrors(['order' => 'Envie a lista "order" com os ids das páginas.']);
        }

        $ordered = [];
        foreach ($raw as $item) {
            if (is_int($item)) {
                $id = $item;
            } elseif (is_string($item) && ctype_digit($item)) {
                $id = (int) $item;
            } else {
                return $this->failValidationErrors(['order' => 'Cada item deve ser um id de página.']);
            }

            if ($id < 1) {
                return $this->failValidationErrors(['order' => 'Cada item deve ser um id de página.']);
            }

            $ordered[] = $id;
        }

        $existing = array_map('intval', array_column((new PageModel())->where('chapter_id', $chapterId)->findAll(), 'id'));

        $sorted = $ordered;
        sort($sorted);
        sort($existing);

        if ($sorted !== $existing) {
            return $this->failValidationErrors(['order' => 'A lista deve conter exatamente todas as páginas do capítulo.']);
        }

        $db = db_connect();
        $db->transBegin();

        try {
            foreach ($ordered as $index => $pageId) {
                $db->table('pages')->where('id', $pageId)->where('chapter_id', $chapterId)
                    ->update(['position' => $index + 1, 'updated_at' => Time::now()->format('Y-m-d H:i:s')]);
            }

            $db->transCommit();
        } catch (DatabaseException $e) {
            $db->transRollback();

            return $this->writeError($e, 'Não foi possível reordenar as páginas.');
        }

        return $this->respond(['data' => $this->pagesOf($chapterId)]);
    }

    public function delete(int $id): ResponseInterface
    {
        $model = new PageModel();
        $row   = $model->find($id);

        if ($row === null) {
            return $this->failNotFound('Página não encontrada.');
        }

        if (! $model->delete($id)) {
            return $this->failServerError('Não foi possível excluir a página.');
        }

        $this->storage()->delete($row['image']);

        return $this->respondDeleted(['id' => $id]);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * Monta as linhas de inserção das páginas, na ordem enviada.
     *
     * @param list<string> $entries
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $chapterId, array $entries, int $startPosition): array
    {
        $now  = Time::now()->format('Y-m-d H:i:s');
        $rows = [];

        foreach ($entries as $index => $image) {
            $rows[] = [
                'chapter_id' => $chapterId,
                'image'      => $image,
                'position'   => $startPosition + $index,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pagesOf(int $chapterId): array
    {
        $rows = (new PageModel())->where('chapter_id', $chapterId)->orderBy('position', 'ASC')->findAll();

        $result = [];
        foreach ($rows as $row) {
            [$image, $imageUrl] = $this->mediaFields($row['image']);

            $result[] = [
                'id'         => (int) $row['id'],
                'chapter_id' => (int) $row['chapter_id'],
                'position'   => (int) $row['position'],
                'image'      => $image,
                'image_url'  => $imageUrl,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ];
        }

        return $result;
    }

    private function nextPosition(int $chapterId): int
    {
        $row = db_connect()->table('pages')->selectMax('position', 'max_position')
            ->where('chapter_id', $chapterId)->get()->getRowArray();

        return ((int) ($row['max_position'] ?? 0)) + 1;
    }

    private function directory(int $mangaId, int $chapterId): string
    {
        return 'mangas/' . $mangaId . '/chapters/' . $chapterId;
    }

    /**
     * @return list<UploadedFile>
     */
    private function uploadedFiles(): array
    {
        $files = [];

        foreach (['pages', 'images', 'image'] as $key) {
            $batch = $this->request->getFileMultiple($key);

            if (! is_array($batch)) {
                continue;
            }

            foreach ($batch as $file) {
                if ($file instanceof UploadedFile && ! $file->hasMoved() && $file->isValid() && $file->getSize() > 0) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /**
     * @return list<string>|false Lista vazia = nenhuma URL; false = URL inválida.
     */
    private function requestUrls(): array|false
    {
        $raw = $this->requestValue('urls');

        if ($raw === null) {
            $raw = $this->requestValue('image_urls');
        }

        if ($raw === null || $raw === '') {
            return [];
        }

        $items = is_array($raw) ? $raw : [$raw];
        $urls  = [];

        foreach ($items as $item) {
            if (! is_string($item)) {
                return false;
            }

            $item = trim($item);

            if ($item === '') {
                continue;
            }

            if (! preg_match('#^https://#i', $item) || mb_strlen($item) > self::MAX_URL) {
                return false;
            }

            $urls[] = $item;
        }

        return $urls;
    }

    private function cbzFile(): ?UploadedFile
    {
        foreach (['file', 'cbz'] as $key) {
            $file = $this->request->getFile($key);

            if ($file instanceof UploadedFile && $file->isValid() && $file->getSize() > 0) {
                return $file;
            }
        }

        return null;
    }

    private function flag(string $key): bool
    {
        $value = $this->request->getGet($key);

        if ($value === null) {
            $value = $this->requestValue($key);
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function writeError(DatabaseException $e, string $message): ResponseInterface
    {
        log_message('error', $e->getMessage());

        return $this->failServerError($message);
    }

    private function storageError(): ResponseInterface
    {
        return $this->failServerError('Não foi possível guardar as imagens. Tente novamente.');
    }

    private function storage(): MediaStorage
    {
        return $this->storage ??= new MediaStorage();
    }
}
